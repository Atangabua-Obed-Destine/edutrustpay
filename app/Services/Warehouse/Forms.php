<?php

namespace App\Services\Warehouse;

use App\Models\Institution;
use App\Models\ShopStockItem;
use App\Models\WarehouseProduct;
use App\Models\WarehouseStock;
use App\Support\TypedLines;
use Brick\Math\BigDecimal;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * What the goods of a form are chosen from (components/goods), and the lines
 * read back from it: each product found again in the owner's list, each number
 * read exactly. Costs are left out for somebody who may not see them.
 */
final class Forms
{
    /** @var Collection<int, WarehouseStock>|null by product id */
    private ?Collection $stock = null;

    public function __construct(private Here $here)
    {
    }

    /** @return Collection<int, WarehouseStock> what is held here, by product id */
    private function stock(): Collection
    {
        return $this->stock ??= $this->here->stock()->get()->keyBy('warehouse_product_id');
    }

    /**
     * One product, as a form lists it.
     *
     * @param  array<string, mixed>  $more
     * @return array<string, mixed>
     */
    public function product(WarehouseProduct $p, ?string $sub = null, array $more = []): array
    {
        $row = $this->stock()[$p->id] ?? null;
        $held = Num::q($row?->qty);
        $cost = $row && $this->here->costs() ? Ledger::unitCost($row) : null;
        $sub ??= implode(' · ', array_filter([
            __(':n held', ['n' => self::withUnit($held, $p->unit)]),
            $cost ? __('costs :amount', ['amount' => money_text((string) $cost)]) : null,
        ]));

        return $more + ['id' => $p->uuid, 'sku' => $p->sku, 'name' => $p->name, 'sub' => $sub, 'find' => $p->category, 'price' => Num::cost($p->price) ? Num::m($p->price) : null];
    }

    /** "12 Pieces"; the number alone when no unit is written. */
    public static function withUnit(string $qty, ?string $unit): string
    {
        return $unit ? $qty.' '.$unit : $qty;
    }

    /**
     * Every product in use: to buy.
     *
     * @return list<array<string, mixed>>
     */
    public function toBuy(): array
    {
        return $this->here->owner->products()->where('is_active', true)->orderBy('name')->get()->map(fn (WarehouseProduct $p) => $this->product($p))->all();
    }

    /**
     * What the warehouse holds, and no more of each than that: to write off.
     *
     * @return list<array<string, mixed>>
     */
    public function held(): array
    {
        return $this->heldProducts(false)->map(fn (WarehouseProduct $p) => $this->product($p, null, ['limit' => Num::q($this->stock()[$p->id]->qty)]))->all();
    }

    /** @return Collection<int, WarehouseProduct> */
    private function heldProducts(bool $inUse): Collection
    {
        $ids = $this->stock()->filter(fn (WarehouseStock $s) => Num::of($s->qty)->isGreaterThan(0))->keys();

        return $this->here->owner->products()->whereIn('id', $ids)->when($inUse, fn ($q) => $q->where('is_active', true))->orderBy('name')->get();
    }

    /**
     * What the warehouse holds, to send to a branch: how the branch stands for
     * it, what it calls it, and first what it is short of.
     *
     * @return list<array<string, mixed>>
     */
    public function toSend(Institution $branch): array
    {
        $needs = $this->here->needs->of($branch);

        return $this->heldProducts(true)->map(function (WarehouseProduct $p) use ($branch, $needs) {
            $held = Num::q($this->stock()[$p->id]->qty);
            $there = $this->here->codes->codeAt($branch, $p->id);

            return $this->product($p, implode(' · ', array_filter([__(':n held here', ['n' => self::withUnit($held, $p->unit)]), $this->here->needs->words($branch, $p->id)])), [
                'limit' => $held, 'rank' => $needs[$p->id]['need'] ?? 0,
                'known' => $there ? __('At :branch: :code · :name', ['branch' => $this->here->owner->shortName($branch), 'code' => $there['sku'], 'name' => $there['name']]) : null,
            ]);
        })->all();
    }

