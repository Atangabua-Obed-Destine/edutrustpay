<?php

namespace App\Services\Warehouse;

use App\Models\AuditLog;
use App\Models\BranchMove;
use App\Models\Institution;
use App\Models\WarehouseEntry;
use App\Models\WarehouseProduct;
use App\Models\WarehouseStock;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use EdutrustPay\Contract\Move;
use EdutrustPay\Contract\Shop;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * The warehouse's side of goods between it and the branches: what a shop's own
 * system does by itself, people do here.
 *
 * Every step locks the move first and the stock after it, and changes both or
 * neither. What was sent leaves the stock at the average cost, which the line
 * then carries to the branch; whatever happens to it later is worth what it
 * was worth when it left.
 */
final class Dispatch
{
    private Catalogue $catalogue;

    private Lines $lines;

    public function __construct(private Owner $owner, private Codes $codes)
    {
        $this->catalogue = new Catalogue($owner, $codes);
        $this->lines = new Lines($owner, $codes);
    }

    /**
     * Goods sent to a branch without being asked for.
     *
     * @param  array{id: string, name: string}|null  $place  the location they go to; null: the branch decides
     * @param  list<array{product: WarehouseProduct, qty: BigDecimal, sku?: ?string, as_new?: bool}>  $lines
     *                                                        sku: matched on the spot to that product of the branch
     */
    public function send(Institution $warehouse, Institution $branch, ?array $place, array $lines, ?string $note, string $uuid): BranchMove
    {
        $uuid = strtolower($uuid);
        $there = fn () => BranchMove::withoutGlobalScopes()->where('uuid', $uuid)->where('from_institution_id', $warehouse->id)->first();
        if ($move = $there()) {
            return $move;
        }

        $one = [];
        foreach ($lines as $l) {
            $id = $l['product']->id;
            if (! $l['qty']->isGreaterThan(0)) {
                throw Refused::because('lines', __(':name: write how many, above zero.', ['name' => $l['product']->name]));
            }
            // On two lines: added up, with what was said of it on either.
            $one[$id] = isset($one[$id]) ? ['qty' => $one[$id]['qty']->plus($l['qty'])] + array_filter($one[$id]) + $l : $l;
        }
        $lines = array_values($one);
        $this->countable($lines);

        try {
            return Ledger::transaction(function () use ($warehouse, $branch, $place, $lines, $note, $uuid) {
                $this->known($branch, $lines);
                $stock = Ledger::lock($warehouse->id, array_map(fn ($l) => $l['product']->id, $lines));
                $said = $this->held($stock, $lines);
                $stored = $this->lines->write($warehouse, $branch, true, $said);
                foreach ($stored as $i => $l) {
                    $stored[$i] = $l + (isset($l['open']) ? ['as_new' => true] : []);
                }

                $at = self::stamp();
                $by = $this->by();
                $move = new BranchMove([
                    'uuid' => $uuid, 'body_id' => $this->owner->root->id, 'kind' => Move::SEND, 'state' => Move::SENT,
                    'from_institution_id' => $warehouse->id, 'to_institution_id' => $branch->id, 'started_by_institution_id' => $warehouse->id,
                    'to_place' => $place, 'lines' => $stored, 'note' => $note, 'by' => $by, 'at' => $at, 'sent_at' => now(),
                    'history' => [$this->step(Move::SENT, $warehouse, $by, $note, $at, $place)],
                ]);
                $move->save();
                $this->leave($move, $stock, $lines);
                $this->log('warehouse.sent', $move, $warehouse);

                return $move;
            });
        } catch (UniqueConstraintViolationException $e) {
            return $there() ?? throw $e;
        }
    }

