<?php

namespace App\Services\Warehouse;

use App\Models\AuditLog;
use App\Models\BranchMove;
use App\Models\Institution;
use App\Models\ProductMatch;
use App\Models\ShopStockItem;
use App\Models\WarehouseProduct;
use EdutrustPay\Contract\Move;
use EdutrustPay\Contract\Shop;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * An owner's product list, and which product of each branch is which of it.
 *
 * A person says so, once; this proposes. What a branch's own people answered
 * when goods came in ("this is our 0050") stays a proposal on the line of that
 * delivery until somebody here confirms it. The one thing that records itself
 * is a product the branch made new under the very code it was given.
 */
final class Catalogue
{
    /** From this likeness on two names are worth showing side by side. */
    private const WORTH_SHOWING = 45;

    public function __construct(private Owner $owner, private Codes $codes)
    {
    }

    // The list ----------------------------------------------------------

    /**
     * @param  array{sku?: ?string, name: string, category?: ?string, unit?: ?string, price?: ?string, alert?: ?string}  $data  already checked
     */
    public function add(array $data): WarehouseProduct
    {
        $sku = trim((string) ($data['sku'] ?? ''));
        $product = $this->create(['sku' => $sku !== '' ? $sku : $this->nextCode()] + $data);
        $this->changed();
        AuditLog::log('warehouse.product_added', WarehouseProduct::class, $product->id, null, ['product' => $product->name], $this->owner->root->id);

        return $product;
    }

    /** @param  array<string, mixed>  $data  already checked */
    public function update(WarehouseProduct $product, array $data): void
    {
        if (isset($data['sku']) && $this->owner->products()->where('sku_key', strtolower($data['sku']))->whereKeyNot($product->id)->exists()) {
            throw Refused::because('sku', __('Another product of the list has this code.'));
        }
        $product->fill($data);
        $dirty = array_keys($product->getDirty());
        $product->save();
        $this->changed();
        if ($dirty !== []) {
            AuditLog::log('warehouse.product_changed', WarehouseProduct::class, $product->id, null, ['product' => $product->name, 'fields' => array_values(array_diff($dirty, ['sku_key']))], $this->owner->root->id);
        }
    }

    private function create(array $data): WarehouseProduct
    {
        try {
            return DB::transaction(fn () => WarehouseProduct::create([
                'body_id' => $this->owner->root->id,
                'sku' => $data['sku'],
                'name' => mb_substr(trim((string) $data['name']), 0, Shop::NAME_MAX),
                'category' => $data['category'] ?? null,
                'unit' => $data['unit'] ?? null,
                'price' => $data['price'] ?? null,
                'alert' => $data['alert'] ?? null,
            ]));
        } catch (UniqueConstraintViolationException) {
            throw Refused::because('sku', __('Another product of the list has this code.'));
        }
    }

    /** A code for a product added without one: W0001, W0002, … */
    public function nextCode(): string
    {
        $used = $this->owner->products()->where('sku_key', 'like', 'w%')->pluck('sku_key')->flip();
        for ($n = $used->count() + 1; $used->has(strtolower($code = 'W'.str_pad((string) $n, 4, '0', STR_PAD_LEFT))); $n++) {
        }

        return $code;
    }

    /** A code of the list for goods a branch calls $sku: the same when it is free here, else one made from it. */
    private function codeFor(string $sku): string
    {
        $used = array_fill_keys($this->owner->products()->pluck('sku_key')->all(), true);

        return strlen($sku) <= Codes::MAX && ! isset($used[strtolower($sku)]) ? $sku : Codes::derived($sku, $used);
    }

    /**
     * The products of the list that this name could be, the likest first.
     *
     * @return list<array{product: WarehouseProduct, likeness: int}>
     */
    public function nearest(string $name, ?string $unit = null, int $limit = 5, ?Institution $notMatchedAt = null): array
    {
        $products = $this->listed();
        if ($notMatchedAt) {
            $done = $this->owner->matches($notMatchedAt)->pluck('warehouse_product_id')->flip();
            $products = $products->reject(fn (WarehouseProduct $p) => $done->has($p->id));
        }

        return $this->rank($name, $unit, $products, $limit);
    }

    /** @var Collection<int, WarehouseProduct>|null */
    private ?Collection $listed = null;

