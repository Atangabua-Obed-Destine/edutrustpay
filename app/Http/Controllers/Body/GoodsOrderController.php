<?php

namespace App\Http\Controllers\Body;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\BranchMove;
use App\Models\Institution;
use App\Services\BusinessService;
use App\Services\Warehouse\Codes;
use App\Services\Warehouse\Lines;
use App\Support\BodyContext;
use EdutrustPay\Contract\Move;
use EdutrustPay\Contract\Shop;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The owner orders goods to be sent from his warehouse, or from a branch, to a
 * branch (contract 1.12). An order is a move like the others: the staff of the
 * sender send what they can or refuse, and only then does any stock change. A
 * branch reads it in its own system, the warehouse in this console.
 */
class GoodsOrderController extends Controller
{
    public function __construct(private BusinessService $shops)
    {
    }

    public function create(Request $request)
    {
        $this->allowed($request);

        $stock = $this->shops->stock();
        // The warehouse, and the branches whose stock list has come in: what the others hold is not known.
        $senders = $this->shops->warehouses()->concat($this->shops->shops())->filter(fn (Institution $p) => isset($stock['lists'][$p->id]))->values();
        $asked = fn (string $key) => is_string($v = old($key, $request->query($key))) ? $v : null;
        $from = $senders->firstWhere('uuid', $asked('from')) ?? $senders->first();
        $receivers = $this->shops->shops()->reject(fn (Institution $p) => $from && $p->is($from))->values();
        $to = $receivers->firstWhere('uuid', $asked('to')) ?? ($receivers->count() === 1 ? $receivers->first() : null);

        return view('body.business.order', [
            'id' => $asked('id') ?? (string) Str::uuid(),
            'senders' => $senders,
            'receivers' => $receivers,
            'from' => $from,
            'to' => $to,
            'names' => $this->shops->places()->mapWithKeys(fn (Institution $p) => [$p->uuid => $this->shops->shortName($p)])->all(),
            'list' => $from ? $stock['lists'][$from->id] : null,
            'goods' => $from ? $this->goods($stock['rows'], $from, $receivers) : [],
            'suggested' => $from ? $this->suggested($stock['advice'], $from, $receivers) : [],
            'lines' => $this->chosen($request),
        ]);
    }

    public function store(Request $request)
    {
        $this->allowed($request);

        $data = $request->validate([
            'id' => ['required', 'uuid'],
            'from' => ['required', 'string'],
            'to' => ['required', 'string'],
            'note' => ['nullable', 'string', 'max:'.Move::NOTE_MAX],
            'lines' => ['required', 'array', 'max:'.Move::MAX_LINES],
            'lines.*.sku' => ['required', 'string', 'max:64'],
            'lines.*.qty' => ['nullable', 'string', 'max:20'],
        ], [
            'to.required' => __('Choose the branch the goods go to.'),
            'lines.required' => __('Add at least one product.'),
            'lines.max' => __('At most :max products in one order. Send the others in a second one.', ['max' => Move::MAX_LINES]),
        ], ['note' => __('note'), 'lines.*.qty' => __('quantity')]);

        $uuid = strtolower($data['id']);
        // The same form sent twice (a double click, a page reloaded) is one order.
        if (BranchMove::query()->where('uuid', $uuid)->exists()) {
            return redirect()->route('body.business.moves')->with('success', __('This order was already given.'));
        }

        $stock = $this->shops->stock();
        $from = $this->shops->places()->firstWhere('uuid', $data['from']);
        $to = $this->shops->shops()->firstWhere('uuid', $data['to']);
        if (! $from || ! isset($stock['lists'][$from->id])) {
            throw ValidationException::withMessages(['from' => __('Choose where the goods leave from.')]);
        }
        if (! $to || $to->is($from)) {
            throw ValidationException::withMessages(['to' => __('Choose the branch the goods go to.')]);
        }

        $owner = $this->shops->owner();
        $lines = (new Lines($owner, new Codes($owner)))->write($from, $to, true, $this->lines($data['lines'], $stock['rows'], $from));
        $now = now();
        $by = ['staff_number' => null, 'name' => mb_substr((string) $request->user()->name, 0, Shop::PERSON_MAX)];
        $note = trim((string) ($data['note'] ?? '')) ?: null;
        $at = $now->copy()->utc()->format('Y-m-d\TH:i:s\Z');

        try {
            DB::transaction(function () use ($uuid, $from, $to, $lines, $now, $by, $note, $at, $request) {
                $move = BranchMove::create([
                    'uuid' => $uuid,
                    'body_id' => BodyContext::currentBody()->id,
                    'kind' => Move::ASK,
                    'state' => Move::ASKED,
                    'origin' => Move::OWNER,
                    'from_institution_id' => $from->id,
                    'to_institution_id' => $to->id,
                    // As if the branch that gets them had asked: the sender answers it the same way.
                    'started_by_institution_id' => $to->id,
                    'ordered_by' => $request->user()->id,
                    'lines' => $lines,
                    'ordered_lines' => $lines,
                    'note' => $note,
                    'by' => $by,
                    'at' => $at,
                    'asked_at' => $now,
                    'history' => [['state' => Move::ASKED, 'by_ref' => $to->uuid, 'by' => $by, 'note' => $note, 'at' => $at, 'origin' => Move::OWNER]],
                ]);

                AuditLog::log('goods.ordered', BranchMove::class, $move->id, null, $this->about($move->load(['from', 'to'])), $move->body_id);
            });
        } catch (UniqueConstraintViolationException $e) {
            // The other half of a double click got there first.
            abort_unless(BranchMove::query()->where('uuid', $uuid)->exists(), 409);
        }

        $names = ['from' => $this->shops->shortName($from), 'to' => $this->shops->shortName($to)];

        return redirect()->route('body.business.moves')->with('success', $from->isWarehouse()
            ? __('Ordered. The people of :from see it on the page of the warehouse, and send the goods to :to. Until they answer you can withdraw it here.', $names)
            : __('Ordered. The system of :from reads the order by itself, and its staff send the goods to :to. Until they answer you can withdraw it here.', $names));
    }

