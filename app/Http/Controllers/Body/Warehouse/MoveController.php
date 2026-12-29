<?php

namespace App\Http\Controllers\Body\Warehouse;

use App\Http\Controllers\Controller;
use App\Models\BranchMove;
use App\Models\WarehouseProduct;
use App\Services\Warehouse\Forms;
use App\Services\Warehouse\Here;
use App\Services\Warehouse\Ledger;
use App\Services\Warehouse\Lines;
use App\Services\Warehouse\Num;
use App\Services\Warehouse\Refused;
use App\Support\Excel\Workbook;
use EdutrustPay\Contract\Move;
use EdutrustPay\Contract\MoveCode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** Goods between the warehouse and the branches: asked for, sent, received short, taken back, sent back. */
class MoveController extends Controller
{
    public function index(Request $request, Here $here)
    {
        $show = $this->shown($request);

        return view('body.warehouse.moves', [
            'moves' => $this->list($request, $here)->orderByDesc('updated_at')->orderByDesc('id')->paginate(50)->withQueryString(),
            'show' => $show, 'asked' => array_filter($request->only(['show', 'branch', 'q']), 'is_string'),
            'counts' => ['to_answer' => $this->of($here, 'to_answer')->count(), 'road' => $this->of($here, 'road')->count(), 'to_receive' => $this->of($here, 'to_receive')->count()],
        ]);
    }

    public function export(Request $request, Here $here)
    {
        $moves = $this->list($request, $here)->orderByDesc('updated_at')->orderByDesc('id')->get();
        $costs = $here->costs();
        $title = __('Deliveries');
        $book = new Workbook($title.' · '.$here->name(), $title);
        $book->about($title, __('Goods between :warehouse and the branches.', ['warehouse' => $here->name()]), [__('Warehouse') => $here->warehouse->name, $title => count_text($moves->count())],
            [__('Each product has a line. The codes are those of the warehouse.')], [$title => __('One line per product of each delivery')]);
        $s = $book->sheet($title);
        $s->widths([12, 12, 26, 26, 16, 18, 16, 36, 12, 12, 12, ...($costs ? [14] : [])]);
        $s->heading($title.' · '.$here->name(), local_time(now()), $costs ? 12 : 11);
        $s->header([__('Number'), __('Sent on'), __('From'), __('To'), __('Location'), __('State'), __('Code'), __('Product'), __('Unit'), __('Quantity'), __('Arrived'), ...($costs ? [__('Value (FCFA)')] : [])]);
        foreach ($moves as $m) {
            foreach ($m->linesFor($m->from_institution_id === $here->warehouse->id ? 'from' : 'to') as $l) {
                $s->row([self::code($m), $m->sent_at ? local_time($m->sent_at, 'Y-m-d') : null, $here->owner->shortName($m->from), $here->owner->shortName($m->to), $m->to_place['name'] ?? null, self::word($m, $here),
                    $l['sku'], $l['name'], $l['unit'] ?? null, Workbook::num($l['qty']), Workbook::num($l['received_qty'] ?? null),
                    ...($costs ? [isset($l['cost']) && $m->sent_at ? Workbook::num((float) $l['cost'] * (float) $l['qty']) : null] : [])]);
            }
        }
        $s->printSetup();

        return $book->download(Workbook::filename($title, $here->name(), local_today()->toDateString()));
    }

    public function show(Request $request, Here $here)
    {
        $m = $here->move($request->route('move'));
        $from = $m->from_institution_id === $here->warehouse->id;
        $other = $from ? $m->to : $m->from;
        $data = ['m' => $m, 'code' => self::code($m), 'fromHere' => $from, 'other' => $other, 'lines' => array_values((array) $m->lines), 'products' => $here->dispatch->productsOf($m), 'form' => null];

        if ($from && $m->state === Move::ASKED && $here->may('send')) {
            $data = ['form' => 'answer', 'locations' => $m->to_place ? [] : $here->owner->locations($m->to)] + $this->toAnswer($m, $here, $data['products']) + $data;
        } elseif ($from && $m->state === Move::SENT && $here->may('send')) {
            $data = ['form' => 'back', 'mayReceive' => $here->dispatch->mayStillReceive($m)] + $data;
        } elseif ($from && $m->state === Move::RECEIVED && $m->shortLines() && $here->may('send') && $m->sent_at) {
            $data = ['form' => 'van', 'id' => old('id', (string) Str::uuid()), 'goods' => $this->missing($m)] + $data;
        } elseif (! $from && $m->state === Move::SENT && $here->may('receive')) {
            $data = ['form' => 'receive'] + $this->toReceive($m, $here, $data['products']) + $data;
        }

        return view('body.warehouse.move', $data);
    }