    /** @return Collection<int, WarehouseProduct> */
    private function listed(): Collection
    {
        return $this->listed ??= $this->owner->products()->where('is_active', true)->orderBy('name')->get();
    }

    /** @var array<int, array<string, true>> the words of each name, read once: a likeness is worked out only where one is shared */
    private array $words = [];

    /**
     * @param  Collection<int, WarehouseProduct>  $products
     * @return list<array{product: WarehouseProduct, likeness: int}>
     */
    private function rank(string $name, ?string $unit, Collection $products, int $limit): array
    {
        $mine = $this->wordsOf($name);
        $out = [];
        foreach ($products as $p) {
            $theirs = $this->words[$p->id] ??= $this->wordsOf($p->name);
            if (array_intersect_key($mine, $theirs) === [] && ! ($mine === [] || $theirs === [])) {
                continue;
            }
            $likeness = Names::likeness($name, $p->name);
            // Two units that differ (a box, a piece) are seldom the same goods.
            if ($unit && $p->unit && ! Names::equal($unit, $p->unit)) {
                $likeness -= 15;
            }
            if ($likeness >= self::WORTH_SHOWING) {
                $out[] = ['product' => $p, 'likeness' => $likeness];
            }
        }
        usort($out, fn ($a, $b) => $b['likeness'] <=> $a['likeness']);

        return array_slice($out, 0, $limit);
    }

    /** @return array<string, true> its words, by their first four letters: "bed" and "beds" are one */
    private function wordsOf(string $name): array
    {
        $out = [];
        foreach (explode(' ', Names::plain($name)) as $w) {
            if (strlen($w) >= 2) {
                $out[substr($w, 0, 4)] = true;
            }
        }

        return $out;
    }

    // Matching ----------------------------------------------------------

    /**
     * The products of a branch that nobody has matched yet, each with what it
     * could be. `sure`: same code and a like name, which can be confirmed many
     * at once; `maybe`: the likest ones, to look at one by one.
     *
     * @return array{sure: list<array{item: ShopStockItem, product: WarehouseProduct}>, maybe: list<array{item: ShopStockItem, near: list<array{product: WarehouseProduct, likeness: int}>}>}
     */
    public function suggestions(Institution $branch): array
    {
        $matches = $this->owner->matches($branch)->get(['warehouse_product_id', 'sku_key']);
        $done = $matches->pluck('warehouse_product_id')->flip();
        $free = $this->listed()->reject(fn (WarehouseProduct $p) => $done->has($p->id));
        $byCode = $free->keyBy('sku_key');
        $sure = $maybe = [];
        foreach ($this->owner->items($branch)->whereNotIn('sku_key', $matches->pluck('sku_key'))->orderBy('name')->get() as $item) {
            $p = $byCode[$item->sku_key] ?? null;
            if ($p && Names::alike($p->name, $item->name) && Names::plain($p->name) !== '') {
                $sure[] = ['item' => $item, 'product' => $p];
            } else {
                $maybe[] = ['item' => $item, 'near' => $this->rank((string) $item->name, $item->unit, $free, 3)];
            }
        }
        usort($maybe, fn ($a, $b) => ($b['near'][0]['likeness'] ?? 0) <=> ($a['near'][0]['likeness'] ?? 0));

        return ['sure' => $sure, 'maybe' => $maybe];
    }

    /**
     * A person says: this product of the branch is that one of the list.
     * Where the branch's product, or the list's, was matched to another one, it
     * is refused, unless $instead: then the earlier match is undone.
     */
    public function confirm(Institution $branch, WarehouseProduct $product, string $sku, bool $instead = false): ProductMatch
    {
        $item = $this->owner->items($branch)->where('sku_key', strtolower($sku))->first();
        if (! $item) {
            throw Refused::because('sku', __(':branch has no product with the code :code in its last list.', ['branch' => $this->owner->shortName($branch), 'code' => $sku]));
        }

        $match = $this->record($branch, $product, $item->sku, $item->name, $item->item_id, $instead);
        AuditLog::log('warehouse.matched', WarehouseProduct::class, $product->id, null, ['product' => $product->name, 'branch' => $branch->name, 'code' => $item->sku], $this->owner->root->id);

        return $match;
    }