    /**
     * What a branch asked for, or the owner ordered, is sent: all of it, or
     * what there is.
     *
     * A line is about a product of the warehouse, or, where the branch asked
     * for something nobody has matched, about one of the branch's. The first
     * is made known to the branch as in send(), the second to the warehouse.
     *
     * @param  array<int, array{qty: ?BigDecimal, product?: ?WarehouseProduct, sku?: ?string, as_new?: bool}>  $answers  by the position of the asked line; no quantity: left out
     *                                                                                                             product: which of the list it is, when nobody had said
     * @param  array{id: string, name: string}|null  $place  kept as the branch asked when it named one
     */
    public function answer(BranchMove $move, array $answers, ?array $place, ?string $note): BranchMove
    {
        $products = $this->productsOf($move, $answers);
        Ledger::prepare($move->from_institution_id, array_map(fn (WarehouseProduct $p) => $p->id, $products));

        return Ledger::transaction(function () use ($move, $answers, $products, $place, $note) {
            $move = $this->locked($move, Move::ASKED);
            $asked = array_values((array) $move->lines);
            $lines = [];
            foreach ($asked as $i => $l) {
                $qty = $answers[$i]['qty'] ?? null;
                if ($qty === null || ! $qty->isGreaterThan(0)) {
                    continue;
                }
                if ($qty->isGreaterThan((string) $l['qty'])) {
                    throw Refused::because('lines', __(':name: :asked asked for, so at most that many can be sent with this answer.', ['name' => $l['name'], 'asked' => Num::q($l['qty'])]));
                }
                $product = $products[$i] ?? throw Refused::because('lines', __(':name: say which product of the warehouse this is, or leave it out.', ['name' => $l['name']]));
                $lines[$i] = ['product' => $product, 'qty' => $qty];
            }
            if ($lines === []) {
                throw Refused::because('lines', __('Nothing would be sent. Refuse it instead, and say why.'));
            }

            $code = [];
            foreach ($lines as $i => $l) {
                if (! $l['product']->is_active) {
                    throw Refused::because('lines', __(':name is not used any more. Make it active again in the product list first.', ['name' => $l['product']->name]));
                }
                $code[$i] = $this->codeAsked($move, $asked[$i], $l['product'], $answers[$i]);
            }

            $stock = Ledger::lock($move->from_institution_id, array_map(fn ($l) => $l['product']->id, $lines));
            $said = $this->held($stock, $lines);
            $stored = [];
            foreach (array_keys($lines) as $n => $i) {
                $stored[] = $said[$n] + ['product_id' => $lines[$i]['product']->id, 'from_sku' => $said[$n]['sku'], 'from_name' => $said[$n]['name']] + $code[$i];
            }

            $at = self::stamp();
            $by = $this->by();
            $move->fill([
                'state' => Move::SENT, 'lines' => $stored, 'note' => $note ?? $move->note, 'by' => $by, 'at' => $at, 'sent_at' => now(), 'closed_at' => null,
                'to_place' => $move->to_place ?: $place,
                'history' => [...(array) $move->history, $this->step(Move::SENT, $move->from, $by, $note, $at, $move->to_place ? null : $place)],
            ])->save();
            $this->leave($move, $stock, array_values($lines));
            $this->log('warehouse.sent', $move, $move->from);

            return $move;
        });
    }

    /**
     * What the branch reads as the code of a line it asked for, or that the
     * owner ordered for it.
     *
     * @param  array<string, mixed>  $asked  the line
     * @param  array<string, mixed>  $answer
     * @return array<string, mixed> to_sku, to_name, and open and as_new for one that is new there
     */
    private function codeAsked(BranchMove $move, array $asked, WarehouseProduct $product, array $answer): array
    {
        $branch = $move->to;
        $sku = (string) ($asked['to_sku'] ?? $asked['sku']);
        $its = ['to_sku' => $sku, 'to_name' => $asked['to_name'] ?? $asked['name']];

        // Ordered here for a branch that does not know it: as when it is sent without an order.
        if (($asked['open'] ?? null) === 'to' && ! $this->codes->codeAt($branch, $product->id)) {
            $this->known($branch, [['product' => $product, 'sku' => $answer['sku'] ?? null, 'as_new' => $answer['as_new'] ?? false]]);
            if (empty($answer['sku'])) {
                return $its + ['open' => 'to', 'as_new' => true];
            }
        }
        if ($there = $this->codes->codeAt($branch, $product->id)) {
            // The code it asked with, unless it has given the product another one since.
            return strtolower($there['sku']) === strtolower($sku) ? $its : ['to_sku' => $there['sku'], 'to_name' => $there['name']];
        }

        // Said now which product it is: remembered, so that it is not asked again. One that is in no list
        // of the branch (made since, or hidden) is sent all the same, and asked about the next time.
        $this->mayMatch();
        if ($this->owner->items($branch)->where('sku_key', strtolower($sku))->exists()) {
            $this->catalogue->confirm($branch, $product, $sku);
        }

        return $its;
    }

