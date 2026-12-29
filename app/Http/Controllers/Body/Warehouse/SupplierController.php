<?php

namespace App\Http\Controllers\Body\Warehouse;

use App\Http\Controllers\Controller;
use App\Models\Purchase;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Services\Warehouse\Here;
use App\Services\Warehouse\Num;
use App\Services\Warehouse\Purchasing;
use App\Services\Warehouse\Refused;
use App\Support\Excel\Workbook;
use Brick\Math\BigDecimal;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/** Whom the warehouse buys from, what is owed to each and what was paid. */
class SupplierController extends Controller
{
    public function index(Here $here)
    {
        return view('body.warehouse.suppliers', ['rows' => $this->rows($here)]);
    }

    public function export(Here $here)
    {
        $rows = $this->rows($here);
        $title = __('Suppliers');
        $book = new Workbook($title.' · '.$here->name(), $title);
        $book->about($title, __('Whom :warehouse buys from, and what is owed to each.', ['warehouse' => $here->name()]), [__('Warehouse') => $here->warehouse->name], [__('Amounts in FCFA.')], [$title => __('One line per supplier')]);
        $s = $book->sheet($title);
        $s->widths([34, 18, 14, 16, 16, 16, 40]);
        $s->heading($title.' · '.$here->name(), local_time(now()), 7);
        $s->header([__('Supplier'), __('Phone'), __('Last purchase'), __('Bought'), __('Owed'), __('Should have been paid'), __('Note')]);
        foreach ($rows as $r) {
            $s->row([$r['supplier']->name, $r['supplier']->phone, $r['last']?->format('Y-m-d'), Workbook::num($r['bought']), Workbook::num($r['owed']), Workbook::num($r['overdue']), $r['supplier']->note]);
        }
        $s->row([__('Total'), null, null, Workbook::num($rows->sum('bought')), Workbook::num($rows->sum('owed')), Workbook::num($rows->sum('overdue'))], 'total');
        $s->printSetup();

        return $book->download(Workbook::filename($title, $here->name(), local_today()->toDateString()));
    }

    public function show(Request $request, Here $here)
    {
        $supplier = $here->supplier($request->route('supplier'));
        $purchases = $here->purchases()->where('supplier_id', $supplier->id)->with('lines.product')->orderByDesc('bought_on')->orderByDesc('id')->get();

        return view('body.warehouse.supplier', [
            'supplier' => $supplier, 'purchases' => $purchases,
            'owing' => $purchases->filter(fn (Purchase $p) => in_array($p->status(), ['owed', 'part'], true))->sortBy(fn (Purchase $p) => ($p->due_on ?? $p->bought_on)->toDateString())->values(),
            // One sum may cover several purchases.
            'payments' => SupplierPayment::query()->whereIn('purchase_id', $purchases->pluck('id'))->orderByDesc('paid_on')->orderByDesc('id')->get()->groupBy('uuid'),
        ]);
    }

    public function store(Request $request, Here $here)
    {
        $data = $this->said($request);
        $supplier = $here->purchasing->supplier($data['name'], $data['phone'] ?? null, $data['note'] ?? null);

        return redirect($here->url('suppliers.show', supplier: $supplier))->with('success', $supplier->wasRecentlyCreated ? __('Added.') : __('This supplier was in the list already.'));
    }

    public function update(Request $request, Here $here)
    {
        $supplier = $here->supplier($request->route('supplier'));
        $data = $this->said($request);
        if ($here->owner->suppliers()->where('name_key', Supplier::key($data['name']))->whereKeyNot($supplier->id)->exists()) {
            throw Refused::because('name', __('Another supplier has this name.'));
        }
        $supplier->update($data + ['is_active' => $request->boolean('is_active')]);

        return redirect($here->url('suppliers.show', supplier: $supplier))->with('success', __('Saved.'));
    }

    /** What was owed before the warehouse came into this console. */
    public function owed(Request $request, Here $here)
    {
        $supplier = $here->supplier($request->route('supplier'));
        $data = $request->validate([
            'id' => ['required', 'uuid'], 'owed_amount' => ['required', 'string', 'max:20'],
            'since' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.local_today()->toDateString()], 'due_on' => ['nullable', 'date_format:Y-m-d'], 'note' => ['nullable', 'string', 'max:500'],
        ], [], ['owed_amount' => __('amount'), 'since' => __('day'), 'due_on' => __('day to pay')]);
        $amount = Num::cost(Num::money($data['owed_amount'])) ?? throw Refused::because('owed_amount', __('Write how much is owed.'));
        $here->purchasing->owedFromBefore($here->warehouse, $data['id'], $supplier, $amount, $data['since'], $data['due_on'] ?? null, $data['note'] ?? null);

