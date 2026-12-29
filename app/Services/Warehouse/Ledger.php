<?php

namespace App\Services\Warehouse;

use App\Models\WarehouseEntry;
use App\Models\WarehouseStock;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The only way what a warehouse holds is ever changed.
 *
 * Cost is the weighted average of what is held. Goods leave at that average,
 * unless they are the same goods as an earlier entry's (a delivery taken back,
 * a purchase cancelled): then they carry that entry's own value. The value
 * never goes below zero, and nothing is left of it when nothing is held.
 *
 * A step: prepare() the balance rows, open a transaction(), lock() them in the
 * order of the product, decide from the locked rows, and write(). Each entry
 * names its step in `once`, so a step repeated writes nothing twice.
 */
final class Ledger
{
    /**
     * A transaction that reads what is there now and not what was there when
     * it began, tried again when two people got in each other's way. Inside
     * another one it is part of that one.
     *
     * @template T
     *
     * @param  \Closure(): T  $do
     * @return T
     */
    public static function transaction(\Closure $do)
    {
        $db = DB::connection();
        if ($db->transactionLevel() > 0 || ! in_array($db->getDriverName(), ['mysql', 'mariadb'], true)) {
            return DB::transaction($do, 3);
        }

        // Two numbers read apart must be of the same moment as the lock just taken, not of one before the wait for it.
        $db->statement('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
        try {
            return DB::transaction($do, 3);
        } finally {
            $db->statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        }
    }

    /**
     * The balance rows of these products, made when they are missing. Before
     * the transaction: an insert that finds the row already there leaves a lock
     * on it, and two people doing so would each wait for the other.
     *
     * @param  iterable<int, int>  $productIds
     */
    public static function prepare(int $placeId, iterable $productIds): void
    {
        $ids = collect($productIds)->map(fn ($id) => (int) $id)->unique()->filter();
        $there = WarehouseStock::query()->where('institution_id', $placeId)->whereIn('warehouse_product_id', $ids)->pluck('warehouse_product_id');
        $now = now();
        foreach ($ids->diff($there)->sort()->chunk(200) as $chunk) {
            WarehouseStock::query()->insertOrIgnore($chunk->map(fn (int $id) => [
                'institution_id' => $placeId, 'warehouse_product_id' => $id, 'qty' => 0, 'value' => 0, 'created_at' => $now, 'updated_at' => $now,
            ])->values()->all());
        }
    }

    /**
     * The balances of these products, locked, in the order of the product.
     *
     * @param  iterable<int, int>  $productIds
     * @return array<int, WarehouseStock> by product
     */
    public static function lock(int $placeId, iterable $productIds): array
    {
        $ids = collect($productIds)->map(fn ($id) => (int) $id)->unique()->filter()->sort()->values();

        return WarehouseStock::query()->where('institution_id', $placeId)->whereIn('warehouse_product_id', $ids)
            ->orderBy('warehouse_product_id')->lockForUpdate()->get()->keyBy('warehouse_product_id')->all();
    }

    /** What one of them cost on average; the last average known when none is held; null when it was never known. */
    public static function unitCost(WarehouseStock $row): ?BigDecimal
    {
        $qty = Num::of($row->qty);
        $value = Num::of($row->value);

        return $qty->isGreaterThan(0) && $value->isGreaterThan(0)
            ? Num::cost($value->dividedBy($qty, 2, RoundingMode::HALF_UP))
            : Num::cost($row->last_cost);
    }

    /** What $qty of what is held is worth when it leaves: never more than there is, and all of it when everything leaves. */
    public static function valueOut(WarehouseStock $row, BigDecimal $qty): BigDecimal
    {
        $held = Num::of($row->qty);
        $value = Num::of($row->value);
        if ($qty->isGreaterThanOrEqualTo($held)) {
            return Num::cents($value);
        }

        return Num::min(Num::cents((self::unitCost($row) ?? BigDecimal::zero())->multipliedBy($qty)), Num::cents($value));
    }

    /**
     * Write one entry and bring the balance along. $qty and $value are signed.
     *
     * @param  array<string, mixed>  $about  reason, note, purchase_line_id, branch_move_id, move_line, warehouse_count_id, happened_on, and user_name when it is nobody of this console
     */
    public static function write(WarehouseStock $row, string $kind, BigDecimal $qty, BigDecimal $value, string $once, array $about = []): WarehouseEntry
    {
        $held = Num::of($row->qty)->plus($qty);
        if ($held->isNegative()) {
            throw new \LogicException('More would leave the warehouse than it holds: product '.$row->warehouse_product_id.', '.$once.'.');
        }

        // Nothing held is worth nothing, and what is held is never worth less than that.
        $worth = Num::of($row->value)->plus(Num::cents($value));
        if ($held->isZero() || $worth->isNegative()) {
            $worth = BigDecimal::zero();
        }
        $value = $worth->minus($row->value);

        $row->qty = (string) $held->toScale(3);
        $row->value = (string) Num::cents($worth);
        if ($held->isGreaterThan(0) && $worth->isGreaterThan(0) && ($unit = Num::cost($worth->dividedBy($held, 2, RoundingMode::HALF_UP)))) {
            $row->last_cost = (string) $unit;
        }
        $row->save();

        $user = auth()->user();

        return WarehouseEntry::create($about + [
            'institution_id' => $row->institution_id,
            'warehouse_product_id' => $row->warehouse_product_id,
            'kind' => $kind,
            'qty' => (string) $qty->toScale(3),
            'value' => (string) Num::cents($value),
            'qty_after' => $row->qty,
            'value_after' => $row->value,
            'user_id' => $user?->id,
            'user_name' => $user ? Str::limit((string) $user->name, 180, '') : null,
            'happened_on' => local_today()->toDateString(),
            'once' => $once,
        ]);
    }

    /** Has this step been written already? */
    public static function has(string $once): bool
    {
        return WarehouseEntry::query()->where('once', $once)->exists();
    }
}
