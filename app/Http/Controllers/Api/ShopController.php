<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\VerifyInstitutionSignature;
use App\Models\Body;
use App\Models\BranchMove;
use App\Models\Institution;
use App\Models\ShopPosition;
use App\Models\ShopStock;
use App\Models\SyncEvent;
use App\Models\TradeDay;
use App\Models\WarehouseStock;
use App\Services\Warehouse\Catalogue;
use App\Services\Warehouse\Codes;
use App\Services\Warehouse\Dispatch;
use App\Services\Warehouse\Ledger;
use App\Services\Warehouse\Lines;
use App\Services\Warehouse\Owner;
use App\Support\ShopGroup;
use EdutrustPay\Contract\Canonical;
use EdutrustPay\Contract\ContractVersion;
use EdutrustPay\Contract\Move;
use EdutrustPay\Contract\StockList;
use EdutrustPay\Contract\Trade;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * A business body's shops (contract 1.11): one owner's branches, each its own
 * install. The signature is already checked by VerifyInstitutionSignature.
 *
 *   POST /trade          how the days went (replaces a day when newer)
 *   POST /stock          the whole stock list (replaces the last when newer)
 *   GET  /sister-stock   what the other places of the owner hold (quantities only)
 *   GET  /moves          the moves touching this shop: open, or closed in 30 days
 *   POST /moves          a step of a move, checked against who may say what
 *
 * Each shop reads and writes in its own product codes (1.12): see
 * App\Services\Warehouse\Codes. The owner's warehouse is one of his places here;
 * people run it in the console, and what a shop says of its goods changes its
 * stock in the same transaction.
 *
 * A shop that is not under a business body gets 403 on all of them, which its
 * install reads as "no shops side here".
 */
class ShopController extends Controller
{
    public function trade(Request $request): JsonResponse
    {
        [$shop, $root, $document, $fail] = $this->open($request, 'trade');
        if ($fail) {
            return $fail;
        }

        if ($errors = Trade::errors($document)) {
            return $this->reject($shop, 'trade', 'invalid_trade', $errors);
        }

        $generated = $document['generated_at'];
        $kept = 0;
        $older = 0;

        DB::transaction(function () use ($shop, $document, $generated, &$kept, &$older) {
            $held = TradeDay::withoutGlobalScopes()->where('institution_id', $shop->id)
                ->whereIn('date', array_column($document['days'], 'date'))->pluck('generated_at', 'date')
                ->mapWithKeys(fn ($at, $date) => [substr((string) $date, 0, 10) => $at]);

            foreach ($document['days'] as $day) {
                // An older copy of a day never replaces a newer one.
                if (isset($held[$day['date']]) && strcmp($held[$day['date']], $generated) > 0) {
                    $older++;

                    continue;
                }

                $received = $day['received'];
                $total = array_sum(array_map(fn ($m) => (float) $received[$m], Trade::METHODS));

                TradeDay::withoutGlobalScopes()->updateOrCreate(
                    ['institution_id' => $shop->id, 'date' => $day['date']],
                    [
                        'body_id' => $shop->body_id,
                        'ended' => $day['ended'],
                        'currency' => $document['currency'],
                        'sales_count' => $day['sales']['count'],
                        'sales_amount' => $day['sales']['amount'],
                        'cost' => $day['sales']['cost'],
                        'discounts' => $day['sales']['discounts'],
                        'returns' => $day['sales']['returns'],
                        'profit' => Trade::profit($day['sales']),
                        'units' => $day['sales']['units'],
                        'received_cash' => $received['cash'],
                        'received_mobile_money' => $received['mobile_money'],
                        'received_bank' => $received['bank'],
                        'received_cheque' => $received['cheque'],
                        'received_card' => $received['card'],
                        'received_other' => $received['other'],
                        'received_total' => number_format($total, 2, '.', ''),
                        'debts_collected' => $received['debts_collected'],
                        'deposits_taken' => $received['deposits_taken'],
                        'on_credit' => $day['on_credit'],
                        'expenses' => $day['expenses'],
                        'categories' => array_values($day['categories'] ?? []),
                        'sellers' => array_values($day['sellers'] ?? []),
                        'checks' => $day['checks'],
                        'generated_at' => $generated,
                        'received_at' => now(),
                    ]
                );
                $kept++;
            }

            $position = ShopPosition::withoutGlobalScopes()->firstOrNew(['institution_id' => $shop->id]);
            if (! $position->generated_at || strcmp($position->generated_at, $generated) <= 0) {
                $position->fill([
                    'body_id' => $shop->body_id,
                    'timezone' => $document['timezone'],
                    'currency' => $document['currency'],
                    'generated_at' => $generated,
                    'received_at' => now(),
                ]);
                if (isset($document['now'])) {
                    $position->as_of = \Carbon\Carbon::parse($document['now']['as_of']);
                    $position->figures = $document['now'];
                }
                $position->save();
            }
        });

        $this->touch($shop, $document);

        return response()->json([
            'status' => 'accepted',
            'days' => $kept,
            'older_ignored' => $older,
            'contract_version' => ContractVersion::CURRENT,
        ], 202);
    }

