<?php

namespace App\Services\Warehouse;

use App\Models\AuditLog;
use App\Models\Institution;
use App\Models\WarehouseCount;
use App\Models\WarehouseCountLine;
use App\Models\WarehouseEntry;
use App\Models\WarehouseProduct;
use App\Models\WarehouseStock;
use Brick\Math\BigDecimal;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;

/**
 * Counting a warehouse, and writing off what is lost.
 *
 * A count stays open for as long as it takes. Every number is saved when it is
 * typed, with what the books said at that very moment, so that goods sent
 * meanwhile are not taken for a difference. What several people found of one
 * product, in two rooms, is added. The books are put right when the count is
 * closed, and only where the numbers can be compared with them.
 */
final class Counting
{
    public function __construct(private Owner $owner)
    {
    }

    /** The count that is open there, or a new one. */
    public function start(Institution $warehouse, ?string $note = null): WarehouseCount
    {
        $open = fn () => WarehouseCount::query()->where('open_at', $warehouse->id)->first();
        if ($there = $open()) {
            return $there;
        }
        try {
            $count = Ledger::transaction(fn () => WarehouseCount::create([
                'institution_id' => $warehouse->id, 'open_at' => $warehouse->id, 'note' => $note,
                'opened_by' => auth()->id(), 'opened_by_name' => self::me(),
            ]));
        } catch (UniqueConstraintViolationException) {
            return $open() ?? throw Refused::because('count', __('Try again.'));
        }
        AuditLog::log('warehouse.count_started', WarehouseCount::class, $count->id, null, ['institution_id' => $warehouse->id], $this->owner->root->id);

        return $count;
    }

    /** What this person found of one product; null takes their number away again. */
    public function say(WarehouseCount $count, WarehouseProduct $product, ?BigDecimal $qty): ?WarehouseCountLine
    {
        Ledger::prepare($count->institution_id, [$product->id]);

        return Ledger::transaction(function () use ($count, $product, $qty) {
            $count = WarehouseCount::query()->whereKey($count->id)->lockForUpdate()->firstOrFail();
            if (! $count->isOpen()) {
                throw Refused::because('count', __('This count was closed meanwhile. Your last number was not written.'));
            }
            $mine = WarehouseCountLine::query()->where('warehouse_count_id', $count->id)->where('warehouse_product_id', $product->id)->where('user_id', auth()->id());
            if ($qty === null) {
                $mine->delete();

                return null;
            }
            // The books and their last entry, of one moment.
            $row = Ledger::lock($count->institution_id, [$product->id])[$product->id];

            return WarehouseCountLine::query()->updateOrCreate(['warehouse_count_id' => $count->id, 'warehouse_product_id' => $product->id, 'user_id' => auth()->id()], [
                'user_name' => self::me(), 'qty' => (string) $qty->toScale(3), 'balance' => $row->qty,
                'after_entry' => $this->lastEntry($count->institution_id, $product->id), 'counted_at' => now(),
            ]);
        });
    }

    /** A product to be counted again from the start: the numbers of everybody are taken away. */
    public function again(WarehouseCount $count, WarehouseProduct $product): void
    {
        Ledger::transaction(function () use ($count, $product) {
            $count = WarehouseCount::query()->whereKey($count->id)->lockForUpdate()->firstOrFail();
            if ($count->isOpen()) {
                $count->lines()->where('warehouse_product_id', $product->id)->delete();
            }
        });
    }

    private function lastEntry(int $placeId, int $productId): int
    {
        return (int) WarehouseEntry::query()->where('institution_id', $placeId)->where('warehouse_product_id', $productId)->max('id');
    }