    public function withdraw(Request $request, BranchMove $move)
    {
        $this->allowed($request);
        abort_unless($move->isOwnersOrder(), 404);

        $done = DB::transaction(function () use ($move, $request) {
            // Read again under a lock: the sender may be answering at this very moment.
            $move = BranchMove::query()->with(['from', 'to'])->whereKey($move->id)->lockForUpdate()->first();
            if (! $move?->ownerMayWithdraw()) {
                return false;
            }

            $by = ['staff_number' => null, 'name' => mb_substr((string) $request->user()->name, 0, Shop::PERSON_MAX)];
            $at = now()->utc()->format('Y-m-d\TH:i:s\Z');
            $move->update([
                'state' => Move::CANCELLED,
                'by' => $by,
                'at' => $at,
                'closed_at' => now(),
                'history' => [...(array) $move->history, ['state' => Move::CANCELLED, 'by_ref' => $move->to->uuid, 'by' => $by, 'note' => null, 'at' => $at, 'origin' => Move::OWNER]],
            ]);
            AuditLog::log('goods.withdrawn', BranchMove::class, $move->id, null, $this->about($move), $move->body_id);

            return true;
        });

        return redirect()->route('body.business.moves')->with($done ? 'success' : 'error', $done
            ? __('Withdrawn. If the goods had already left, they will show here as on the way.')
            : __('It could not be withdrawn: it has already been answered. See below where it stands.'));
    }

    private function allowed(Request $request): void
    {
        abort_unless($this->shops->mayOrder($request->user()), 404);
    }

    /** What the record of who did what keeps of it. */
    private function about(BranchMove $move): array
    {
        return [
            'institution_id' => $move->from_institution_id,
            'from' => $move->from->name,
            'to' => $move->to->name,
            'products' => count((array) $move->lines),
        ];
    }

    /**
     * What the sender holds and has not promised, with how each branch stands
     * for it: [held, sold in 30 days, on its way].
     *
     * @return list<array{sku: string, name: string, category: string, free: string, at: array<string, array{0: string, 1: string, 2: string}>}>
     */
    private function goods(array $rows, Institution $from, $receivers): array
    {
        $out = [];
        foreach ($rows as $r) {
            $free = self::free($r, $from);
            if ($free <= 0) {
                continue;
            }
            $at = [];
            foreach ($receivers as $p) {
                if ($s = $r['at'][$p->id] ?? null) {
                    $at[$p->uuid] = [BusinessService::q($s['qty']), BusinessService::q($s['sold_30']), BusinessService::q($s['coming'] ?? 0)];
                }
            }
            $here = $r['at'][$from->id];
            $out[] = ['sku' => (string) $here['sku'], 'name' => (string) $here['name'], 'category' => (string) $r['category'], 'free' => BusinessService::q($free), 'at' => (object) $at];
        }

        return $out;
    }