    public function stock(Request $request): JsonResponse
    {
        [$shop, $root, $document, $fail] = $this->open($request, 'stock');
        if ($fail) {
            return $fail;
        }

        if ($errors = StockList::errors($document)) {
            return $this->reject($shop, 'stock', 'invalid_stock', $errors);
        }

        $held = ShopStock::withoutGlobalScopes()->where('institution_id', $shop->id)->first();
        if ($held && strcmp($held->generated_at, $document['generated_at']) > 0) {
            return response()->json(['status' => 'older_ignored', 'message' => 'A newer stock list is already held.'], 200);
        }

        DB::transaction(function () use ($shop, $document, $held) {
            $held?->delete();
            $value = 0.0;
            foreach ($document['items'] as $i) {
                $value += max(0, (float) $i['qty']) * (float) $i['cost'];
            }

            $stock = ShopStock::withoutGlobalScopes()->create([
                'body_id' => $shop->body_id,
                'institution_id' => $shop->id,
                'item_count' => count($document['items']),
                'skipped' => $document['skipped'],
                'places' => isset($document['places']) ? array_map(fn (array $p) => ['id' => $p['id'], 'name' => $p['name'], 'city' => $p['city'] ?? null], array_values($document['places'])) : null,
                // Null: it did not say, so a code that is not in the list may still be one of its own.
                'taken' => isset($document['taken']) ? array_values($document['taken']) : null,
                'value' => number_format($value, 2, '.', ''),
                'generated_at' => $document['generated_at'],
                'received_at' => now(),
            ]);

            foreach (array_chunk($document['items'], 500) as $chunk) {
                DB::table('shop_stock_items')->insert(array_map(fn (array $i) => [
                    'shop_stock_id' => $stock->id,
                    'body_id' => $shop->body_id,
                    'institution_id' => $shop->id,
                    'sku' => $i['sku'],
                    'sku_key' => strtolower($i['sku']),
                    'item_id' => $i['id'] ?? null,
                    'name' => $i['name'],
                    'category' => $i['category'] ?? null,
                    'unit' => $i['unit'] ?? null,
                    'qty' => $i['qty'],
                    'at' => isset($i['at']) ? json_encode(array_map(fn (array $a) => ['place' => $a['place'], 'qty' => $a['qty']], array_values($i['at']))) : null,
                    'cost' => $i['cost'],
                    'price' => $i['price'],
                    'alert' => $i['alert'] ?? null,
                    'sold_30' => $i['sold_30'],
                    'sold_90' => $i['sold_90'],
                    'last_sold' => $i['last_sold'] ?? null,
                    'in_stock_since' => $i['in_stock_since'] ?? null,
                    'on_order' => $i['on_order'] ?? '0',
                ], $chunk));
            }
        });

        // Which of the warehouse's products each of them is may have moved with a code or a name.
        if ($owner = Owner::of($shop)) {
            try {
                (new Catalogue($owner, new Codes($owner)))->follow($shop);
            } catch (\Throwable $e) {
                report($e); // The list itself is kept: the next one is followed again.
            }
        }
        $this->touch($shop, $document);

        return response()->json(['status' => 'accepted', 'items' => count($document['items']), 'contract_version' => ContractVersion::CURRENT], 202);
    }