    /**
     * What closing the count would do, product by product. Nothing is written.
     *
     * state: same (as the books), differs, or again (the numbers saw different
     * balances, or differ from the books and goods moved since the first of
     * them: nobody can tell what is missing from what was on its way).
     *
     * @return Collection<int, array{product: WarehouseProduct, counted: BigDecimal, books: BigDecimal, difference: BigDecimal, state: string, people: list<array{name: ?string, qty: string}>, needs_cost: bool}> by product id
     */
    public function result(WarehouseCount $count): Collection
    {
        $lines = $count->lines()->with('product')->orderBy('id')->get()->groupBy('warehouse_product_id');
        $rows = WarehouseStock::query()->where('institution_id', $count->institution_id)->whereIn('warehouse_product_id', $lines->keys())->get()->keyBy('warehouse_product_id');
        $last = WarehouseEntry::query()->where('institution_id', $count->institution_id)->whereIn('warehouse_product_id', $lines->keys())
            ->groupBy('warehouse_product_id')->selectRaw('warehouse_product_id, max(id) as last_id')->toBase()->pluck('last_id', 'warehouse_product_id');

        return $lines->map(fn (Collection $of, int $id) => self::compare($of, $rows[$id] ?? null, (int) ($last[$id] ?? 0)));
    }

    /** @param  Collection<int, WarehouseCountLine>  $of  the numbers typed for one product */
    private static function compare(Collection $of, ?WarehouseStock $row, int $lastEntry): array
    {
        $counted = $of->reduce(fn (BigDecimal $sum, WarehouseCountLine $l) => $sum->plus($l->qty), BigDecimal::zero());
        $books = Num::of($of->first()->balance);
        $difference = $counted->minus($books);
        $sameBooks = $of->every(fn (WarehouseCountLine $l) => $books->isEqualTo($l->balance));
        // A number typed again is a later one, in the row of the earlier.
        $movedSince = $lastEntry !== (int) $of->min('after_entry');
        $state = match (true) {
            ! $sameBooks => 'again',
            $difference->isZero() => 'same',
            $movedSince => 'again',
            default => 'differs',
        };

        return [
            'product' => $of->first()->product,
            'counted' => $counted,
            'books' => $books,
            'difference' => $difference,
            'state' => $state,
            'people' => $of->map(fn (WarehouseCountLine $l) => ['name' => $l->user_name, 'qty' => Num::q($l->qty)])->values()->all(),
            'needs_cost' => $state === 'differs' && $difference->isGreaterThan(0) && (! $row || Ledger::unitCost($row) === null),
        ];
    }

    /**
     * The products held there that nobody has counted: not counted, which is
     * not the same as none.
     *
     * @return Collection<int, WarehouseStock>
     */
    public function notCounted(WarehouseCount $count): Collection
    {
        return WarehouseStock::query()->with('product')->where('institution_id', $count->institution_id)->where('qty', '>', 0)
            ->whereNotIn('warehouse_product_id', $count->lines()->select('warehouse_product_id'))->get()->sortBy(fn (WarehouseStock $s) => mb_strtolower((string) $s->product->name))->values();
    }

    /**
     * The books are put right by what was counted, and the count is closed.
     *
     * @param  array<int, BigDecimal>  $costs  by product id, for goods found that the books never knew a cost of
     */
    public function close(WarehouseCount $count, array $costs = []): WarehouseCount
    {
        return Ledger::transaction(function () use ($count, $costs) {
            $count = WarehouseCount::query()->whereKey($count->id)->lockForUpdate()->firstOrFail();
            if (! $count->isOpen()) {
                return $count;
            }
            $lines = $count->lines()->with('product')->orderBy('id')->get()->groupBy('warehouse_product_id');
            $stock = Ledger::lock($count->institution_id, $lines->keys());
            $result = ['counted' => $lines->count(), 'same' => 0, 'less' => 0, 'more' => 0, 'again' => []];
            foreach ($lines->sortKeys() as $id => $of) {
                $row = $stock[$id];
                $r = self::compare($of, $row, $this->lastEntry($count->institution_id, $id));
                if ($r['state'] === 'again') {
                    $result['again'][] = ['product' => $r['product']->uuid, 'name' => $r['product']->name];

                    continue;
                }
                if ($r['state'] === 'same') {
                    $result['same']++;

                    continue;
                }
                $about = ['warehouse_count_id' => $count->id];
                if ($r['difference']->isNegative()) {
                    $off = $r['difference']->negated();
                    Ledger::write($row, WarehouseEntry::COUNT, $r['difference'], Ledger::valueOut($row, $off)->negated(), 'count:'.$count->id.':'.$id, $about);
                    $result['less']++;
                } else {
                    $cost = Ledger::unitCost($row) ?? $costs[$id] ?? null;
                    if (! $cost || ! $cost->isGreaterThan(0)) {
                        throw Refused::because('costs.'.$id, __(':name: more were found than the books knew, and nobody has said what one cost. Write it.', ['name' => $r['product']->name]));
                    }
                    Ledger::write($row, WarehouseEntry::COUNT, $r['difference'], Num::cents($cost->multipliedBy($r['difference'])), 'count:'.$count->id.':'.$id, $about);
                    $result['more']++;
                }
            }
            $count->update(['open_at' => null, 'closed_at' => now(), 'closed_by' => auth()->id(), 'closed_by_name' => self::me(), 'result' => $result]);
            AuditLog::log('warehouse.counted', WarehouseCount::class, $count->id, null, ['institution_id' => $count->institution_id, 'products' => $result['counted'], 'differences' => $result['less'] + $result['more']], $this->owner->root->id);

            return $count;
        });
    }