    /** What was asked for is not sent, with a word why. */
    public function refuse(BranchMove $move, string $why): BranchMove
    {
        $why = trim($why);
        if ($why === '') {
            throw Refused::because('why', __('Say why, for the branch to read.'));
        }

        return Ledger::transaction(function () use ($move, $why) {
            $move = $this->locked($move, Move::ASKED);
            $this->close($move, Move::REFUSED, $move->from, $why);
            $this->log('warehouse.refused', $move, $move->from);

            return $move;
        });
    }

    /**
     * The goods are in the warehouse: they never left, or they came back whole.
     * They are in the stock again, at what they were worth when they left. With
     * $lost, for a branch that can no longer say what it received: they are
     * nowhere, and are written off.
     */
    public function takeBack(BranchMove $move, ?string $why, bool $lost = false): BranchMove
    {
        return Ledger::transaction(function () use ($move, $why, $lost) {
            $move = $this->locked($move, Move::SENT);
            if ($lost && $this->mayStillReceive($move)) {
                throw Refused::because('why', __(':branch can still say what it received. When nothing arrived there, it receives 0.', ['branch' => $this->owner->shortName($move->to)]));
            }
            $sent = $this->entriesOf($move, WarehouseEntry::SENT);
            $stock = Ledger::lock($move->from_institution_id, array_map(fn (WarehouseEntry $e) => $e->warehouse_product_id, $sent));
            foreach ($sent as $line => $e) {
                $row = $stock[$e->warehouse_product_id];
                $qty = Num::of($e->qty)->negated();
                $value = Num::of($e->value)->negated();
                $about = ['branch_move_id' => $move->id, 'move_line' => $line, 'note' => $why];
                Ledger::write($row, WarehouseEntry::SENT_CANCELLED, $qty, $value, 'move:'.$move->id.':back:'.$line, $about);
                if ($lost) {
                    Ledger::write($row, WarehouseEntry::LOSS, $qty->negated(), $value->negated(), 'move:'.$move->id.':lost:'.$line, ['reason' => 'lost_on_road'] + $about);
                }
            }
            $this->close($move, Move::CANCELLED, $move->from, $why);
            $this->log($lost ? 'warehouse.lost_on_road' : 'warehouse.taken_back', $move, $move->from);

            return $move;
        });
    }

    /** Can its receiver still answer? Not when it was switched off, or is another owner's now. */
    public function mayStillReceive(BranchMove $move): bool
    {
        return $this->owner->places()->contains('id', $move->to_institution_id);
    }