    private function record(Institution $branch, WarehouseProduct $product, string $sku, string $name, ?string $itemId, bool $instead = false): ProductMatch
    {
        try {
            $match = DB::transaction(function () use ($branch, $product, $sku, $name, $itemId, $instead) {
                $held = $this->owner->matches($branch)->where(fn ($q) => $q->where('sku_key', strtolower($sku))->orWhere('warehouse_product_id', $product->id))
                    ->with('product')->lockForUpdate()->get();
                foreach ($held as $m) {
                    if (strtolower($sku) === $m->sku_key && $m->warehouse_product_id === $product->id) {
                        continue;
                    }
                    // A match in doubt is one a person was asked to look at: the answer replaces it.
                    if (! $instead && $m->doubt === null) {
                        throw Refused::because('sku', $m->warehouse_product_id === $product->id
                            ? __(':name is already matched to :code of :branch. Undo that match first.', ['name' => $product->name, 'code' => $m->sku, 'branch' => $this->owner->shortName($branch)])
                            : __(':code of :branch is already matched to :name. Undo that match first.', ['name' => $m->product->name, 'code' => $m->sku, 'branch' => $this->owner->shortName($branch)]));
                    }
                    $m->delete();
                }
                $user = auth()->user();

                return ProductMatch::query()->updateOrCreate(['warehouse_product_id' => $product->id, 'institution_id' => $branch->id], [
                    'sku' => $sku, 'name' => $name, 'item_id' => $itemId, 'doubt' => null, 'seen' => null,
                    'confirmed_at' => now(), 'confirmed_by' => $user?->id, 'confirmed_by_name' => $user ? mb_substr((string) $user->name, 0, 191) : null,
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            throw Refused::because('sku', __('Somebody matched one of the two a moment ago. Look at the page again.'));
        }
        $this->codes->forget($branch);

        return $match;
    }

    /** The match was wrong. Goods on the road keep the codes they were written with. */
    public function undo(ProductMatch $match): void
    {
        $match->loadMissing(['product', 'institution']);
        AuditLog::log('warehouse.unmatched', WarehouseProduct::class, $match->warehouse_product_id, null, ['product' => $match->product->name, 'branch' => $match->institution->name, 'code' => $match->sku], $this->owner->root->id);
        $match->delete();
        $this->codes->forget();
    }

    /**
     * Products of a branch's list brought into the warehouse's: each a new
     * product, or one that is there already. The match is confirmed with it.
     *
     * @param  array<string, ?WarehouseProduct>  $chosen  code at the branch => the product it is, or null for a new one
     * @return array{added: int, matched: int}
     */
    public function import(Institution $branch, array $chosen): array
    {
        $items = $this->owner->items($branch)->whereIn('sku_key', array_map('strtolower', array_map('strval', array_keys($chosen))))->get()->keyBy('sku_key');
        $done = $this->owner->matches($branch)->whereNull('doubt')->pluck('sku_key')->flip();
        $out = ['added' => 0, 'matched' => 0];

        DB::transaction(function () use ($branch, $chosen, $items, $done, &$out) {
            foreach ($chosen as $sku => $product) {
                $item = $items[strtolower((string) $sku)] ?? null;
                if (! $item || $done->has($item->sku_key)) {
                    continue;
                }
                if (! $product) {
                    $product = $this->create([
                        'sku' => $this->codeFor($item->sku), 'name' => $item->name, 'category' => $item->category, 'unit' => $item->unit,
                        'price' => Num::of($item->price)->isGreaterThan(0) ? $item->price : null,
                    ]);
                    $out['added']++;
                } else {
                    $out['matched']++;
                }
                $this->record($branch, $product, $item->sku, $item->name, $item->item_id);
            }
        });
        $this->changed();
        AuditLog::log('warehouse.products_imported', Institution::class, $branch->id, null, ['branch' => $branch->name] + $out, $this->owner->root->id);

        return $out;
    }

    // What a branch's own list says of its matches ------------------------

    /**
     * After a branch sent its stock list: its matches follow a product that
     * only changed its code or its name, and one that may be another product
     * now waits for a person.
     */
    public function follow(Institution $branch): void
    {
        $this->owner->forgetList($branch);
        $this->codes->forget($branch);
        $matches = $this->owner->matches($branch)->get();
        $list = $this->owner->list($branch);
        if (! $list) {
            return;
        }
        $items = $matches->isEmpty() ? collect() : $this->owner->items($branch)->get(['sku', 'sku_key', 'name', 'item_id']);
        $bySku = $items->keyBy('sku_key');
        $byId = $items->whereNotNull('item_id')->keyBy('item_id');
        $taken = array_fill_keys(array_map('strtolower', (array) $list->taken), true);
        // A list cut short, from a shop that does not say what it left out, does not say that a product is gone.
        $complete = is_array($list->taken) || (int) $list->skipped === 0;

        $changes = [];
        $made = \Carbon\Carbon::parse($list->generated_at);
        foreach ($matches as $m) {
            // Goods can arrive while their list is being written: a match younger than it is not missing from it.
            $changes[$m->id] = self::followed($m, $bySku, $byId, $taken, $complete && ! $m->confirmed_at?->gt($made));
        }
        // Two products that exchanged their codes: each moves only where the code is free by then.
        $keys = $matches->mapWithKeys(fn (ProductMatch $m) => [$m->id => strtolower($changes[$m->id]['sku'] ?? $m->sku)]);
        $twice = $keys->duplicates()->values()->flip();
        DB::transaction(function () use ($matches, $changes, $keys, $twice) {
            $moving = $matches->filter(fn (ProductMatch $m) => $keys[$m->id] !== $m->sku_key && ! $twice->has($keys[$m->id]));
            foreach ($moving as $m) {
                ProductMatch::query()->whereKey($m->id)->update(['sku_key' => '~'.$m->id]);
            }
            foreach ($matches as $m) {
                $to = $changes[$m->id];
                if ($twice->has($keys[$m->id]) && $keys[$m->id] !== $m->sku_key) {
                    $to = ['doubt' => ProductMatch::OTHER, 'seen' => ['sku' => $to['sku'], 'name' => $to['name'] ?? $m->name]];
                }
                $m->fill($to);
                if ($m->isDirty() || $moving->contains('id', $m->id)) {
                    // The row says "~12" meanwhile: written whatever the model believes.
                    $m->sku_key = strtolower($m->sku);
                    ProductMatch::query()->whereKey($m->id)->update([
                        'sku' => $m->sku, 'sku_key' => $m->sku_key, 'name' => $m->name, 'item_id' => $m->item_id,
                        'doubt' => $m->doubt, 'seen' => $m->seen === null ? null : json_encode($m->seen), 'updated_at' => now(),
                    ]);
                }
            }
        });
        $this->adopt($branch, $bySku);
        $this->codes->forget($branch);
    }

    /**
     * What a match becomes with this list: the fields to change.
     *
     * @return array<string, mixed>
     */
    private static function followed(ProductMatch $m, Collection $bySku, Collection $byId, array $taken, bool $complete): array
    {
        $fine = ['doubt' => null, 'seen' => null];
        $at = $bySku[$m->sku_key] ?? null;
        $see = fn ($i) => ['sku' => $i->sku, 'name' => $i->name, 'item_id' => $i->item_id];

        if ($m->item_id !== null && $byId->isNotEmpty()) {
            $same = $byId[$m->item_id] ?? null;
            if ($same) {
                $code = $same->sku_key === $m->sku_key;
                $name = Names::equal($same->name, $m->name);

                return $code || $name
                    ? $fine + ['sku' => $same->sku, 'name' => $same->name]
                    : ['doubt' => ProductMatch::RENAMED, 'seen' => $see($same)];
            }
            if ($at) {
                return ['doubt' => ProductMatch::OTHER, 'seen' => $see($at)];
            }
        } elseif ($at) {
            return Names::equal($at->name, $m->name)
                ? $fine + ['sku' => $at->sku, 'name' => $at->name, 'item_id' => $at->item_id ?? $m->item_id]
                : ['doubt' => ProductMatch::RENAMED, 'seen' => $see($at)];
        }

        return isset($taken[$m->sku_key]) ? $fine : ($complete ? ['doubt' => ProductMatch::GONE, 'seen' => null] : []);
    }

    /**
     * A shop of before 1.12 does not answer which product it made for goods
     * sent as new. Its next list does: the code it was given is there. Said
     * once: a match somebody undoes afterwards does not come back by itself.
     */
    private function adopt(Institution $branch, Collection $bySku): void
    {
        $moves = BranchMove::withoutGlobalScopes()->where('to_institution_id', $branch->id)->where('state', Move::RECEIVED)
            ->where('closed_at', '>=', now()->subDays(90))->get(['id', 'lines']);
        foreach ($moves as $move) {
            $found = [];
            foreach ((array) $move->lines as $i => $l) {
                if (! empty($l['as_new']) && empty($l['adopted']) && empty($l['matched_sku']) && isset($l['product_id']) && (float) ($l['received_qty'] ?? 0) > 0) {
                    $item = $bySku[strtolower((string) $l['to_sku'])]
                        ?? $this->owner->items($branch)->where('sku_key', strtolower((string) $l['to_sku']))->first(['sku', 'sku_key', 'name', 'item_id']);
                    if ($item) {
                        $found[] = $i;
                        if (Names::alike((string) ($l['to_name'] ?? $l['name']), $item->name)) {
                            $this->recordItself($branch, (int) $l['product_id'], $item->sku, $item->name, $item->item_id);
                        }
                    }
                }
            }
            if ($found) {
                Ledger::transaction(function () use ($move, $found) {
                    $m = BranchMove::withoutGlobalScopes()->whereKey($move->id)->lockForUpdate()->first();
                    $lines = (array) $m->lines;
                    foreach ($found as $i) {
                        $lines[$i]['adopted'] = true;
                    }
                    // Nothing happened to the move itself: its shops need not read it again.
                    $m->timestamps = false;
                    $m->update(['lines' => $lines]);
                });
            }
        }
    }

    /** A match nobody has to confirm, when neither end has another one. True when it stands. */
    private function recordItself(Institution $branch, int $productId, string $sku, string $name, ?string $itemId): bool
    {
        $held = $this->owner->matches($branch)->where(fn ($q) => $q->where('sku_key', strtolower($sku))->orWhere('warehouse_product_id', $productId))->get();
        if ($held->isNotEmpty()) {
            return $held->count() === 1 && $held[0]->warehouse_product_id === $productId && $held[0]->sku_key === strtolower($sku) && $held[0]->doubt === null;
        }
        $product = $this->owner->products()->find($productId);
        if (! $product) {
            return false;
        }
        try {
            $this->record($branch, $product, $sku, $name, $itemId);
        } catch (\Illuminate\Validation\ValidationException) {
            return false;
        }

        return true;
    }

    // What a branch answered on receipt ----------------------------------

    /**
     * A branch received goods and said which of its products they are. The one
     * it made under the code it was given is recorded; anything else waits for
     * a person. The receipt itself stands whatever comes of this.
     */
    public function heard(BranchMove $move): void
    {
        $branch = $move->to;
        // Another owner's by now: its codes say nothing about the list of the one who sent the goods.
        if (! $this->owner->places()->contains('id', $branch->id)) {
            return;
        }
        $open = false;
        $lines = (array) $move->lines;
        foreach ($lines as $i => $l) {
            if (empty($l['matched_sku']) || (float) ($l['received_qty'] ?? 0) <= 0) {
                continue;
            }
            $given = strtolower((string) ($l['to_sku'] ?? $l['sku']));
            $said = (string) $l['matched_sku'];
            $settled = ! empty($l['as_new']) && isset($l['product_id']) && strtolower($said) === $given
                && $this->recordItself($branch, (int) $l['product_id'], $said, (string) ($l['to_name'] ?? $l['name']), null);
            $settled = $settled || (isset($l['product_id']) && strtolower((string) ($this->codes->codeAt($branch, (int) $l['product_id'])['sku'] ?? '')) === strtolower($said));
            if (! $settled && isset($l['product_id']) && ($l['open'] ?? null) !== 'to') {
                // It was matched, and the branch did not find that code: nothing more is sent under it.
                $this->owner->matches($branch)->where('warehouse_product_id', $l['product_id'])->where('sku_key', $given)
                    ->update(['doubt' => ProductMatch::GONE, 'seen' => json_encode(['sku' => $said, 'name' => null, 'item_id' => null])]);
                $this->codes->forget($branch);
            }
            $lines[$i]['settled'] = $settled;
            $open = $open || ! $settled;
        }
        $move->lines = $lines;
        $move->unsettled = $open;
    }

    /**
     * What the branches answered and nobody has confirmed yet.
     *
     * @return list<array{move: BranchMove, line: int, branch: Institution, sku: string, name: string, item: ?ShopStockItem, product: ?WarehouseProduct, from: Institution, from_sku: string}>
     */
    public function proposals(?Institution $branch = null): array
    {
        $out = [];
        $moves = BranchMove::withoutGlobalScopes()->with(['from', 'to'])->where('body_id', $this->owner->root->id)->where('unsettled', true)
            ->when($branch, fn ($q) => $q->where('to_institution_id', $branch->id))->orderByDesc('id')->limit(200)->get();
        $mine = $this->owner->places()->pluck('id')->flip();
        foreach ($moves->filter(fn (BranchMove $m) => $mine->has($m->to_institution_id)) as $move) {
            foreach ((array) $move->lines as $i => $l) {
                if (! empty($l['matched_sku']) && ($l['settled'] ?? null) === false) {
                    $out[] = [
                        'move' => $move, 'line' => $i, 'branch' => $move->to, 'sku' => (string) $l['matched_sku'], 'name' => (string) $l['name'],
                        'item' => $this->owner->items($move->to)->where('sku_key', strtolower((string) $l['matched_sku']))->first(),
                        'product' => isset($l['product_id']) ? $this->owner->products()->find($l['product_id']) : null,
                        'from' => $move->from, 'from_sku' => (string) ($l['from_sku'] ?? $l['sku']),
                    ];
                }
            }
        }

        return $out;
    }

    /** A person answers a proposal: yes, that is the product, or no. Either way it is not asked again. */
    public function settle(BranchMove $move, int $line, bool $yes): void
    {
        DB::transaction(function () use ($move, $line, $yes) {
            $move = BranchMove::withoutGlobalScopes()->with(['from', 'to'])->whereKey($move->id)->lockForUpdate()->firstOrFail();
            $lines = (array) $move->lines;
            $l = $lines[$line] ?? null;
            if (! $l || empty($l['matched_sku']) || ! empty($l['settled'])) {
                return;
            }
            if ($yes) {
                $item = $this->owner->items($move->to)->where('sku_key', strtolower((string) $l['matched_sku']))->first();
                if (! $item) {
                    throw Refused::because('sku', __('The code :code is not in the last list of :branch yet. Wait for its next list, or match the product by hand.', ['code' => $l['matched_sku'], 'branch' => $this->owner->shortName($move->to)]));
                }
                $product = isset($l['product_id']) ? $this->owner->products()->find($l['product_id']) : null;
                if (! $product) {
                    // Between two branches, neither in the list: the product comes into it with what the one that has it says.
                    $known = $this->codes->productOf($move->to, $item->sku);
                    $product = $known ? $this->owner->products()->find($known) : $this->create([
                        'sku' => $this->codeFor($item->sku), 'name' => $item->name, 'category' => $item->category, 'unit' => $item->unit,
                        'price' => Num::of($item->price)->isGreaterThan(0) ? $item->price : null,
                    ]);
                    $this->changed();
                }
                $this->record($move->to, $product, $item->sku, $item->name, $item->item_id, true);
                $sent = $move->from->isWarehouse() ? null : $this->owner->items($move->from)->where('sku_key', strtolower((string) ($l['from_sku'] ?? $l['sku'])))->first();
                if ($sent && $this->codes->productOf($move->from, $sent->sku) === null) {
                    $this->record($move->from, $product, $sent->sku, $sent->name, $sent->item_id, true);
                }
                AuditLog::log('warehouse.matched', WarehouseProduct::class, $product->id, null, ['product' => $product->name, 'branch' => $move->to->name, 'code' => $item->sku], $this->owner->root->id);
            }
            $lines[$line]['settled'] = true;
            $move->lines = $lines;
            $move->unsettled = collect($lines)->contains(fn ($x) => ! empty($x['matched_sku']) && ($x['settled'] ?? null) === false);
            $move->save();
        });
    }

    private function changed(): void
    {
        $this->listed = null;
        $this->words = [];
        $this->owner->forgetProducts();
        $this->codes->forget();
    }
}