    /** What this console advises to send from here, branch by branch: uuid => [[sku, quantity], …]. */
    private function suggested(array $advice, Institution $from, $receivers): array
    {
        $refs = $receivers->pluck('uuid', 'id');
        $out = [];
        foreach ($advice as $a) {
            if ($a['kind'] === 'move' && $a['from'] === $from->id && isset($refs[$a['to']])) {
                $out[$refs[$a['to']]][] = ['sku' => (string) $a['sku'], 'qty' => BusinessService::q($a['qty'])];
            }
        }

        return $out;
    }

    /**
     * The lines the page starts with: those of a form that came back, or the one
     * product an advice was clicked for.
     *
     * @return list<array{sku: string, qty: string}>
     */
    private function chosen(Request $request): array
    {
        $lines = old('lines', is_string($request->query('sku')) ? [['sku' => $request->query('sku'), 'qty' => $request->query('qty')]] : []);

        return collect(is_array($lines) ? $lines : [])->filter(fn ($l) => is_array($l) && is_string($l['sku'] ?? null))
            ->map(fn ($l) => ['sku' => $l['sku'], 'qty' => is_string($l['qty'] ?? null) ? $l['qty'] : ''])->take(Move::MAX_LINES)->values()->all();
    }

    /**
     * The lines as the contract writes them, each checked against what the sender holds.
     *
     * @return list<array{sku: string, name: string, qty: string}>
     */
    private function lines(array $asked, array $rows, Institution $from): array
    {
        $rows = collect($rows)->filter(fn ($r) => isset($r['at'][$from->id]))->keyBy(fn ($r) => strtolower((string) $r['at'][$from->id]['sku']));
        $place = $this->shops->shortName($from);
        $want = [];
        $wrong = [];

        foreach ($asked as $l) {
            $key = strtolower($l['sku']);
            $row = $rows[$key] ?? null;
            if (! $row) {
                $wrong[] = __(':code is not in the stock list of :from. Take it out.', ['code' => $l['sku'], 'from' => $place]);

                continue;
            }
            // "2,5" as it is written here, "1 200" with its space.
            $typed = str_replace([' ', "\u{00A0}", "\u{202F}", ','], ['', '', '', '.'], trim((string) ($l['qty'] ?? '')));
            if (preg_match('/^\d{1,9}(\.\d{1,3})?$/', $typed) !== 1 || (float) $typed <= 0) {
                $wrong[] = __(':name: write how many, above zero.', ['name' => $row['at'][$from->id]['name']]);

                continue;
            }
            $want[$key] = ($want[$key] ?? 0) + (float) $typed;
        }

        foreach ($want as $key => $qty) {
            $free = self::free($rows[$key], $from);
            if ($qty > $free + 0.0005) {
                $wrong[] = $free > 0
                    ? __(':name: :from has :free not yet promised, so :qty cannot be sent.', ['name' => $rows[$key]['at'][$from->id]['name'], 'from' => $place, 'free' => BusinessService::q($free), 'qty' => BusinessService::q($qty)])
                    : __(':name: :from has none left that is not promised.', ['name' => $rows[$key]['at'][$from->id]['name'], 'from' => $place]);
            }
        }

        if ($wrong) {
            throw ValidationException::withMessages(['lines' => array_slice($wrong, 0, 8)]);
        }

        return array_map(fn ($key, $qty) => [
            'sku' => (string) $rows[$key]['at'][$from->id]['sku'],
            'name' => (string) $rows[$key]['at'][$from->id]['name'],
            'qty' => BusinessService::q($qty),
        ], array_keys($want), array_values($want));
    }

    /** Held there, less what is already promised to others. */
    private static function free(array $row, Institution $from): float
    {
        $s = $row['at'][$from->id] ?? null;

        return $s ? round((float) $s['qty'] - (float) ($s['promised'] ?? 0), 3) : 0.0;
    }
}