    /** A count started by mistake: only one in which nobody has typed anything. */
    public function drop(WarehouseCount $count): void
    {
        Ledger::transaction(function () use ($count) {
            $count = WarehouseCount::query()->whereKey($count->id)->lockForUpdate()->firstOrFail();
            if (! $count->isOpen()) {
                throw Refused::because('count', __('This count was closed meanwhile, so it stays in the list.'));
            }
            if ($count->lines()->exists()) {
                throw Refused::because('count', __('Somebody has counted something already. Close the count instead.'));
            }
            $count->delete();
        });
    }

    /**
     * Goods broken, spoiled, stolen or otherwise gone.
     *
     * @param  list<array{product: WarehouseProduct, qty: BigDecimal, reason: string}>  $lines
     */
    public function lose(Institution $warehouse, string $uuid, array $lines, ?string $note): void
    {
        $uuid = strtolower($uuid);
        if ($lines === []) {
            throw Refused::because('lines', __('Add at least one product.'));
        }
        $done = fn () => WarehouseEntry::query()->where('institution_id', $warehouse->id)->where('once', 'form:'.$uuid.':0')->exists();
        if ($done()) {
            return;
        }
        $products = array_map(fn ($l) => $l['product']->id, $lines);
        Ledger::prepare($warehouse->id, $products);
        try {
            Ledger::transaction(function () use ($warehouse, $uuid, $lines, $note, $products, $done) {
                $stock = Ledger::lock($warehouse->id, $products);
                // The button pressed twice: the first was written while this one waited for the stock.
                if ($done()) {
                    return;
                }
                // One product may be on several lines, some broken and some stolen: together at most what is held.
                $lost = [];
                foreach ($lines as $l) {
                    $lost[$l['product']->id] = $l['qty']->plus($lost[$l['product']->id] ?? 0);
                }
                foreach ($lines as $l) {
                    [$held, $qty] = [$stock[$l['product']->id]->qty, $lost[$l['product']->id]];
                    if ($qty->isGreaterThan($held)) {
                        throw Refused::because('lines', __(':name: the warehouse holds :held, so :qty cannot be written off.', ['name' => $l['product']->name, 'held' => Num::q($held), 'qty' => Num::q($qty)]));
                    }
                }
                foreach (array_values($lines) as $i => $l) {
                    $row = $stock[$l['product']->id];
                    Ledger::write($row, WarehouseEntry::LOSS, $l['qty']->negated(), Ledger::valueOut($row, $l['qty'])->negated(), 'form:'.$uuid.':'.$i, ['reason' => $l['reason'], 'note' => $note]);
                }
                AuditLog::log('warehouse.loss', Institution::class, $warehouse->id, null, ['institution_id' => $warehouse->id, 'products' => count($lines)], $this->owner->root->id);
            });
        } catch (UniqueConstraintViolationException $e) {
            if (! $done()) {
                throw $e;
            }
        }
    }

    private static function me(): ?string
    {
        return auth()->user() ? mb_substr((string) auth()->user()->name, 0, 191) : null;
    }
}