    /**
     * What this console would send to the branch from here: what it is short
     * of, as far as it is held.
     *
     * @return list<array{id: string, qty: string}>
     */
    public function advised(Institution $branch): array
    {
        $needs = array_filter($this->here->needs->of($branch), fn ($n) => $n['need'] > 0);
        $products = $this->here->owner->products()->whereIn('id', array_keys($needs))->where('is_active', true)->orderBy('name')->get();
        $out = [];
        foreach ($products as $p) {
            $qty = Num::min(BigDecimal::of($needs[$p->id]['need']), Num::of($this->stock()[$p->id]->qty ?? '0'));
            if ($qty->isGreaterThan(0)) {
                $out[] = ['id' => $p->uuid, 'qty' => Num::q($qty)];
            }
        }

        return $out;
    }

    /**
     * For goods sent to a branch: which of its products each one is
     * (components/goods, `match`). A choice is the code of the branch.
     *
     * @return array<string, mixed>
     */
    public function productsOfBranch(Institution $branch): array
    {
        $name = $this->here->owner->shortName($branch);
        $taken = $this->here->owner->matches($branch)->whereNull('doubt')->pluck('sku_key')->flip();
        $items = $this->here->owner->items($branch)->orderBy('name')->get(['id', 'sku', 'sku_key', 'name', 'unit'])
            ->map(fn (ShopStockItem $i) => ['id' => $i->sku, 'sku' => $i->sku, 'name' => $i->name, 'sub' => $i->unit, 'taken' => $taken->has($i->sku_key)])->all();

        $near = [];
        $s = $this->here->catalogue->suggestions($branch);
        foreach ($s['sure'] as $x) {
            $near[$x['product']->uuid][] = [101, $x['item']->sku];
        }
        foreach ($s['maybe'] as $x) {
            foreach ($x['near'] as $n) {
                $near[$n['product']->uuid][] = [$n['likeness'], $x['item']->sku];
            }
        }

        return [
            'items' => $items,
            'near' => (object) array_map(function (array $of) {
                rsort($of);

                return array_slice(array_column($of, 1), 0, 4);
            }, $near),
            'may' => $this->here->may('products'),
            'words' => [
                'which' => __('Which product of :branch is this?', ['branch' => $name]),
                'is' => __('At :branch it is :name (:code).', ['branch' => $name]),
                'find' => __('Find it in the list of :branch', ['branch' => $name]),
                'may_not' => __('Nobody has said yet. Somebody who keeps the product list can match it; or it is new there.'),
                'choose' => __(':name: say which product of :branch it is, or that it is new there.', ['branch' => $name]),
                'fresh' => __('New at :branch: it is made there when it arrives, to be sold at :price.', ['branch' => $name]),
                'make_new' => __(':branch does not have it: it is new there', ['branch' => $name]),
            ],
        ];
    }

    /**
     * For goods of a branch: which product of the warehouse's list each one is.
     * A choice is the product's own number.
     *
     * @param  array<string, array{name: string, unit?: ?string}>  $goods  by the id of the line on the form
     * @return array<string, mixed>
     */
    public function productsOfList(Institution $branch, array $goods): array
    {
        $taken = $this->here->owner->matches($branch)->whereNull('doubt')->pluck('warehouse_product_id')->flip();
        $items = $this->here->owner->products()->where('is_active', true)->orderBy('name')->get()
            ->map(fn (WarehouseProduct $p) => ['id' => $p->uuid, 'sku' => $p->sku, 'name' => $p->name, 'sub' => $p->unit, 'taken' => $taken->has($p->id)])->all();

        return [
            'items' => $items,
            'near' => (object) array_map(fn (array $g) => array_map(fn (array $n) => $n['product']->uuid, $this->here->catalogue->nearest($g['name'], $g['unit'] ?? null, 4, $branch)), $goods),
            'may' => $this->here->may('products'),
            'words' => [
                'which' => __('Which product of the warehouse is this?'),
                'is' => __('In the warehouse it is :name (:code).'),
                'find' => __('Find it in the list of the warehouse'),
                'may_not' => __('Nobody has said yet, and only somebody who keeps the product list may. Ask them.'),
                'choose' => __(':name: say which product of the warehouse it is.'),
            ],
        ];
    }

    // Reading back --------------------------------------------------------