    /**
     * Goods that did not arrive came back with the van.
     *
     * @param  array<int, BigDecimal>  $quantities  by the position of the line
     */
    public function cameBack(BranchMove $move, array $quantities, string $uuid): BranchMove
    {
        $uuid = strtolower($uuid);

        return Ledger::transaction(function () use ($move, $quantities, $uuid) {
            $move = $this->locked($move, Move::RECEIVED);
            if (WarehouseEntry::query()->where('branch_move_id', $move->id)->where('once', 'like', 'form:'.$uuid.':%')->exists()) {
                return $move;
            }
            $sent = $this->entriesOf($move, WarehouseEntry::SENT);
            $lines = array_values((array) $move->lines);
            $back = [];
            foreach ($quantities as $i => $qty) {
                if (! $qty->isGreaterThan(0) || ! isset($lines[$i], $sent[$i])) {
                    continue;
                }
                if ($qty->isGreaterThan(Num::of(Lines::missing($lines[$i])))) {
                    throw Refused::because('lines', __(':name: only :missing are missing of this delivery.', ['name' => $lines[$i]['name'], 'missing' => Num::q(Lines::missing($lines[$i]))]));
                }
                $back[$i] = $qty;
            }
            if ($back === []) {
                throw Refused::because('lines', __('Write how many came back.'));
            }
            $stock = Ledger::lock($move->from_institution_id, array_map(fn (int $i) => $sent[$i]->warehouse_product_id, array_keys($back)));
            foreach ($back as $i => $qty) {
                $value = self::part(Num::of($sent[$i]->value)->negated(), $qty, Num::of($sent[$i]->qty)->negated());
                Ledger::write($stock[$sent[$i]->warehouse_product_id], WarehouseEntry::CAME_BACK, $qty, $value, 'form:'.$uuid.':'.$i, ['branch_move_id' => $move->id, 'move_line' => $i]);
                $lines[$i]['came_back'] = Num::q(Num::of($lines[$i]['came_back'] ?? '0')->plus($qty));
            }
            $move->lines = $lines;
            $move->save();
            $this->log('warehouse.came_back', $move, $move->from);

            return $move;
        });
    }

    /**
     * A branch sent goods back: what of them is here, and what of that is
     * broken. The broken ones come in and go out again as a loss.
     *
     * @param  array<int, array{arrived: BigDecimal, broken?: ?BigDecimal, cost?: ?BigDecimal, product?: ?WarehouseProduct}>  $counted  by the position of the line
     */
    public function receive(BranchMove $move, array $counted, ?string $note): BranchMove
    {
        $products = $this->productsOf($move, $counted);
        Ledger::prepare($move->to_institution_id, array_map(fn (WarehouseProduct $p) => $p->id, $products));

        return Ledger::transaction(function () use ($move, $counted, $products, $note) {
            $move = $this->locked($move, Move::SENT);
            $lines = array_values((array) $move->lines);
            foreach ($lines as $i => $l) {
                $arrived = $counted[$i]['arrived'] ?? null;
                if ($arrived === null) {
                    throw Refused::because('lines', __(':name: count it, or write 0 when none arrived.', ['name' => $l['name']]));
                }
                $broken = $counted[$i]['broken'] ?? BigDecimal::zero();
                if ($arrived->isGreaterThan((string) $l['qty'])) {
                    throw Refused::because('lines', __(':name: :sent were sent, so no more than that can have arrived. Set the others aside and ask the branch.', ['name' => $l['name'], 'sent' => Num::q($l['qty'])]));
                }
                if ($broken->isGreaterThan($arrived)) {
                    throw Refused::because('lines', __(':name: more are broken than arrived.', ['name' => $l['name']]));
                }
                if (! $arrived->isGreaterThan(0)) {
                    continue;
                }
                $product = $products[$i] ?? throw Refused::because('lines', __(':name: say which product of the warehouse this is.', ['name' => $l['name']]));
                $sku = (string) ($l['from_sku'] ?? $l['sku']);
                if ($this->codes->productOf($move->from, $sku) !== $product->id && ($l['product_id'] ?? null) !== $product->id) {
                    $this->mayMatch();
                    // A shop's hidden product is in no list: the goods are received all the same, and asked about the next time.
                    if ($this->owner->items($move->from)->where('sku_key', strtolower($sku))->exists()) {
                        $this->catalogue->confirm($move->from, $product, $sku);
                    }
                }
                $lines[$i]['product_id'] = $product->id;
            }

            $stock = Ledger::lock($move->to_institution_id, array_filter(array_column($lines, 'product_id')));
            foreach ($lines as $i => $l) {
                $arrived = $counted[$i]['arrived'];
                $lines[$i]['received_qty'] = Num::q($arrived);
                if (! $arrived->isGreaterThan(0)) {
                    continue;
                }
                $row = $stock[$l['product_id']];
                $cost = Num::cost($l['cost'] ?? null) ?? Ledger::unitCost($row) ?? $counted[$i]['cost'] ?? null;
                if (! $cost || ! $cost->isGreaterThan(0)) {
                    throw Refused::because('lines', __(':name: nobody has said what one cost. Write it beside the line.', ['name' => $l['name']]));
                }
                $about = ['branch_move_id' => $move->id, 'move_line' => $i, 'note' => $note];
                Ledger::write($row, WarehouseEntry::RETURNED, $arrived, Num::cents($cost->multipliedBy($arrived)), 'move:'.$move->id.':returned:'.$i, $about);
                $broken = $counted[$i]['broken'] ?? BigDecimal::zero();
                if ($broken->isGreaterThan(0)) {
                    Ledger::write($row, WarehouseEntry::LOSS, $broken->negated(), Num::cents($cost->multipliedBy($broken))->negated(), 'move:'.$move->id.':broken:'.$i, ['reason' => 'broken'] + $about);
                    $lines[$i]['broken'] = Num::q($broken);
                }
            }
            $move->lines = $lines;
            $this->close($move, Move::RECEIVED, $move->to, $note);
            $this->log('warehouse.received', $move, $move->to);

            return $move;
        });
    }

