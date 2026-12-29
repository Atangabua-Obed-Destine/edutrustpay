<?php

namespace App\Http\Controllers\Body\Warehouse;

use App\Http\Controllers\Controller;
use App\Models\WarehouseCountLine;
use App\Models\WarehouseEntry;
use App\Services\Warehouse\Here;
use App\Services\Warehouse\Num;
use App\Services\Warehouse\Refused;
use Illuminate\Http\Request;

/** Counting the warehouse: each number is saved as it is typed, by several people at once if they like. */
class CountController extends Controller
{
    public function index(Here $here)
    {
        return view('body.warehouse.counts', [
            'open' => $here->counts()->whereNull('closed_at')->withCount('lines')->first(),
            'closed' => $here->counts()->whereNotNull('closed_at')->orderByDesc('closed_at')->paginate(30),
        ]);
    }

    public function store(Request $request, Here $here)
    {
        $data = $request->validate(['note' => ['nullable', 'string', 'max:500']]);

        return redirect($here->url('counts.show', count: $here->counting->start($here->warehouse, $data['note'] ?? null)));
    }

    public function show(Request $request, Here $here)
    {
        $count = $here->count($request->route('count'));
        if (! $count->isOpen()) {
            return view('body.warehouse.count-closed', [
                'count' => $count,
                'entries' => $here->entries()->where('warehouse_count_id', $count->id)->with(['product', 'stockCount'])->orderBy('id')->get(),
                'value' => $here->costs() ? $here->entries()->where('warehouse_count_id', $count->id)->sum('value') : null,
            ]);
        }

        $mine = $count->lines()->where('user_id', $request->user()->id)->get()->keyBy('warehouse_product_id');
        $others = $count->lines()->where(fn ($q) => $q->where('user_id', '!=', $request->user()->id)->orWhereNull('user_id'))->get()->groupBy('warehouse_product_id');
        $held = $here->stock()->where('qty', '>', 0)->pluck('warehouse_product_id')->flip();

        return view('body.warehouse.count', [
            'count' => $count, 'mayCount' => $here->may('count'),
            // What the books say is not shown: whoever counts writes what they see.
            'rows' => $here->owner->products()->where(fn ($q) => $q->where('is_active', true)->orWhereIn('id', $held->keys()))->orderBy('category')->orderBy('name')->get()->map(fn ($p) => [
                'product' => $p, 'held' => $held->has($p->id), 'mine' => isset($mine[$p->id]) ? Num::q($mine[$p->id]->qty) : '',
                'others' => ($others[$p->id] ?? collect())->map(fn (WarehouseCountLine $l) => $l->user_name.': '.Num::q($l->qty))->implode(', '),
            ]),
            'result' => $here->counting->result($count), 'missing' => $here->counting->notCounted($count),
        ]);
    }

    /** One number, as it is typed: answered to the page's own script, or by going back to it. */
    public function say(Request $request, Here $here)
    {
        $count = $here->count($request->route('count'));
        $data = $request->validate(['product' => ['required', 'uuid'], 'qty' => ['nullable', 'string', 'max:20']]);
        $typed = trim((string) ($data['qty'] ?? ''));
        $qty = $typed === '' ? null : (Num::typed($typed, 3) ?? throw Refused::because('qty', __('“:value” is not a number.', ['value' => $typed])));
        $line = $here->counting->say($count, $here->product($data['product']), $qty);

        return $request->expectsJson() ? response()->json(['saved' => $line ? Num::q($line->qty) : null]) : redirect($here->url('counts.show', count: $count));
    }

    public function again(Request $request, Here $here)
    {
        $count = $here->count($request->route('count'));
        $product = $here->product($request->validate(['product' => ['required', 'uuid']])['product']);
        $here->counting->again($count, $product);

        return redirect($here->url('counts.show', count: $count))->with('success', __('Count :name again: its numbers were taken away.', ['name' => $product->name]));
    }

    public function close(Request $request, Here $here)
    {
        $count = $here->count($request->route('count'));
        $data = $request->validate(['costs' => ['nullable', 'array', 'max:500'], 'costs.*' => ['nullable', 'string', 'max:20']]);
        $costs = [];
        foreach ($data['costs'] ?? [] as $id => $typed) {
            if (trim((string) $typed) !== '') {
                $costs[(int) $id] = Num::cost(Num::money($typed)) ?? throw Refused::because('costs.'.(int) $id, __('“:value” is not a number.', ['value' => $typed]));
            }
        }
        if (! $count->lines()->exists() && $count->isOpen()) {
            throw Refused::because('count', __('Nobody has counted anything yet.'));
        }
        $done = $here->counting->close($count, $costs);
        $again = array_column($done->result['again'] ?? [], 'name');

        return redirect($here->url('counts.show', count: $done))->with('success', __('The count is closed, and the books are what was counted.'))
            ->with($again ? ['warning' => __('Not changed, because goods moved while they were counted: :names. Count them again.', ['names' => implode(', ', $again)])] : []);
    }

    public function drop(Request $request, Here $here)
    {
        $here->counting->drop($here->count($request->route('count')));

        return redirect($here->url('counts'))->with('success', __('The count was taken away.'));
    }
}