    /** The paper that goes with the van. */
    public function note(Request $request, Here $here)
    {
        $m = $here->move($request->route('move'));
        abort_unless($m->from_institution_id === $here->warehouse->id && $m->wasSentBefore(), 404);

        return view('body.warehouse.note', ['m' => $m, 'code' => self::code($m), 'lines' => $m->linesFor('to'), 'sender' => $m->stepAt(Move::SENT)]);
    }

    public function answer(Request $request, Here $here)
    {
        $m = $here->move($request->route('move'));
        abort_unless($m->from_institution_id === $here->warehouse->id, 404);
        $data = $request->validate(['note' => ['nullable', 'string', 'max:'.Move::NOTE_MAX], 'place' => ['nullable', 'string', 'max:64']]);
        $lines = $here->forms->readGiven($request, array_column((array) $m->lines, 'name'), ['qty' => 'count']);
        $products = $m->isOwnersOrder() ? [] : $here->forms->picked($lines);
        $answers = [];
        foreach ($lines as $i => $l) {
            $answers[$i] = ['qty' => $l['qty']] + ($m->isOwnersOrder() ? ['sku' => $l['pick'], 'as_new' => $l['as_new']] : ['product' => $products[$i] ?? null]);
        }
        $here->dispatch->answer($m, $answers, self::place($here, $m->to, $data['place'] ?? null), $data['note'] ?? null);

        return redirect($here->url('moves.show', move: $m))->with('saved_form', $m->uuid)->with('success', __('Sent. Print the delivery note and give it to the driver.'));
    }

    public function refuse(Request $request, Here $here)
    {
        $m = $here->move($request->route('move'));
        abort_unless($m->from_institution_id === $here->warehouse->id, 404);
        $data = $request->validate(['why' => ['required', 'string', 'max:'.Move::NOTE_MAX]], ['why.required' => __('Say why, for the branch to read.')]);
        $here->dispatch->refuse($m, $data['why']);

        return redirect($here->url('moves.show', move: $m))->with('success', __('Refused. The branch reads why.'));
    }

    public function takeBack(Request $request, Here $here)
    {
        $m = $here->move($request->route('move'));
        abort_unless($m->from_institution_id === $here->warehouse->id, 404);
        $data = $request->validate(['why' => ['nullable', 'string', 'max:'.Move::NOTE_MAX], 'where' => ['required', 'in:here,lost']], ['where.required' => __('Say first where the goods are.')]);
        $here->dispatch->takeBack($m, $data['why'] ?? null, $data['where'] === 'lost');

        return redirect($here->url('moves.show', move: $m))->with('success', $data['where'] === 'lost' ? __('Written off as lost on the road.') : __('Taken back. The goods are in the stock again.'));
    }

    public function cameBack(Request $request, Here $here)
    {
        $m = $here->move($request->route('move'));
        abort_unless($m->from_institution_id === $here->warehouse->id, 404);
        $data = $request->validate(['id' => ['required', 'uuid']]);
        $lines = $here->forms->readGiven($request, array_column((array) $m->lines, 'name'), ['qty' => 'count?']);
        $here->dispatch->cameBack($m, array_filter(array_map(fn ($l) => $l['qty'], $lines)), $data['id']);

        return redirect($here->url('moves.show', move: $m))->with('success', __('Entered. They are in the stock again.'));
    }

    public function receive(Request $request, Here $here)
    {
        $m = $here->move($request->route('move'));
        abort_unless($m->to_institution_id === $here->warehouse->id, 404);
        $data = $request->validate(['note' => ['nullable', 'string', 'max:'.Move::NOTE_MAX]]);
        $lines = $here->forms->readGiven($request, array_column((array) $m->lines, 'name'), ['arrived' => 'count', 'broken' => 'count?', 'cost' => 'cost?']);
        $products = $here->forms->picked($lines);
        $counted = [];
        foreach ($lines as $i => $l) {
            $counted[$i] = ['arrived' => $l['arrived'], 'broken' => $l['broken'], 'cost' => $l['cost'], 'product' => $products[$i] ?? null];
        }
        $here->dispatch->receive($m, $counted, $data['note'] ?? null);

        return redirect($here->url('moves.show', move: $m))->with('saved_form', $m->uuid)->with('success', __('Received. The goods are in the stock.'));
    }

