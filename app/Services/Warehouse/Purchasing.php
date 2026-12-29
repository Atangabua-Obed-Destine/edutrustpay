<?php

namespace App\Services\Warehouse;

use App\Models\AuditLog;
use App\Models\Institution;
use App\Models\Purchase;
use App\Models\PurchaseLine;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\WarehouseEntry;
use App\Models\WarehouseProduct;
use App\Models\WarehouseStock;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * What a warehouse buys, what is owed for it and what is paid.
 *
 * `paid` on a purchase is changed only here, with the purchase locked, and is
 * never more than its total. A purchase typed wrong is corrected line by line,
 * at any time: the debt changes by the whole difference, the stock by the part
 * of it that is still held. The rest left with goods already sent.
 */
final class Purchasing
{
    public function __construct(private Owner $owner)
    {
    }

    /** The supplier of this name, added when the owner has none like it. */
    public function supplier(string $name, ?string $phone = null, ?string $note = null): Supplier
    {
        $name = mb_substr(Str::squish($name), 0, 191);
        if ($name === '') {
            throw Refused::because('supplier', __('Write the name of the supplier.'));
        }
        $there = fn () => $this->owner->suppliers()->where('name_key', Supplier::key($name))->first();
        if ($held = $there()) {
            if (! $held->is_active) {
                $held->update(['is_active' => true]);
            }

            return $held;
        }

        try {
            $supplier = Ledger::transaction(fn () => Supplier::create(['body_id' => $this->owner->root->id, 'name' => $name, 'phone' => $phone, 'note' => $note]));
        } catch (UniqueConstraintViolationException) {
            return $there() ?? throw Refused::because('supplier', __('Try again.'));
        }
        AuditLog::log('warehouse.supplier_added', Supplier::class, $supplier->id, null, ['supplier' => $supplier->name], $this->owner->root->id);

        return $supplier;
    }

    /**
     * Goods bought. $paidNow is what was handed over with them.
     *
     * @param  array{uuid: string, supplier: ?Supplier, bought_on: string, due_on?: ?string, invoice?: ?string, note?: ?string}  $head
     * @param  list<array{product: WarehouseProduct, qty: BigDecimal, cost: BigDecimal}>  $lines
     * @param  array{amount: BigDecimal, method: string, paid_by?: ?string}|null  $paidNow
     */
    public function buy(Institution $warehouse, array $head, array $lines, ?array $paidNow = null): Purchase
    {
        if ($there = $this->already($warehouse, $head['uuid'])) {
            return $there;
        }
        $total = $this->totalOf($lines);
        $paid = $paidNow['amount'] ?? BigDecimal::zero();
        if ($paid->isGreaterThan($total)) {
            throw Refused::because('paid', __('More was paid (:paid) than the goods cost (:total).', ['paid' => money_text((string) $paid), 'total' => money_text((string) $total)]));
        }
        if (! $head['supplier'] && ! $paid->isEqualTo($total)) {
            throw Refused::because('supplier', __('Say who the supplier is, or that everything was paid: something is still owed.'));
        }

        return $this->bring($warehouse, $head + ['kind' => Purchase::GOODS], $lines, $total, $paid, function (Purchase $purchase) use ($paid, $paidNow, $head, $lines) {
            if ($paid->isGreaterThan(0)) {
                $this->row($purchase, $purchase->uuid, $paid, $head['bought_on'], $paidNow['method'], null, ['with_purchase' => true, 'paid_by' => $paidNow['paid_by'] ?? null]);
            }
            $this->log('warehouse.bought', $purchase, ['products' => count($lines)]);
        });
    }