        return redirect($here->url('suppliers.show', supplier: $supplier))->with('success', __('Entered.'));
    }

    public function pay(Request $request, Here $here)
    {
        $supplier = $here->supplier($request->route('supplier'));
        $data = $request->validate([
            'id' => ['required', 'uuid'], 'amount' => ['nullable', 'string', 'max:20'],
            'paid_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.local_today()->toDateString()], 'method' => ['required', Rule::in(array_keys(SupplierPayment::methods()))], 'note' => ['nullable', 'string', 'max:500'],
            'part' => ['nullable', 'array'], 'part.*' => ['nullable', 'string', 'max:20'],
        ], [], ['paid_on' => __('day')]);
        $back = redirect($here->url('suppliers.show', supplier: $supplier))->with('success', __('The payment is entered.'));
        if (SupplierPayment::query()->where('uuid', strtolower($data['id']))->where('supplier_id', $supplier->id)->exists()) {
            return $back; // the button pressed twice
        }
        $owing = $here->purchases()->owing()->where('supplier_id', $supplier->id)->get()->keyBy('uuid');

        $parts = [];
        foreach (array_filter($data['part'] ?? [], fn ($v) => trim((string) $v) !== '') as $uuid => $typed) {
            $p = $owing[strtolower((string) $uuid)] ?? throw Refused::because('amount', __('One of these purchases was paid or cancelled meanwhile. Look at the page again.'));
            $parts[$p->id] = Num::money($typed) ?? throw Refused::because('amount', __('“:value” is not a number.', ['value' => $typed]));
        }
        $sum = trim((string) ($data['amount'] ?? '')) === '' && $parts ? null : (Num::cost(Num::money($data['amount'] ?? '')) ?? throw Refused::because('amount', __('Write how much was paid.')));
        $add = fn (array $of) => array_reduce($of, fn (BigDecimal $x, BigDecimal $a) => $x->plus($a), BigDecimal::zero());
        if ($parts === []) {
            $owed = $add($owing->map(fn (Purchase $p) => Num::of($p->owed()))->all());
            if ($sum->isGreaterThan($owed)) {
                throw Refused::because('amount', __('Only :owed is owed to :name, so no more than that can be paid.', ['owed' => money_text((string) $owed), 'name' => $supplier->name]));
            }
            $parts = Purchasing::split($sum, $owing->values());
        } elseif ($sum && ! $sum->isEqualTo($all = $add($parts))) {
            throw Refused::because('amount', __('The parts make :all together, not :sum.', ['all' => money_text((string) $all), 'sum' => money_text((string) $sum)]));
        }
        $here->purchasing->pay($supplier, collect([$here->warehouse]), $data['id'], $parts, $data['paid_on'], $data['method'], $data['note'] ?? null);

        return $back;
    }

    public function cancelPayment(Request $request, Here $here)
    {
        $supplier = $here->supplier($request->route('supplier'));
        $uuid = strtolower((string) $request->route('payment'));
        $data = $request->validate(['why' => ['required', 'string', 'max:500']], ['why.required' => __('Say why it is cancelled.')]);
        abort_unless(SupplierPayment::query()->where('uuid', $uuid)->where('supplier_id', $supplier->id)->exists(), 404);
        $here->purchasing->cancelPayment($here->owner->warehousesFor($request->user()), $uuid, $data['why']);

        return redirect($here->url('suppliers.show', supplier: $supplier))->with('success', __('The payment is cancelled, and the sum is owed again.'));
    }

    /** @return Collection<int, array{supplier: Supplier, bought: float, owed: float, overdue: float, last: ?\Carbon\Carbon}> */
    private function rows(Here $here): Collection
    {
        $of = $here->purchases()->standing()->whereNotNull('supplier_id')->get()->groupBy('supplier_id');
        $sum = fn (Collection $some) => $some->sum(fn (Purchase $p) => (float) $p->owed());

        return $here->owner->suppliers()->orderBy('name')->get()->map(function (Supplier $s) use ($of, $sum) {
            $mine = $of[$s->id] ?? collect();
            $goods = $mine->where('kind', Purchase::GOODS);

            return ['supplier' => $s, 'bought' => $goods->sum(fn (Purchase $p) => (float) $p->total), 'owed' => $sum($mine), 'overdue' => $sum($mine->filter->isOverdue()), 'last' => $goods->max('bought_on')];
        })->sortByDesc('owed')->values();
    }

    /** @return array{name: string, phone?: ?string, note?: ?string} */
    private function said(Request $request): array
    {
        return $request->validate(['name' => ['required', 'string', 'max:191'], 'phone' => ['nullable', 'string', 'max:40'], 'note' => ['nullable', 'string', 'max:500']]);
    }
}