    /**
     * The lines of a form with goods chosen from the owner's list.
     *
     * $boxes says what each box must hold: 'qty' above zero, 'count' zero or
     * more, 'cost' an amount above zero, 'text', or a list of values to choose
     * from; with a "?" after it, it may be left empty and is then null.
     *
     * @param  array<string, string|list<string>>  $boxes
     * @return list<array<string, mixed>> each with 'product', its boxes, 'pick' (?string) and 'as_new' (bool)
     */
    public function read(Request $request, int $max, array $boxes): array
    {
        $lines = TypedLines::read($request, $max);
        $products = $this->here->owner->products()->whereIn('uuid', array_filter(array_map(fn ($l) => is_string($l['product'] ?? null) ? strtolower($l['product']) : null, $lines)))->get()->keyBy('uuid');
        $out = $wrong = [];
        foreach ($lines as $l) {
            $p = $products[strtolower((string) ($l['product'] ?? ''))] ?? null;
            if (! $p) {
                $wrong[] = __('One of the products is not in the list any more. Take it out.');

                continue;
            }
            $out[] = ['product' => $p] + self::boxes($l, $p->name, $boxes, $wrong);
        }
        self::stop($wrong);

        return $out;
    }

    /**
     * The lines of a form whose lines are given: those of a delivery, by their
     * position.
     *
     * @param  list<string>  $names  of all its lines, to name the one that is wrong
     * @param  array<string, string|list<string>>  $boxes  as in read()
     * @return array<int, array<string, mixed>> by position, each with its boxes, 'pick' (?string) and 'as_new' (bool)
     */
    public function readGiven(Request $request, array $names, array $boxes): array
    {
        $out = $wrong = [];
        foreach (TypedLines::read($request, count($names)) as $l) {
            $i = $l['line'] ?? null;
            if (! is_string($i) || ! ctype_digit($i) || ! isset($names[(int) $i]) || isset($out[(int) $i])) {
                $wrong[] = __('The goods did not arrive whole. Nothing was saved: look at them again and press the button once more.');

                continue;
            }
            $out[(int) $i] = self::boxes($l, $names[(int) $i], $boxes, $wrong);
        }
        self::stop($wrong);
        ksort($out);

        return $out;
    }

    /**
     * The products of the list that were chosen for lines of a branch's goods.
     *
     * @param  array<int, array<string, mixed>>  $lines  from readGiven()
     * @return array<int, WarehouseProduct> by position, those that were chosen
     */
    public function picked(array $lines): array
    {
        $products = $this->here->owner->products()->whereIn('uuid', array_filter(array_map(fn ($l) => $l['pick'] === null ? null : strtolower($l['pick']), $lines)))->get()->keyBy('uuid');

        return array_filter(array_map(fn ($l) => $l['pick'] === null ? null : ($products[strtolower($l['pick'])] ?? null), $lines));
    }

    /**
     * @param  array<string, mixed>  $line
     * @param  array<string, string|list<string>>  $boxes
     * @param  list<string>  $wrong
     * @return array<string, mixed>
     */
    private static function boxes(array $line, string $name, array $boxes, array &$wrong): array
    {
        $out = ['pick' => is_string($line['pick'] ?? null) && $line['pick'] !== '' ? mb_substr($line['pick'], 0, 64) : null, 'as_new' => ($line['as_new'] ?? null) === true];
        foreach ($boxes as $key => $kind) {
            $typed = is_string($line[$key] ?? null) ? $line[$key] : '';
            if (is_array($kind)) {
                if (! in_array($typed, $kind, true)) {
                    $wrong[] = __(':name: choose one from the list.', ['name' => $name]);
                }
                $out[$key] = $typed;

                continue;
            }
            $may = str_ends_with($kind, '?');
            if ($typed === '' && ($may || $kind === 'text')) {
                $out[$key] = null;

                continue;
            }
            $out[$key] = $v = match (rtrim($kind, '?')) {
                'qty' => Num::qty($typed),
                'count' => Num::typed($typed, 3),
                'cost' => Num::cost(Num::money($typed)),
                'text' => mb_substr($typed, 0, 200),
            };
            if ($v === null) {
                $wrong[] = $typed === '' ? __(':name: a number is missing.', ['name' => $name]) : __(':name: “:typed” cannot be used here. Write a number above zero, with at most three decimals for a quantity and two for an amount.', ['name' => $name, 'typed' => mb_substr($typed, 0, 30)]);
            }
        }

        return $out;
    }

    /** @param  list<string>  $wrong */
    private static function stop(array $wrong): void
    {
        if ($wrong) {
            throw Refused::because('lines', array_values(array_unique($wrong)));
        }
    }
}
