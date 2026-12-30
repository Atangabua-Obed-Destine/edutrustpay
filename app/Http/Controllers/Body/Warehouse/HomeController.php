<?php

namespace App\Http\Controllers\Body\Warehouse;

use App\Http\Controllers\Controller;
use App\Models\BranchMove;
use App\Models\Purchase;
use App\Models\WarehouseStock;
use App\Services\BusinessService;
use App\Services\Warehouse\Here;
use App\Services\Warehouse\Num;
use EdutrustPay\Contract\Move;
use Illuminate\Http\Request;

/** The warehouse at a glance: what waits for its people, what it holds and owes, and what happened last. */
class HomeController extends Controller
{
    public function show(Request $request, Here $here)
    {
        $stock = $here->stock()->with('product')->get();
        $held = $stock->filter(fn (WarehouseStock $s) => (float) $s->qty > 0);
        $id = $here->warehouse->id;
        $open = $here->moves()->whereIn('state', Move::OPEN)->get();
        $owing = $here->costs() ? $here->purchases()->owing()->with('supplier')->get() : collect();
        $soon = $owing->filter(fn (Purchase $p) => $p->due_on && $p->due_on->lte(local_today()->addDays(7)));

        $byProduct = $stock->keyBy('warehouse_product_id');
        $low = $here->owner->products()->where('is_active', true)->where('alert', '>', 0)->orderBy('name')->get()
            ->filter(fn ($p) => Num::of($byProduct[$p->id]->qty ?? '0')->isLessThanOrEqualTo($p->alert))
            ->map(fn ($p) => ['product' => $p, 'qty' => Num::q($byProduct[$p->id]->qty ?? '0')])->values();

        $sum = fn ($of) => $of->sum(fn (Purchase $p) => (float) $p->owed());
        $sent = $here->moves()->where('from_institution_id', $id)->whereNotNull('sent_at')->exists();

        return view('body.warehouse.home', [
            'mine' => $here->owner->warehousesFor($request->user()),
            'held' => $held->count(),
            'value' => $here->costs() ? $held->sum(fn (WarehouseStock $s) => (float) $s->value) : null,
            'toAnswer' => $open->filter(fn (BranchMove $m) => $m->state === Move::ASKED && $m->from_institution_id === $id)->values(),
            'toReceive' => $open->filter(fn (BranchMove $m) => $m->state === Move::SENT && $m->to_institution_id === $id)->values(),
            'road' => $road = $open->filter(fn (BranchMove $m) => $m->state === Move::SENT && $m->from_institution_id === $id)->values(),
            'late' => $road->filter(fn (BranchMove $m) => app(BusinessService::class)->isLate($m)),
            'lookInto' => $here->moves()->whereNotNull('look_into')->where('updated_at', '>=', now()->subDays(30))->get(),
            'toSettle' => $here->may('products') ? count($here->catalogue->proposals()) + $here->owner->matches()->whereNotNull('doubt')->count() : 0,
            'count' => $here->counts()->whereNull('closed_at')->first(),
            'low' => $low,
            'owed' => $here->costs() ? $sum($owing) : null,
            'overdue' => $sum($owing->filter->isOverdue()),
            'soon' => $soon,
            'soonSum' => $sum($soon),
            'needs' => $this->needs($here),
            'entries' => $here->entries()->with(['product', 'move.from', 'move.to', 'purchaseLine.purchase', 'stockCount'])->orderByDesc('id')->limit(10)->get(),
            'steps' => $sent ? null : $this->steps($here, $stock->isNotEmpty()),
        ]);
    }

    /** @return list<array{branch: \App\Models\Institution, products: int}> branches short of something that is held here */
    private function needs(Here $here): array
    {
        $out = [];
        foreach ($here->may('send') ? $here->owner->branches() : [] as $branch) {
            if ($n = count($here->forms->advised($branch))) {
                $out[] = ['branch' => $branch, 'products' => $n];
            }
        }

        return $out;
    }

    /** The first days, in order, until the first delivery has left. */
    private function steps(Here $here, bool $stocked): array
    {
        // Done when each branch has something matched: the second branch often comes days after the first.
        $matched = $here->owner->matches()->whereNull('doubt')->distinct()->pluck('institution_id')->flip();
        $left = $here->owner->branches()->reject(fn ($b) => $matched->has($b->id));

        return array_values(array_filter([
            ['done' => $here->owner->hasProducts(), 'title' => __('Make the product list'), 'text' => __('Bring it in from a branch, or add the products one by one.'), 'url' => $here->may('products') ? $here->url('products.import') : null],
            ['done' => $stocked, 'title' => __('Enter what is in the warehouse today'), 'text' => __('Each product, how many there are and what one cost.'), 'url' => $here->may('count') && $here->costs() ? $here->url('opening') : null],
            ['done' => $matched->isNotEmpty() && $left->isEmpty(), 'title' => __('Say which product of each branch is which'), 'text' => __('Every branch has its own codes. Said once, it is remembered.').($matched->isNotEmpty() && $left->isNotEmpty() ? ' '.__('Still to do: :branches.', ['branches' => $left->map(fn ($b) => $here->owner->shortName($b))->join(', ')]) : ''), 'url' => $here->may('products') ? $here->url('matching') : null],
            ['done' => false, 'title' => __('Send the first goods'), 'text' => __('Choose the branch and its location, print the delivery note, and give it to the driver.'), 'url' => $here->may('send') ? $here->url('send') : null],
        ]));
    }
}