    /**
     * What was in the warehouse on the day it was brought into the console.
     * Only for a product nothing was ever written about there: the others are
     * left as they are, and counted. Kept like a purchase that nobody is owed
     * for, so that a wrong figure in it is corrected the same way.
     *
     * @param  list<array{product: WarehouseProduct, qty: BigDecimal, cost: BigDecimal}>  $lines
     * @return array{purchase: ?Purchase, had: list<string>}
     */
    public function open(Institution $warehouse, string $uuid, array $lines): array
    {
        if ($there = $this->already($warehouse, $uuid)) {
            return ['purchase' => $there, 'had' => []];
        }
        $this->totalOf($lines);
        $has = WarehouseEntry::query()->where('institution_id', $warehouse->id)->whereIn('warehouse_product_id', array_map(fn ($l) => $l['product']->id, $lines))->distinct()->pluck('warehouse_product_id')->flip();
        $had = $new = [];
        foreach ($lines as $l) {
            if ($has->has($l['product']->id)) {
                $had[] = $l['product']->name;
            } else {
                $new[] = $l;
                $has[$l['product']->id] = true;
            }
        }
        if ($new === []) {
            throw Refused::because('lines', __('Something is already written about each of these products here. Count them instead.'));
        }
        $total = $this->totalOf($new);
        $purchase = $this->bring($warehouse, ['uuid' => $uuid, 'supplier' => null, 'bought_on' => local_today()->toDateString(), 'kind' => Purchase::OPENING], $new, $total, $total, fn (Purchase $p) => AuditLog::log('warehouse.opened', Institution::class, $warehouse->id, null, ['institution_id' => $warehouse->id, 'products' => count($new)], $this->owner->root->id));

        return ['purchase' => $purchase, 'had' => $had];
    }

    /** A debt from before the warehouse was kept here: a sum owed to somebody, and no goods. */
    public function owedFromBefore(Institution $warehouse, string $uuid, Supplier $supplier, BigDecimal $amount, string $since, ?string $dueOn, ?string $note): Purchase
    {
        if ($there = $this->already($warehouse, $uuid)) {
            return $there;
        }
        if (! $amount->isGreaterThan(0)) {
            throw Refused::because('amount', __('Write how much is owed.'));
        }

        return $this->bring($warehouse, ['uuid' => $uuid, 'supplier' => $supplier, 'bought_on' => $since, 'due_on' => $dueOn, 'note' => $note, 'kind' => Purchase::BEFORE], [], $amount, BigDecimal::zero(), fn (Purchase $p) => $this->log('warehouse.debt_entered', $p));
    }

    /** @param  list<array{product: WarehouseProduct, qty: BigDecimal, cost: BigDecimal}>  $lines */
    private function totalOf(array $lines): BigDecimal
    {
        if ($lines === []) {
            throw Refused::because('lines', __('Add at least one product.'));
        }
        $total = BigDecimal::zero();
        foreach ($lines as $l) {
            if (! $l['qty']->isGreaterThan(0) || ! $l['cost']->isGreaterThan(0)) {
                throw Refused::because('lines', __(':name: write how many, and what one cost.', ['name' => $l['product']->name]));
            }
            $total = $total->plus(Num::cents($l['cost']->multipliedBy($l['qty'])));
        }
        self::believable($total);

        return $total;
    }

    /** More than any purchase, and near what a column holds: a barcode scanned into the wrong box. */
    private static function believable(BigDecimal $total): void
    {
        if ($total->isGreaterThan('1000000000000')) {
            throw Refused::because('lines', __('That comes to :total. Look at the quantities and the costs again.', ['total' => money_text((string) $total)]));
        }
    }

    /** Writes a purchase, its lines and their goods, all or nothing. */
    private function bring(Institution $warehouse, array $head, array $lines, BigDecimal $total, BigDecimal $paid, \Closure $then): Purchase
    {
        $opening = $head['kind'] === Purchase::OPENING;
        $products = array_map(fn ($l) => $l['product']->id, $lines);
        Ledger::prepare($warehouse->id, $products);

        try {
            return Ledger::transaction(function () use ($warehouse, $head, $lines, $total, $paid, $then, $opening, $products) {
                $stock = Ledger::lock($warehouse->id, $products);
                $purchase = Purchase::create($this->who() + [
                    'uuid' => strtolower($head['uuid']), 'institution_id' => $warehouse->id, 'supplier_id' => $head['supplier']?->id, 'kind' => $head['kind'],
                    'bought_on' => $head['bought_on'], 'due_on' => $head['due_on'] ?? null, 'invoice' => $head['invoice'] ?? null, 'note' => $head['note'] ?? null,
                    'total' => Num::m($total), 'paid' => Num::m($paid),
                ]);
                foreach ($lines as $i => $l) {
                    $id = $l['product']->id;
                    $line = $purchase->lines()->create([
                        'institution_id' => $warehouse->id, 'warehouse_product_id' => $id, 'position' => $i + 1,
                        'qty' => (string) $l['qty']->toScale(3), 'unit_cost' => Num::m($l['cost']), 'total' => Num::m($l['cost']->multipliedBy($l['qty'])),
                    ]);
                    Ledger::write($stock[$id], $opening ? WarehouseEntry::OPENING : WarehouseEntry::PURCHASE, $l['qty'], Num::of($line->total), self::cameIn($line, $opening), ['purchase_line_id' => $line->id, 'happened_on' => $head['bought_on']]);
                }
                $then($purchase);

                return $purchase;
            });
        } catch (UniqueConstraintViolationException $e) {
            // The other half of a double click, or somebody else who entered the first stock of one of them.
            return $this->already($warehouse, $head['uuid'])
                ?? throw ($opening ? Refused::because('lines', __('Somebody entered the first stock of one of these products a moment ago. Look at the page again.')) : $e);
        }
    }