    /**
     * A branch received goods the warehouse had taken back: they leave the
     * stock again, at what they were worth the first time. What a count or a
     * loss has written off since is not taken twice. Runs inside the
     * transaction of the one who brings the word, with the move locked.
     */
    public function late(BranchMove $move, ?string $by): void
    {
        $sent = $this->entriesOf($move, WarehouseEntry::SENT);
        $back = $this->entriesOf($move, WarehouseEntry::SENT_CANCELLED);
        $stock = Ledger::lock($move->from_institution_id, array_map(fn (WarehouseEntry $e) => $e->warehouse_product_id, $sent));
        $off = [];
        foreach ($sent as $line => $e) {
            $id = $e->warehouse_product_id;
            if (! isset($back[$line])) {
                continue;
            }
            $off[$id] ??= Num::min(BigDecimal::zero(), WarehouseEntry::query()->where('institution_id', $move->from_institution_id)->where('warehouse_product_id', $id)
                ->where('id', '>', $back[$line]->id)->whereIn('kind', [WarehouseEntry::COUNT, WarehouseEntry::LOSS])->get(['id', 'qty'])
                ->reduce(fn (BigDecimal $sum, WarehouseEntry $x) => $sum->plus($x->qty), BigDecimal::zero()))->negated();
            $went = Num::of($e->qty)->negated();
            $already = Num::min($off[$id], $went);
            $off[$id] = $off[$id]->minus($already);
            $row = $stock[$id];
            $take = Num::min($went->minus($already), Num::of($row->qty));
            if ($take->isLessThan($went)) {
                $move->look_into = BranchMove::LATE_SHORT;
            }
            if ($take->isGreaterThan(0)) {
                $value = $take->isEqualTo($row->qty) ? Num::of($row->value) : Num::min(self::part(Num::of($e->value)->negated(), $take, $went), Num::of($row->value));
                Ledger::write($row, WarehouseEntry::LATE_RECEIPT, $take->negated(), $value->negated(), 'move:'.$move->id.':late:'.$line, ['branch_move_id' => $move->id, 'move_line' => $line, 'user_name' => $by]);
            }
        }
    }

    // -----------------------------------------------------------------------

    /** Part of a value, by the pieces: the whole of it for all of them. */
    private static function part(BigDecimal $value, BigDecimal $pieces, BigDecimal $of): BigDecimal
    {
        return $pieces->isGreaterThanOrEqualTo($of) ? Num::cents($value) : $value->multipliedBy($pieces)->dividedBy($of, 2, RoundingMode::HALF_UP);
    }