    // -----------------------------------------------------------------------

    public static function code(BranchMove $m): string
    {
        return MoveCode::of($m->uuid, $m->from->uuid, $m->to->uuid);
    }

    /** The location goods go to, as the form says it: none, or one the branch has. */
    public static function place(Here $here, \App\Models\Institution $branch, ?string $id): ?array
    {
        if (trim((string) $id) === '') {
            return null;
        }

        return $here->owner->location($branch, $id) ?? throw Refused::because('place', __(':branch does not have this location any more. Choose another.', ['branch' => $here->owner->shortName($branch)]));
    }

    public static function word(BranchMove $m, Here $here): string
    {
        return match ($m->state) {
            Move::ASKED => __('Asked'), Move::SENT => __('On the way'), Move::RECEIVED => $m->shortLines() ? __('Arrived short') : __('Received'), Move::REFUSED => __('Refused'),
            default => $m->from_institution_id === $here->warehouse->id && $m->wasSentBefore() ? __('Taken back') : __('Cancelled'),
        };
    }

    /** @param  array<int, WarehouseProduct>  $products  by position */
    private function toAnswer(BranchMove $m, Here $here, array $products): array
    {
        $stock = $here->stock()->get()->keyBy('warehouse_product_id');
        $order = $m->isOwnersOrder();
        $goods = $unknown = [];
        $left = [];
        foreach (array_values((array) $m->lines) as $i => $l) {
            $p = $products[$i] ?? null;
            $held = Num::of($p ? $stock[$p->id]->qty ?? null : null);
            $known = $p && (! $order || ($l['open'] ?? null) !== 'to' || $here->codes->codeAt($m->to, $p->id));
            // Two lines of one product share what there is.
            $free = $p ? $left[$p->id] ?? $held : null;
            $give = $free ? Num::min($free, Num::of($l['qty'])) : null;
            if ($p) {
                $left[$p->id] = $free->minus($give);
            }
            $goods[] = [
                'id' => (string) $i, 'sku' => $p->sku ?? (string) ($l['to_sku'] ?? $l['sku']), 'name' => $p->name ?? (string) ($l['to_name'] ?? $l['name']),
                'sub' => implode(' · ', array_filter([__(':n asked for', ['n' => Forms::withUnit(Num::q($l['qty']), $l['unit'] ?? null)]), $p ? __(':n held here', ['n' => Num::q($held)]) : null])),
                'limit' => Num::q($p ? Num::min($held, Num::of($l['qty'])) : $l['qty']), 'price' => $p && Num::cost($p->price) ? Num::m($p->price) : null,
                'known' => $known ? ($p->sku !== ($l['to_sku'] ?? $l['sku']) ? __('At :branch: :code · :name', ['branch' => $here->owner->shortName($m->to), 'code' => $l['to_sku'] ?? $l['sku'], 'name' => $l['to_name'] ?? $l['name']]) : ' ') : null,
                'values' => ['qty' => $give ? Num::q($give) : ''],
            ];
            if (! $known) {
                $unknown[(string) $i] = ['name' => (string) ($l['to_name'] ?? $l['name']), 'unit' => $l['unit'] ?? null, 'product' => $p?->uuid];
            }
        }
        $match = null;
        if ($unknown && $order) {
            $match = $here->forms->productsOfBranch($m->to);
            $near = (array) $match['near'];
            $match['near'] = (object) array_map(fn (array $u) => $near[$u['product']] ?? [], $unknown);
        } elseif ($unknown) {
            $match = $here->forms->productsOfList($m->to, $unknown);
        }

        return ['goods' => $goods, 'match' => $match];
    }

