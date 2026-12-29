<?php

namespace App\Http\Controllers\Body\Warehouse;

use App\Http\Controllers\Controller;
use App\Models\WarehouseEntry;
use App\Services\Warehouse\Here;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/** Goods broken, spoiled, stolen or otherwise gone. */
class LossController extends Controller
{
    private const MAX = 100;

    public function create(Here $here)
    {
        return view('body.warehouse.loss', ['id' => old('id', (string) Str::uuid()), 'goods' => $here->forms->held(), 'reasons' => self::reasons(), 'max' => self::MAX]);
    }

    public function store(Request $request, Here $here)
    {
        $data = $request->validate(['id' => ['required', 'uuid'], 'note' => ['nullable', 'string', 'max:500']]);
        $lines = $here->forms->read($request, self::MAX, ['qty' => 'qty', 'reason' => array_keys(self::reasons())]);
        $here->counting->lose($here->warehouse, $data['id'], $lines, $data['note'] ?? null);

        return redirect($here->url('history', kind: WarehouseEntry::LOSS))->with('saved_form', $data['id'])->with('success', __('Written off.'));
    }

    /** @return array<string, string> goods lost on the road are written off at their delivery */
    private static function reasons(): array
    {
        return Arr::except(WarehouseEntry::reasons(), ['lost_on_road']);
    }
}