    /** The name of the entry a line's goods came in with. */
    private static function cameIn(PurchaseLine $line, bool $opening): string
    {
        return $opening ? 'opening:'.$line->institution_id.':'.$line->warehouse_product_id : 'purchase:'.$line->id;
    }

    // Paying --------------------------------------------------------------

    /**
     * How one sum is split over what is owed to a supplier: what is due first
     * is paid first, then the oldest.
     *
     * @param  Collection<int, Purchase>  $owing
     * @return array<int, BigDecimal> by purchase id, only those that get something
     */
    public static function split(BigDecimal $sum, Collection $owing): array
    {
        $out = [];
        foreach ($owing->sortBy(fn (Purchase $p) => ($p->due_on ?? $p->bought_on)->toDateString().str_pad((string) $p->id, 12, '0', STR_PAD_LEFT)) as $p) {
            $part = Num::min($sum, Num::of($p->owed()));
            if ($part->isGreaterThan(0)) {
                $out[$p->id] = Num::cents($part);
                $sum = $sum->minus($part);
            }
        }

        return $out;
    }

    /**
     * One sum given to a supplier, over one or more of his purchases.
     *
     * @param  Collection<int, Institution>  $warehouses  those the person may open
     * @param  array<int, BigDecimal>  $parts  by purchase id
     */
    public function pay(Supplier $supplier, Collection $warehouses, string $uuid, array $parts, string $on, string $method, ?string $note): void
    {
        $uuid = strtolower($uuid);
        $done = fn () => SupplierPayment::query()->where('uuid', $uuid)->where('supplier_id', $supplier->id)->exists();
        $parts = array_filter($parts, fn (BigDecimal $a) => $a->isGreaterThan(0));
        if ($done()) {
            return;
        }
        if ($parts === []) {
            throw Refused::because('amount', __('Write how much was paid.'));
        }

        try {
            Ledger::transaction(function () use ($supplier, $warehouses, $uuid, $parts, $on, $method, $note, $done) {
                $purchases = $this->owner->purchases($warehouses)->where('supplier_id', $supplier->id)->whereIn('id', array_keys($parts))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                if ($done()) {
                    return;
                }
                foreach ($parts as $id => $amount) {
                    $p = $purchases[$id] ?? throw Refused::because('amount', __('One of these purchases is not of this supplier. Look at the page again.'));
                    if ($p->cancelled_at || $amount->isGreaterThan(Num::of($p->owed()))) {
                        throw Refused::because('amount', $p->cancelled_at
                            ? __('The purchase of :day was cancelled meanwhile. Look at the page again.', ['day' => $p->bought_on->translatedFormat('j F Y')])
                            : __('Only :owed is still owed for the purchase of :day.', ['owed' => money_text($p->owed()), 'day' => $p->bought_on->translatedFormat('j F Y')]));
                    }
                    $this->row($p, $uuid, $amount, $on, $method, $note);
                    $p->update(['paid' => Num::m(Num::of($p->paid)->plus($amount))]);
                }
                AuditLog::log('warehouse.paid', Supplier::class, $supplier->id, null, ['institution_id' => $purchases->first()->institution_id, 'supplier' => $supplier->name, 'purchases' => count($parts)], $this->owner->root->id);
            });
        } catch (UniqueConstraintViolationException $e) {
            if (! $done()) {
                throw $e;
            }
        }
    }

    /** Adds the row; the caller brings `paid` of the purchase along. */
    private function row(Purchase $purchase, string $uuid, BigDecimal $amount, string $on, string $method, ?string $note, array $more = []): void
    {
        SupplierPayment::create($more + $this->who() + [
            'uuid' => $uuid, 'purchase_id' => $purchase->id, 'institution_id' => $purchase->institution_id, 'supplier_id' => $purchase->supplier_id,
            'amount' => Num::m($amount), 'paid_on' => $on, 'method' => $method, 'note' => $note,
        ]);
    }