    public function sisterStock(Request $request): JsonResponse
    {
        [$shop, $root, , $fail] = $this->open($request, null);
        if ($fail) {
            return $fail;
        }

        $owner = Owner::of($shop);
        $codes = new Codes($owner);
        // Goods can always go back to the warehouse: it is named even when the shops do not see each other's stock.
        if (! $root->share_stock && $owner->warehouses()->isEmpty()) {
            return response()->json(['error' => 'stock_not_shared', 'message' => 'The owner does not share stock between the shops.'], 403);
        }

        $branches = [];
        foreach ($root->share_stock ? $owner->places() : $owner->warehouses() as $sister) {
            if ($sister->id === $shop->id) {
                continue;
            }
            $stock = $sister->isWarehouse() ? null : $owner->list($sister);
            $items = [];
            $unmatched = 0;
            foreach ($root->share_stock ? $this->holds($owner, $sister) : [] as $i) {
                if ($mine = $codes->translate($sister, $i->sku, $i->name, $shop)) {
                    // Two of its products can be one here only by mistake: added, for a code comes once.
                    $key = strtolower($mine['sku']);
                    $items[$key] = ['sku' => $mine['sku'], 'name' => $mine['name'], 'qty' => self::qty((float) $i->qty + (float) ($items[$key]['qty'] ?? 0))];
                } else {
                    $unmatched++;
                }
            }

            $branches[] = [
                'ref' => $sister->uuid,
                'name' => ShopGroup::shortName($sister, $root),
                'role' => $sister->shopRole(),
                'as_of' => $sister->isWarehouse() ? self::stamp() : $stock?->generated_at,
                'unmatched' => $unmatched,
                'items' => array_values($items),
            ];
        }

        return response()->json(['as_of' => self::stamp(), 'branches' => $branches]);
    }

    /** What a place holds, by its own codes: a branch by its last list, the warehouse by its books. */
    private function holds(Owner $owner, Institution $place): iterable
    {
        return $place->isWarehouse()
            ? WarehouseStock::query()->join('warehouse_products as p', 'p.id', '=', 'warehouse_stock.warehouse_product_id')
                ->where('warehouse_stock.institution_id', $place->id)->where('p.is_active', true)->orderBy('p.sku')->toBase()->get(['p.sku', 'p.name', 'warehouse_stock.qty'])
            : $owner->items($place)->orderBy('sku')->toBase()->get(['sku', 'name', 'qty']);
    }

    public function moves(Request $request): JsonResponse
    {
        [$shop, $root, , $fail] = $this->open($request, null);
        if ($fail) {
            return $fail;
        }

        $moves = BranchMove::withoutGlobalScopes()->with(['from', 'to'])
            ->where(fn ($q) => $q->where('from_institution_id', $shop->id)->orWhere('to_institution_id', $shop->id))
            ->where(fn ($q) => $q->whereIn('state', Move::OPEN)->orWhere('updated_at', '>=', now()->subDays(30)))
            ->orderBy('id')->get();

        return response()->json(['as_of' => self::stamp(), 'moves' => $moves->map(fn (BranchMove $m) => $m->toDocument($shop))->values()]);
    }

