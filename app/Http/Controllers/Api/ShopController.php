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
use App\Support\ShopGroup;
use EdutrustPay\Contract\Canonical;
use EdutrustPay\Contract\ContractVersion;
use EdutrustPay\Contract\Move;
use EdutrustPay\Contract\Shop;
use EdutrustPay\Contract\StockList;
use EdutrustPay\Contract\Trade;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * A business body's shops (contract 1.11): one owner's branches, each its own
 * install. The signature is already checked by VerifyInstitutionSignature.
 *
 *   POST /trade          how the days went (replaces a day when newer)
 *   POST /stock          the whole stock list (replaces the last when newer)
 *   GET  /sister-stock   what the other places of the owner hold (quantities only);
 *                        a warehouse also reads what each of them sells (1.12)
 *   GET  /moves          the moves touching this shop: open, or closed in 30 days
 *   POST /moves          a step of a move, checked against who may say what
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
                    'name' => $i['name'],
                    'category' => $i['category'] ?? null,
                    'unit' => $i['unit'] ?? null,
                    'qty' => $i['qty'],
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

        $this->touch($shop, $document);

        return response()->json(['status' => 'accepted', 'items' => count($document['items']), 'contract_version' => ContractVersion::CURRENT], 202);
    }

    public function sisterStock(Request $request): JsonResponse
    {
        [$shop, $root, , $fail] = $this->open($request, null);
        if ($fail) {
            return $fail;
        }

        if (! $root->share_stock) {
            return response()->json(['error' => 'stock_not_shared', 'message' => 'The owner does not share stock between the shops.'], 403);
        }

        $branches = [];
        // A warehouse has to know what each shop sells, to say what to send where (1.12). Quantities, never money.
        $more = $shop->isWarehouse() ? ['sold_30', 'sold_90', 'on_order', 'alert'] : [];
        foreach (ShopGroup::shops($root)->where('id', '!=', $shop->id) as $sister) {
            $stock = ShopStock::withoutGlobalScopes()->where('institution_id', $sister->id)->first();
            $items = $stock ? DB::table('shop_stock_items')->where('shop_stock_id', $stock->id)->orderBy('sku')
                ->get(['sku', 'name', 'qty', ...$more])->map(function ($i) use ($more) {
                    $item = ['sku' => $i->sku, 'name' => $i->name, 'qty' => self::qty($i->qty)];
                    foreach ($more as $f) {
                        $item[$f] = $i->{$f} === null ? null : self::qty($i->{$f});
                    }

                    return $item;
                })->all() : [];

            $branches[] = [
                'ref' => $sister->uuid,
                'name' => ShopGroup::shortName($sister, $root),
                'role' => $sister->shopRole(),
                'as_of' => $stock?->generated_at,
                'items' => $items,
            ];
        }

        return response()->json(['as_of' => self::stamp(), 'branches' => $branches]);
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

        return response()->json(['as_of' => self::stamp(), 'moves' => $moves->map->toDocument()->values()]);
    }

    public function moveStore(Request $request): JsonResponse
    {
        [$shop, $root, $document, $fail] = $this->open($request, 'move');
        if ($fail) {
            return $fail;
        }

        if ($errors = Move::errors($document)) {
            return $this->reject($shop, 'move', 'invalid_move', $errors);
        }

        $caller = $shop->uuid;
        if (! in_array($caller, [$document['from_ref'], $document['to_ref']], true)) {
            return $this->reject($shop, 'move', 'not_a_party', ['A shop may only post moves it sends or receives.']);
        }

        $shops = ShopGroup::shops($root)->keyBy('uuid');
        $from = $shops[$document['from_ref']] ?? null;
        $to = $shops[$document['to_ref']] ?? null;
        if (! $from || ! $to) {
            return $this->reject($shop, 'move', 'not_a_sister', ['Both shops must belong to the same owner, and be active.']);
        }

        return DB::transaction(function () use ($document, $shop, $from, $to, $root) {
            $move = BranchMove::withoutGlobalScopes()->with(['from', 'to'])->where('uuid', strtolower($document['id']))->lockForUpdate()->first();

            if ($move && ($move->from_institution_id !== $from->id || $move->to_institution_id !== $to->id)) {
                return response()->json(['error' => 'move_conflict', 'message' => 'This move is between other shops.', 'move' => $move->toDocument()], 409);
            }

            $decision = Move::decide($move ? ['kind' => $move->kind, 'state' => $move->state, 'origin' => $move->origin] : null, $document, $shop->uuid);

            if ($decision === Move::INVALID) {
                return $this->reject($shop, 'move', 'invalid_first_step', [
                    'A new ask starts as asked, by the shop that wants the goods; a new send starts as sent, by the shop they leave.',
                ]);
            }
            if ($decision === Move::CONFLICT) {
                return response()->json(['error' => 'move_conflict', 'message' => $document['state'] === Move::CANCELLED && $move->ownerMayWithdraw()
                    ? 'The owner gave this order: only the owner can withdraw it.'
                    : sprintf('This move is %s; that step is not allowed now.', $move->state), 'move' => $move->toDocument()], 409);
            }
            if ($decision === Move::REPEAT) {
                return response()->json(['status' => 'repeat', 'move' => $move->toDocument()], 200);
            }

            $step = ['state' => $document['state'], 'by_ref' => $shop->uuid, 'by' => $document['by'], 'note' => $document['note'] ?? null, 'at' => $document['at']];
            $state = $document['state'];
            $now = now();

            if ($decision === Move::NEW) {
                $move = new BranchMove([
                    'uuid' => strtolower($document['id']),
                    'body_id' => $root->id,
                    'kind' => $document['kind'],
                    'from_institution_id' => $from->id,
                    'to_institution_id' => $to->id,
                    'started_by_institution_id' => $shop->id,
                    'history' => [],
                ]);
            }

            // What is sent replaces what was asked: only what really leaves is sent.
            if (in_array($state, [Move::ASKED, Move::SENT, Move::RECEIVED], true) || $decision === Move::NEW) {
                $move->lines = array_values($document['lines']);
            }

            $move->state = $state;
            $move->at = $document['at'];
            $move->by = $document['by'];
            $move->note = $document['note'] ?? $move->note;
            $move->history = array_merge((array) $move->history, [$step]);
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
            $move->save();
            $move->load(['from', 'to']);

            SyncEvent::record($shop->id, SyncEvent::RECEIVED, null, __('Goods between shops: :state (:n lines).', ['state' => $state, 'n' => count($move->lines)]));

            return response()->json(['status' => 'accepted', 'move' => $move->toDocument()], $decision === Move::NEW ? 202 : 200);
        });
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

        // What its own system calls it is kept beside what this console calls it, and decides nothing (1.12).
        $said = $document['role'] ?? Shop::SHOP;
        if ($said !== $shop->role_said) {
            Institution::withoutGlobalScopes()->whereKey($shop->id)->update(['role_said' => $said]);
        }

        $version = $document['contract_version'] ?? null;
        if (is_string($version) && $version !== $shop->contract_version && ContractVersion::supports($version)) {
            Institution::withoutGlobalScopes()->whereKey($shop->id)->update(['contract_version' => $version]);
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