    /**
     * The sum was not paid after all: every part of it is taken off again.
     *
     * @param  Collection<int, Institution>  $warehouses
     */
    public function cancelPayment(Collection $warehouses, string $uuid, string $why): void
    {
        $uuid = strtolower($uuid);
        Ledger::transaction(function () use ($warehouses, $uuid, $why) {
            $ids = SupplierPayment::query()->where('uuid', $uuid)->pluck('purchase_id');
            $purchases = $this->owner->purchases($warehouses)->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            // A sum that also covers another warehouse's purchases is cancelled by somebody who may open both.
            abort_unless($ids->isNotEmpty() && $purchases->count() === $ids->unique()->count(), 404);
            $rows = SupplierPayment::query()->where('uuid', $uuid)->standing()->orderBy('id')->lockForUpdate()->get();
            if ($rows->isEmpty()) {
                throw Refused::because('payment', __('This payment was already cancelled.'));
            }
            foreach ($rows as $row) {
                $p = $purchases[$row->purchase_id];
                if ($p->supplier_id === null) {
                    throw Refused::because('payment', __('This was paid on the spot, to nobody by name. Cancel the purchase itself.'));
                }
                $p->update(['paid' => Num::m(Num::of($p->paid)->minus($row->amount))]);
                $row->update($this->ended($why));
            }
            $this->log('warehouse.payment_cancelled', $purchases->first(), ['why' => $why]);
        });
    }

    // Putting a purchase right ----------------------------------------------

    /**
     * What a line should have said, of a purchase or of the first stock. The
     * debt changes by the whole difference, the stock by what of it is there.
     *
     * @return BigDecimal the difference that left with goods already sent: above zero, they went out too dear
     */
    public function correct(PurchaseLine $line, string $uuid, BigDecimal $qty, BigDecimal $cost, ?string $why): BigDecimal
    {
        if (! $cost->isGreaterThan(0)) {
            throw Refused::because('unit_cost', __('Write what one cost.'));
        }

        return Ledger::transaction(function () use ($line, $uuid, $qty, $cost, $why) {
            $purchase = Purchase::query()->whereKey($line->purchase_id)->lockForUpdate()->firstOrFail();
            $line = PurchaseLine::query()->whereKey($line->id)->lockForUpdate()->firstOrFail();
            if (collect((array) $line->corrections)->contains('uuid', strtolower($uuid))) {
                return BigDecimal::zero();
            }
            if ($purchase->cancelled_at) {
                throw Refused::because('qty', __('This purchase was cancelled.'));
            }
            $is = Num::cents($cost->multipliedBy($qty));
            $total = Num::of($purchase->total)->minus($line->total)->plus($is);
            self::believable($total);
            // Nobody is owed: what was paid is what it cost.
            $settled = $purchase->supplier_id === null;
            if (! $settled && $total->isLessThan($purchase->paid)) {
                throw Refused::because('qty', __(':paid was already paid for this purchase, more than it would then cost (:total). Cancel or correct the payment first.', ['paid' => money_text($purchase->paid), 'total' => money_text((string) $total)]));
            }

            $opening = $purchase->kind === Purchase::OPENING;
            $stock = Ledger::lock($line->institution_id, [$line->warehouse_product_id])[$line->warehouse_product_id];
            $away = $this->putRight($stock, $opening ? WarehouseEntry::OPENING_CORRECTED : WarehouseEntry::PURCHASE_CORRECTED, self::cameIn($line, $opening),
                'correct:'.strtolower($uuid).':'.$line->id, Num::of($line->qty), Num::of($line->unit_cost), $qty, $cost, ['purchase_line_id' => $line->id, 'note' => $why]);

            $line->update([
                'corrections' => [...(array) $line->corrections, [
                    'uuid' => strtolower($uuid), 'at' => now()->toIso8601String(), 'by' => $this->who()['user_name'], 'why' => $why,
                    'qty' => $line->qty, 'unit_cost' => $line->unit_cost, 'to_qty' => (string) $qty->toScale(3), 'to_unit_cost' => Num::m($cost), 'away' => Num::m($away),
                ]],
                'qty' => (string) $qty->toScale(3), 'unit_cost' => Num::m($cost), 'total' => (string) $is,
            ]);
            $purchase->update(['total' => Num::m($total)] + ($settled ? ['paid' => Num::m($total)] : []));
            if ($settled && ! $opening) {
                SupplierPayment::query()->where('purchase_id', $purchase->id)->standing()->where('with_purchase', true)->update(['amount' => Num::m($total), 'updated_at' => now()]);
            }
            $this->log('warehouse.purchase_corrected', $purchase, ['product' => $line->product->name]);

            return $away;
        });
    }