    public function moveStore(Request $request): JsonResponse
    {
        [$shop, $root, $document, $fail] = $this->open($request, 'move');
        if ($fail) {
            return $fail;
        }

        // However it writes its letters, a place has one number.
        foreach (['from_ref', 'to_ref'] as $end) {
            $document[$end] = is_string($document[$end] ?? null) ? strtolower($document[$end]) : null;
        }
        if ($errors = Move::errors($document)) {
            return $this->reject($shop, 'move', 'invalid_move', $errors);
        }

        $caller = $shop->uuid;
        if (! in_array($caller, [$document['from_ref'], $document['to_ref']], true)) {
            return $this->reject($shop, 'move', 'not_a_party', ['A shop may only post moves it sends or receives.']);
        }

        $uuid = strtolower($document['id']);
        $owner = Owner::of($shop);

        $step = fn () => Ledger::transaction(function () use ($document, $uuid, $shop, $root, $owner) {
            $move = BranchMove::withoutGlobalScopes()->with(['from', 'to'])->where('uuid', $uuid)->lockForUpdate()->first();

            if ($move) {
                // One it is part of is judged by its own two ends, also when the other was switched off since: its goods are somewhere.
                if ($move->from->uuid !== strtolower($document['from_ref']) || $move->to->uuid !== strtolower($document['to_ref'])) {
                    return response()->json(['error' => 'move_conflict', 'message' => 'This move is between other shops.'], 409);
                }
                [$from, $to] = [$move->from, $move->to];
            } else {
                $from = $owner->places()->firstWhere('uuid', strtolower($document['from_ref']));
                $to = $owner->places()->firstWhere('uuid', strtolower($document['to_ref']));
                if (! $from || ! $to || $from->is($to)) {
                    return $this->reject($shop, 'move', 'not_a_sister', ['Both shops must belong to the same owner, and be active.']);
                }
            }

            $decision = Move::decide($move ? ['kind' => $move->kind, 'state' => $move->state, 'origin' => $move->origin, 'late_ok' => $this->lateOk($move)] : null, $document, $shop->uuid);

            if ($decision === Move::INVALID) {
                return $this->reject($shop, 'move', 'invalid_first_step', [
                    'A new ask starts as asked, by the shop that wants the goods; a new send starts as sent, by the shop they leave.',
                ]);
            }
            if ($decision === Move::CONFLICT) {
                return response()->json(['error' => 'move_conflict', 'message' => $document['state'] === Move::CANCELLED && $move->ownerMayWithdraw()
                    ? 'The owner gave this order: only the owner can withdraw it.'
                    : sprintf('This move is %s; that step is not allowed now.', $move->state), 'move' => $move->toDocument($shop)], 409);
            }
            if ($decision === Move::REPEAT) {
                return response()->json(['status' => 'repeat', 'move' => $move->toDocument($shop)], 200);
            }

            $places = array_filter(['from_place' => self::place($document['from_place'] ?? null), 'to_place' => self::place($document['to_place'] ?? null)]);
            $step = ['state' => $document['state'], 'by_ref' => $shop->uuid, 'by' => $document['by'], 'note' => $document['note'] ?? null, 'at' => $document['at']] + $places;
            $state = $document['state'];
            $was = $move?->state;
            $now = now();

            if ($decision === Move::NEW) {
                $move = new BranchMove([
                    'uuid' => $uuid,
                    'body_id' => $root->id,
                    'kind' => $document['kind'],
                    'from_institution_id' => $from->id,
                    'to_institution_id' => $to->id,
                    'started_by_institution_id' => $shop->id,
                    'history' => [],
                ]);
            }

            // A move is written in the list of the owner it began under, also when one end is somebody else's by now.
            $books = $decision === Move::NEW || $move->body_id === $owner->root->id ? $owner : (Owner::ofBody(Body::query()->find($move->body_id)) ?? $owner);
            $lines = new Lines($books, new Codes($books));
            $byFrom = $shop->id === $from->id;
            if ($decision === Move::NEW) {
                $move->lines = $lines->write($from, $to, $byFrom, $document['lines']);
            } elseif ($state === Move::SENT) {
                // What is sent replaces what was asked: only what really leaves is sent.
                $move->lines = $lines->write($from, $to, $byFrom, $document['lines'], (array) $move->lines);
            } elseif ($state === Move::RECEIVED) {
                // How many left and what they cost stays the sender's word.
                $move->lines = Lines::received((array) $move->lines, $document['lines']);
            }

            $move->fill($places + [
                'state' => $state,
                'at' => $document['at'],
                'by' => $document['by'],
                'note' => $document['note'] ?? $move->note,
                'history' => array_merge((array) $move->history, [$step]),
            ]);
            if ($state === Move::ASKED) {
                $move->asked_at = $now;
            }
            if ($state === Move::SENT) {
                $move->sent_at = $now;
                $move->closed_at = null; // Withdrawn while it was already on the road: it is open again.
            }
            if (! in_array($state, Move::OPEN, true)) {
                $move->closed_at = $now;
            }
            $move->setRelation('from', $from)->setRelation('to', $to);

            if ($state === Move::RECEIVED) {
                if ($was === Move::CANCELLED && $from->isWarehouse()) {
                    (new Dispatch($books, new Codes($books)))->late($move, $document['by']['name'] ?? $document['by']['staff_number'] ?? null);
                }
                (new Catalogue($books, new Codes($books)))->heard($move);
            }
            $move->save();
            $this->said($shop, $document);

            SyncEvent::record($shop->id, SyncEvent::RECEIVED, null, __('Goods between shops: :state (:n lines).', ['state' => $state, 'n' => count($move->lines)]));

            return response()->json(['status' => 'accepted', 'move' => $move->toDocument($shop)], $decision === Move::NEW ? 202 : 200);
        });

        try {
            return $step();
        } catch (UniqueConstraintViolationException) {
            // The same first word came twice at once: the other one is written by now, and this one is a repeat of it.
            return $step();
        }
    }