    /** @return array<int, WarehouseEntry> the entries of one kind of a move, by the position of the line */
    private function entriesOf(BranchMove $move, string $kind): array
    {
        return WarehouseEntry::query()->where('branch_move_id', $move->id)->where('kind', $kind)->orderBy('id')->get()->keyBy('move_line')->all();
    }

    /** Goods the warehouse holds leave it, each line at the average of the day. */
    private function leave(BranchMove $move, array $stock, array $lines): void
    {
        foreach ($lines as $i => $l) {
            $row = $stock[$l['product']->id];
            Ledger::write($row, WarehouseEntry::SENT, $l['qty']->negated(), Ledger::valueOut($row, $l['qty'])->negated(), 'move:'.$move->id.':sent:'.$i, ['branch_move_id' => $move->id, 'move_line' => $i]);
        }
    }

    /**
     * The lines as the warehouse says them, each checked against what is held
     * at this moment and with what it costs.
     *
     * @param  array<int, WarehouseStock>  $stock  locked
     * @param  array<int, array{product: WarehouseProduct, qty: BigDecimal}>  $lines
     * @return list<array<string, string>>
     */
    private function held(array $stock, array $lines): array
    {
        $want = [];
        $wrong = [];
        $out = [];
        foreach ($lines as $l) {
            $p = $l['product'];
            $row = $stock[$p->id] ?? null;
            $held = Num::of($row?->qty);
            $want[$p->id] = ($want[$p->id] ?? BigDecimal::zero())->plus($l['qty']);
            if ($want[$p->id]->isGreaterThan($held)) {
                $wrong[$p->id] = $held->isGreaterThan(0)
                    ? __(':name: the warehouse holds :held, so :qty cannot be sent.', ['name' => $p->name, 'held' => Num::q($held), 'qty' => Num::q($want[$p->id])])
                    : __(':name: the warehouse holds none.', ['name' => $p->name]);

                continue;
            }
            $cost = Ledger::unitCost($row);
            $out[] = array_filter([
                'sku' => $p->sku, 'name' => $p->name, 'qty' => Num::q($l['qty']),
                'cost' => $cost ? Num::m($cost) : null, 'price' => Num::cost($p->price) ? Num::m($p->price) : null,
                'category' => $p->category, 'unit' => $p->unit,
            ], fn ($v) => $v !== null);
        }
        if ($wrong) {
            throw Refused::because('lines', array_values($wrong));
        }

        return $out;
    }

    /** Every line is known at the branch: matched before, matched here, or new there and with a price to sell it at. */
    private function known(Institution $branch, array $lines): void
    {
        foreach ($lines as $l) {
            $p = $l['product'];
            if (! $p->is_active) {
                throw Refused::because('lines', __(':name is not used any more. Make it active again in the product list first.', ['name' => $p->name]));
            }
            if ($this->codes->codeAt($branch, $p->id)) {
                continue;
            }
            if (! empty($l['sku'])) {
                $this->mayMatch();
                $this->catalogue->confirm($branch, $p, (string) $l['sku']);
            } elseif (empty($l['as_new'])) {
                throw Refused::because('lines', __(':name: say which product of :branch this is, or that it is new there.', ['name' => $p->name, 'branch' => $this->owner->shortName($branch)]));
            } elseif (! Num::cost($p->price)) {
                throw Refused::because('lines', __(':name is new for :branch, which needs a selling price to receive it. Write one in the product list first.', ['name' => $p->name, 'branch' => $this->owner->shortName($branch)]));
            } elseif ($m = $this->owner->matches($branch)->where('warehouse_product_id', $p->id)->first()) {
                throw Refused::because('lines', __(':name was matched to :code at :branch, and that is in doubt. Look at it on the matching page first.', ['name' => $p->name, 'code' => $m->sku, 'branch' => $this->owner->shortName($branch)]));
            }
        }
    }

    private function countable(array $lines, bool $quantities = true): void
    {
        if ($lines === [] && $quantities) {
            throw Refused::because('lines', __('Add at least one product.'));
        }
        if (count($lines) > Move::MAX_LINES) {
            throw Refused::because('lines', __('At most :max products in one delivery. Send the others in a second one.', ['max' => Move::MAX_LINES]));
        }
    }