    /**
     * Stock that came in at a wrong quantity or cost, put right in the books.
     *
     * @param  string  $cameIn  `once` of the entry it came in with
     * @return BigDecimal the difference no longer in the stock, because the goods it was on have left
     */
    private function putRight(WarehouseStock $stock, string $kind, string $cameIn, string $once, BigDecimal $oldQty, BigDecimal $oldCost, BigDecimal $newQty, BigDecimal $newCost, array $about): BigDecimal
    {
        $away = BigDecimal::zero();
        // First the cost of what was typed, as far as it is still held.
        $wrong = Num::cents($newCost->minus($oldCost)->multipliedBy($oldQty));
        if (! $wrong->isZero()) {
            $here = Num::of($stock->qty)->isGreaterThan(0) ? Num::cents($wrong->multipliedBy($this->share($stock, $cameIn, (int) $about['purchase_line_id']))) : BigDecimal::zero();
            $here = Num::max($here, Num::of($stock->value)->negated());
            if (! $here->isZero()) {
                Ledger::write($stock, $kind, BigDecimal::zero(), $here, $once.':c', $about);
            }
            $away = $here->minus($wrong);
        }

        // Then the quantity, in or out at what it really cost.
        $more = $newQty->minus($oldQty);
        if (! $more->isZero()) {
            if ($more->negated()->isGreaterThan($stock->qty)) {
                throw Refused::because('qty', Num::of($stock->qty)->isGreaterThan(0)
                    ? __('Only :held of them are still in the warehouse, so at most :held can be taken off.', ['held' => Num::q($stock->qty)])
                    : __('None of them is in the warehouse any more, so none can be taken off.'));
            }
            Ledger::write($stock, $kind, $more, $this->valueOf($stock, $more, $newCost), $once.':q', $about);
        }

        return Num::cents($away);
    }

    /** What goods added or taken off at their own cost are worth: at the average when taking their own would leave the rest at nothing. */
    private function valueOf(WarehouseStock $stock, BigDecimal $more, BigDecimal $cost): BigDecimal
    {
        $value = Num::cents($cost->multipliedBy($more));
        if (! $more->isNegative()) {
            return $value;
        }
        $rest = Num::of($stock->qty)->plus($more);
        $worth = Num::of($stock->value)->plus($value);

        return $rest->isGreaterThan(0) && ! $worth->isGreaterThan(0) ? Ledger::valueOut($stock, $more->negated())->negated() : $value;
    }

    /**
     * What part of the value goods came in with is still in the stock: 1 when
     * nothing has left since. Everything that leaves at the average takes its
     * part along; a delivery that comes back brings its own part again. Counted
     * in pieces of the line, so that a quantity corrected before is followed.
     */
    private function share(WarehouseStock $stock, string $cameIn, int $lineId): BigDecimal
    {
        $in = WarehouseEntry::query()->where('once', $cameIn)->first();
        if (! $in) {
            return BigDecimal::zero();
        }
        // How many pieces the line says it brought, and how many of them are still here.
        $brought = $share = Num::of($in->qty);
        /** @var array<string, array{0: BigDecimal, 1: BigDecimal}> what each delivery took along, and how many pieces it was */
        $took = [];
        $later = WarehouseEntry::query()->where('institution_id', $stock->institution_id)->where('warehouse_product_id', $stock->warehouse_product_id)
            ->where('id', '>', $in->id)->orderBy('id')->get(['id', 'kind', 'qty', 'qty_after', 'branch_move_id', 'move_line', 'purchase_line_id']);
        foreach ($later as $e) {
            $qty = Num::of($e->qty);
            $after = Num::of($e->qty_after);
            $before = $after->minus($qty);
            $delivery = $e->branch_move_id.':'.$e->move_line;
            if (in_array($e->kind, [WarehouseEntry::SENT_CANCELLED, WarehouseEntry::CAME_BACK, WarehouseEntry::LATE_RECEIPT], true)) {
                if (isset($took[$delivery])) {
                    // As much of its part as the pieces that come back, or leave again.
                    [$part, $pieces] = $took[$delivery];
                    $share = $share->plus($part->multipliedBy($qty)->dividedBy($pieces, 12, RoundingMode::HALF_UP));
                }
            } elseif (in_array($e->kind, [WarehouseEntry::SENT, WarehouseEntry::LOSS, WarehouseEntry::COUNT], true) && $before->isGreaterThan(0)) {
                $next = $share->multipliedBy($after)->dividedBy($before, 12, RoundingMode::HALF_UP);
                if ($e->kind === WarehouseEntry::SENT) {
                    $took[$delivery] = [$share->minus($next), $qty->abs()];
                }
                $share = $next;
            } elseif (in_array($e->kind, [WarehouseEntry::PURCHASE_CORRECTED, WarehouseEntry::OPENING_CORRECTED], true) && (int) $e->purchase_line_id === $lineId) {
                $brought = $brought->plus($qty);
                $share = Num::max(BigDecimal::zero(), $share->plus($qty));
            }
            if ($after->isZero()) {
                $share = BigDecimal::zero();
            }
        }

        return $brought->isGreaterThan(0) ? Num::max(BigDecimal::zero(), Num::min($share->dividedBy($brought, 12, RoundingMode::HALF_UP), BigDecimal::one())) : BigDecimal::zero();
    }