    /**
     * Goods taken back that arrive all the same: can their sender take them off
     * its stock again? The warehouse can, for its stock is kept here; a shop
     * from 1.12 on, for what it had started itself. Never a shop of before: it
     * would show goods that stand in another one.
     */
    private function lateOk(BranchMove $move): bool
    {
        if ($move->from->isWarehouse()) {
            return $move->wasSentBefore();
        }

        return $move->kind === Move::SEND && version_compare($move->from->shop_contract_version ?? '0', ContractVersion::WAREHOUSE_FROM, '>=');
    }

    /** @return array{id: string, name: string}|null */
    private static function place(?array $place): ?array
    {
        return $place ? ['id' => (string) $place['id'], 'name' => (string) $place['name']] : null;
    }

    /**
     * The calling shop, its owner's body, and the document (for a POST).
     *
     * @return array{0: Institution, 1: ?Body, 2: ?array, 3: ?JsonResponse}
     */
    private function open(Request $request, ?string $what): array
    {
        /** @var Institution $shop */
        $shop = $request->attributes->get(VerifyInstitutionSignature::INSTITUTION);
        $root = ShopGroup::root($shop);

        if (! $root) {
            return [$shop, null, null, response()->json([
                'error' => 'not_a_business',
                'message' => 'This shop is not under a business body, so there is no shops side here.',
                'contract_version' => ContractVersion::CURRENT,
            ], 403)];
        }

        if ($what === null) {
            return [$shop, $root, null, null];
        }

        try {
            $document = Canonical::decode($request->getContent());
        } catch (\Throwable $e) {
            return [$shop, $root, null, $this->reject($shop, $what, 'malformed_json', [$e->getMessage()])];
        }

        if (strtolower((string) ($document['institution_ref'] ?? '')) !== strtolower($shop->uuid)) {
            return [$shop, $root, null, $this->reject($shop, $what, 'institution_mismatch', [
                'The document\'s institution_ref does not match the credential it was signed with.',
            ])];
        }

        return [$shop, $root, $document, null];
    }

    private function touch(Institution $shop, array $document): void
    {
        // It has just been heard from. A shop sends its days and not a monthly
        // report, so without this "last in touch" waited for the next check-in.
        Institution::withoutGlobalScopes()->whereKey($shop->id)->update(['last_heartbeat_at' => now()]);

        $this->said($shop, $document);

        $version = $document['contract_version'] ?? null;
        if (is_string($version) && $version !== $shop->contract_version && ContractVersion::supports($version)) {
            Institution::withoutGlobalScopes()->whereKey($shop->id)->update(['contract_version' => $version]);
        }
    }

    /** Which contract its shop documents speak. Its monthly report may still be written by an older one. */
    private function said(Institution $shop, array $document): void
    {
        $version = $document['contract_version'] ?? null;
        if (is_string($version) && $version !== $shop->shop_contract_version && ContractVersion::supports($version)) {
            Institution::withoutGlobalScopes()->whereKey($shop->id)->update(['shop_contract_version' => $version]);
        }
    }

    /**
     * @param  array<int, string>  $errors
     */
    private function reject(Institution $shop, string $what, string $code, array $errors): JsonResponse
    {
        SyncEvent::record($shop->id, SyncEvent::REJECTED, null, __('A shop :what document was refused (:code).', ['what' => $what, 'code' => $code]), ['code' => $code, 'errors' => array_slice($errors, 0, 50)]);

        return response()->json(['error' => $code, 'errors' => array_slice($errors, 0, 50), 'contract_version' => ContractVersion::CURRENT], 422);
    }

    private static function stamp(): string
    {
        return now()->utc()->format('Y-m-d\TH:i:s\Z');
    }

    /** A stored quantity as the contract writes it: "4", "2.5". */
    public static function qty($v): string
    {
        $s = rtrim(rtrim(number_format((float) $v, 3, '.', ''), '0'), '.');

        return $s === '' || $s === '-0' ? '0' : $s;
    }
}
