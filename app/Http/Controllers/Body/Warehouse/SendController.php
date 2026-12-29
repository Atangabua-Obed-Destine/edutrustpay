<?php

namespace App\Http\Controllers\Body\Warehouse;

use App\Http\Controllers\Controller;
use App\Models\BranchMove;
use App\Models\Institution;
use App\Services\Warehouse\Here;
use App\Services\Warehouse\Num;
use App\Services\Warehouse\Refused;
use Brick\Math\BigDecimal;
use EdutrustPay\Contract\Move;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** Goods sent to a branch that did not ask for them: first which branch, then what. */
class SendController extends Controller
{
    public function create(Request $request, Here $here)
    {
        $branch = is_string($request->query('to')) ? $here->owner->branch($request->query('to')) : null;
        if (! $branch) {
            return view('body.warehouse.send-where', ['branches' => $here->owner->branches()->map(fn (Institution $b) => [
                'branch' => $b, 'list' => $here->owner->list($b), 'needs' => count($here->forms->advised($b)),
                'asked' => $here->moves()->where('from_institution_id', $here->warehouse->id)->where('to_institution_id', $b->id)->where('state', Move::ASKED)->count(),
            ])]);
        }

        [$waiting, $promised] = $this->askedFor($here, $branch);
        $goods = array_map(fn (array $g) => isset($promised[$g['id']])
            ? ['sub' => $g['sub'].' · '.__(':n asked for by :names', ['n' => Num::q($promised[$g['id']]['qty']), 'names' => implode(', ', array_unique($promised[$g['id']]['names']))])] + $g : $g, $here->forms->toSend($branch));

        return view('body.warehouse.send', [
            'id' => old('id', (string) Str::uuid()), 'branch' => $branch, 'name' => $here->owner->shortName($branch),
            'locations' => $here->owner->locations($branch), 'goods' => $goods, 'match' => $here->forms->productsOfBranch($branch),
            'advised' => $here->forms->advised($branch), 'waiting' => $waiting, 'hasList' => $here->owner->list($branch) !== null, 'max' => Move::MAX_LINES,
        ]);
    }

    public function store(Request $request, Here $here)
    {
        $data = $request->validate(['id' => ['required', 'uuid'], 'to' => ['required', 'uuid'], 'place' => ['nullable', 'string', 'max:64'], 'note' => ['nullable', 'string', 'max:'.Move::NOTE_MAX]]);
        $branch = $here->owner->branch($data['to']) ?? throw Refused::because('to', __('Choose the branch the goods go to.'));
        $lines = array_map(fn (array $l) => ['product' => $l['product'], 'qty' => $l['qty'], 'sku' => $l['pick'], 'as_new' => $l['as_new']], $here->forms->read($request, Move::MAX_LINES, ['qty' => 'qty']));
        $move = $here->dispatch->send($here->warehouse, $branch, MoveController::place($here, $branch, $data['place'] ?? null), $lines, $data['note'] ?? null, $data['id']);

        return redirect($here->url('moves.show', move: $move))->with('saved_form', $data['id'])->with('success', __('Sent. Print the delivery note and give it to the driver.'));
    }

    /**
     * What waits for an answer: the requests of this branch itself, and what
     * the others asked for, by the product.
     *
     * @return array{0: \Illuminate\Support\Collection<int, BranchMove>, 1: array<string, array{qty: BigDecimal, names: list<string>}>}
     */
    private function askedFor(Here $here, Institution $branch): array
    {
        $open = $here->moves()->where('from_institution_id', $here->warehouse->id)->where('state', Move::ASKED)->get();
        $promised = [];
        foreach ($open->where('to_institution_id', '!=', $branch->id) as $m) {
            $lines = array_values((array) $m->lines);
            foreach ($here->dispatch->productsOf($m) as $i => $p) {
                $promised[$p->uuid] = ['qty' => ($promised[$p->uuid]['qty'] ?? BigDecimal::zero())->plus($lines[$i]['qty']), 'names' => [...($promised[$p->uuid]['names'] ?? []), $here->owner->shortName($m->to)]];
            }
        }

        return [$open->where('to_institution_id', $branch->id)->values(), $promised];
    }
}