    /** The purchase never was: its goods leave the stock, its debt is gone. */
    public function cancel(Purchase $purchase, string $why): void
    {
        Ledger::transaction(function () use ($purchase, $why) {
            $purchase = Purchase::query()->whereKey($purchase->id)->lockForUpdate()->firstOrFail();
            if ($purchase->cancelled_at) {
                throw Refused::because('why', __('This purchase was already cancelled.'));
            }
            $payments = $purchase->payments()->standing()->lockForUpdate()->get();
            if ($payments->contains(fn (SupplierPayment $p) => ! $p->with_purchase)) {
                throw Refused::because('why', __('It has payments. Cancel them first, or correct the purchase instead.'));
            }
            $lines = $purchase->lines()->with('product')->lockForUpdate()->get();
            $stock = Ledger::lock($purchase->institution_id, $lines->pluck('warehouse_product_id'));
            $short = $lines->groupBy('warehouse_product_id')
                ->filter(fn (Collection $of, int $id) => $of->reduce(fn (BigDecimal $sum, PurchaseLine $l) => $sum->plus($l->qty), BigDecimal::zero())->isGreaterThan($stock[$id]->qty))
                ->map(fn (Collection $of) => $of->first()->product->name)->values()->all();
            if ($short) {
                throw Refused::because('why', __('Some of its goods have left the warehouse (:names). Correct the lines instead.', ['names' => implode(', ', array_slice($short, 0, 5))]));
            }
            foreach ($lines as $l) {
                $off = Num::of($l->qty)->negated();
                if ($off->isZero()) {
                    continue;
                }
                $row = $stock[$l->warehouse_product_id];
                Ledger::write($row, WarehouseEntry::PURCHASE_CANCELLED, $off, $this->valueOf($row, $off, Num::of($l->unit_cost)), 'purchase:'.$l->id.':cancelled', ['purchase_line_id' => $l->id, 'note' => $why]);
            }
            foreach ($payments as $p) {
                $p->update($this->ended($why));
            }
            $purchase->update(['paid' => '0.00'] + $this->ended($why));
            $this->log('warehouse.purchase_cancelled', $purchase, ['why' => $why]);
        });
    }

    // -----------------------------------------------------------------------

    private function already(Institution $warehouse, string $uuid): ?Purchase
    {
        return Purchase::query()->where('uuid', strtolower($uuid))->where('institution_id', $warehouse->id)->first();
    }

    /** @return array{user_id: ?int, user_name: ?string} */
    private function who(): array
    {
        return ['user_id' => auth()->id(), 'user_name' => auth()->user() ? mb_substr((string) auth()->user()->name, 0, 191) : null];
    }

    /** @return array<string, mixed> */
    private function ended(string $why): array
    {
        return ['cancelled_at' => now(), 'cancelled_by_name' => $this->who()['user_name'], 'cancelled_why' => mb_substr($why, 0, 500)];
    }

    /** No amount in the record of who did what: it is read by people who may not see what goods cost. */
    private function log(string $action, Purchase $p, array $more = []): void
    {
        AuditLog::log($action, Purchase::class, $p->id, null, ['institution_id' => $p->institution_id, 'supplier' => $p->supplier?->name] + $more, $this->owner->root->id);
    }
}
