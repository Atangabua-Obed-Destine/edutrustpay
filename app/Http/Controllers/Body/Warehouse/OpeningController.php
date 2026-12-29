<?php

namespace App\Http\Controllers\Body\Warehouse;

use App\Http\Controllers\Controller;
use App\Services\Warehouse\Here;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** What is in the warehouse on the day it comes into this console. */
class OpeningController extends Controller
{
    private const MAX = 300;

    public function create(Here $here)
    {
        $known = $here->entries()->distinct()->pluck('warehouse_product_id');
        $goods = $here->owner->products()->where('is_active', true)->whereNotIn('id', $known)->orderBy('name')->get()->map(fn ($p) => $here->forms->product($p, (string) $p->unit))->all();

        return view('body.warehouse.opening', ['id' => old('id', (string) Str::uuid()), 'goods' => $goods, 'known' => $known->count(), 'max' => self::MAX]);
    }

    public function store(Request $request, Here $here)
    {
        $data = $request->validate(['id' => ['required', 'uuid']]);
        $done = $here->purchasing->open($here->warehouse, $data['id'], $here->forms->read($request, self::MAX, ['qty' => 'qty', 'cost' => 'cost']));

        return redirect($here->url('products', show: 'held'))->with('saved_form', $data['id'])
            ->with('success', __('The first stock is entered. The rest can be added the same way.'))
            ->with($done['had'] ? ['warning' => __('Left as they were, because something was written about them already: :names. Count them instead.', ['names' => implode(', ', array_slice($done['had'], 0, 8))])] : []);
    }
}