    /** @param  array<int, WarehouseProduct>  $products  by position */
    private function toReceive(BranchMove $m, Here $here, array $products): array
    {
        $stock = $here->stock()->get()->keyBy('warehouse_product_id');
        $goods = $unknown = [];
        $askCost = false;
        foreach (array_values((array) $m->lines) as $i => $l) {
            $p = $products[$i] ?? null;
            $row = $p ? $stock[$p->id] ?? null : null;
            $askCost = $askCost || (! Num::cost($l['cost'] ?? null) && (! $row || Ledger::unitCost($row) === null));
            $goods[] = [
                'id' => (string) $i, 'sku' => $p->sku ?? (string) ($l['from_sku'] ?? $l['sku']), 'name' => $p->name ?? (string) ($l['from_name'] ?? $l['name']),
                'sub' => __(':n sent', ['n' => Forms::withUnit(Num::q($l['qty']), $l['unit'] ?? null)]), 'limit' => Num::q($l['qty']),
                'known' => $p ? ($p->sku !== ($l['from_sku'] ?? $l['sku']) ? __('At :branch: :code · :name', ['branch' => $here->owner->shortName($m->from), 'code' => $l['from_sku'] ?? $l['sku'], 'name' => $l['from_name'] ?? $l['name']]) : ' ') : null,
            ];
            if (! $p) {
                $unknown[(string) $i] = ['name' => (string) ($l['from_name'] ?? $l['name']), 'unit' => $l['unit'] ?? null];
            }
        }

        return ['goods' => $goods, 'askCost' => $askCost, 'match' => $unknown ? $here->forms->productsOfList($m->from, $unknown) : null];
    }

    /** What did not arrive of a delivery, for what the van brings back. */
    private function missing(BranchMove $m): array
    {
        $goods = [];
        foreach (array_values((array) $m->lines) as $i => $l) {
            if (($n = Lines::missing($l)) > 0) {
                $goods[] = ['id' => (string) $i, 'sku' => $l['from_sku'] ?? $l['sku'], 'name' => $l['from_name'] ?? $l['name'], 'sub' => __(':n missing', ['n' => Num::q($n)]), 'limit' => Num::q($n)];
            }
        }

        return $goods;
    }

    private function shown(Request $request): string
    {
        $show = $request->query('show');

        return in_array($show, ['to_answer', 'road', 'to_receive', 'short', 'closed'], true) ? $show : 'all';
    }

    /** @return Builder<BranchMove> */
    private function of(Here $here, string $show): Builder
    {
        $id = $here->warehouse->id;

        return match ($show) {
            'to_answer' => $here->moves()->where('state', Move::ASKED)->where('from_institution_id', $id),
            'road' => $here->moves()->where('state', Move::SENT)->where('from_institution_id', $id),
            'to_receive' => $here->moves()->where('state', Move::SENT)->where('to_institution_id', $id),
            'short' => $here->moves()->whereIn('id', $here->moves()->where('state', Move::RECEIVED)->get()->filter(fn (BranchMove $m) => $m->shortLines() || $m->look_into)->pluck('id')),
            'closed' => $here->moves()->whereNotIn('state', Move::OPEN),
            default => $here->moves(),
        };
    }

    /** @return Builder<BranchMove> as asked for in the address */
    private function list(Request $request, Here $here): Builder
    {
        $branch = is_string($request->query('branch')) ? $here->owner->branch($request->query('branch')) : null;
        $q = is_string($request->query('q')) ? trim($request->query('q')) : '';
        $moves = $this->of($here, $this->shown($request))
            ->when($branch, fn (Builder $x) => $x->where(fn (Builder $y) => $y->where('from_institution_id', $branch->id)->orWhere('to_institution_id', $branch->id)));
        if ($q !== '') {
            // The number on the paper is worked out, and the names are inside the lines: read here, not by the database.
            $code = str_replace(['-', ' '], '', mb_strtoupper($q));
            $words = Str::lower(Str::ascii($q));
            $moves->whereIn('id', (clone $moves)->get()->filter(fn (BranchMove $m) => str_replace('-', '', self::code($m)) === $code
                || collect((array) $m->lines)->contains(fn ($l) => str_contains(Str::lower(Str::ascii(implode(' ', array_filter([$l['name'], $l['sku'], $l['to_name'] ?? null, $l['to_sku'] ?? null, $l['from_name'] ?? null, $l['from_sku'] ?? null])))), $words)))->pluck('id'));
        }

        return $moves;
    }
}