    /** To say which product of a branch is which is a right of its own. */
    private function mayMatch(): void
    {
        if (! auth()->user()?->can('warehouse.products')) {
            throw Refused::because('lines', __('You may not say which product of a branch is which. Ask somebody who keeps the product list.'));
        }
    }

    /**
     * The product of the list that each line is: known already, or said now.
     *
     * @param  array<int, array{product?: ?WarehouseProduct}>  $said
     * @return array<int, WarehouseProduct>
     */
    public function productsOf(BranchMove $move, array $said = []): array
    {
        $out = [];
        $toWarehouse = $move->to->isWarehouse();
        $ids = [];
        foreach (array_values((array) $move->lines) as $i => $l) {
            if ($p = $said[$i]['product'] ?? null) {
                $out[$i] = $p;

                continue;
            }
            if ($toWarehouse || $move->isOwnersOrder() || (isset($l['product_id']) && $move->wasSentBefore())) {
                // Sent back, sent, or ordered from the warehouse's own list: what it was then; or matched since.
                $ids[$i] = $l['product_id'] ?? ($toWarehouse ? $this->codes->productOf($move->from, (string) ($l['from_sku'] ?? $l['sku'])) : null);
            } else {
                // Asked for: what its code means there today, or the product it was, under another code by now.
                $was = $l['product_id'] ?? null;
                $ids[$i] = $this->codes->productOf($move->to, (string) ($l['to_sku'] ?? $l['sku'])) ?? ($was && $this->codes->codeAt($move->to, (int) $was) ? $was : null);
            }
        }
        $held = $this->owner->products()->whereIn('id', array_filter($ids))->get()->keyBy('id');
        foreach ($ids as $i => $id) {
            if ($id && isset($held[$id])) {
                $out[$i] = $held[$id];
            }
        }
        ksort($out);

        return $out;
    }

    /** The move under a lock, still in the state the step starts from. */
    private function locked(BranchMove $move, string $state): BranchMove
    {
        $move = BranchMove::withoutGlobalScopes()->with(['from', 'to'])->whereKey($move->id)->lockForUpdate()->firstOrFail();
        if ($move->state !== $state) {
            throw Refused::because('move', match ($move->state) {
                Move::CANCELLED => __('It was cancelled meanwhile. Nothing was changed.'),
                Move::RECEIVED => __('It was received meanwhile. Nothing was changed.'),
                Move::REFUSED => __('It was refused meanwhile. Nothing was changed.'),
                default => __('It was sent meanwhile. Nothing was changed.'),
            });
        }

        return $move;
    }

    private function close(BranchMove $move, string $state, Institution $by, ?string $note): void
    {
        $who = $this->by();
        $at = self::stamp();
        $move->fill([
            'state' => $state, 'by' => $who, 'at' => $at, 'closed_at' => now(), 'note' => $note ?? $move->note,
            'history' => [...(array) $move->history, $this->step($state, $by, $who, $note, $at)],
        ])->save();
    }

    private function step(string $state, Institution $by, array $who, ?string $note, string $at, ?array $place = null): array
    {
        return ['state' => $state, 'by_ref' => $by->uuid, 'by' => $who, 'note' => $note, 'at' => $at] + ($place ? ['to_place' => $place] : []);
    }

    /** @return array{staff_number: null, name: string} */
    private function by(): array
    {
        return ['staff_number' => null, 'name' => mb_substr((string) auth()->user()?->name, 0, Shop::PERSON_MAX)];
    }

    private static function stamp(): string
    {
        return now()->utc()->format('Y-m-d\TH:i:s\Z');
    }

    private function log(string $action, BranchMove $move, Institution $warehouse): void
    {
        AuditLog::log($action, BranchMove::class, $move->id, null, [
            'institution_id' => $warehouse->id, 'from' => $move->from->name, 'to' => $move->to->name, 'products' => count((array) $move->lines),
        ], $move->body_id);
    }
}
