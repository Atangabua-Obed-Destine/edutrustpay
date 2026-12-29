<?php

namespace App\Http\Controllers\Body\Warehouse;

use App\Http\Controllers\Controller;
use App\Models\Purchase;
use App\Models\SupplierPayment;
use App\Services\Warehouse\Here;
use App\Services\Warehouse\Num;
use App\Services\Warehouse\Refused;
use App\Support\Excel\Workbook;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** What the warehouse buys: entered, looked up, put right when it was typed wrong, or cancelled. */
class PurchaseController extends Controller
{
    private const MAX = 200;

    public function index(Request $request, Here $here)
    {
        $list = $this->list($request, $here);

        return view('body.warehouse.purchases', [
            'purchases' => (clone $list)->with(['supplier', 'lines.product'])->paginate(50)->withQueryString(),
            'suppliers' => $here->owner->suppliers()->orderBy('name')->get(['uuid', 'name']),
            'asked' => array_filter($request->only(['supplier', 'state', 'q']), 'is_string'),
            'owed' => $here->costs() ? $list->owing()->get()->sum(fn (Purchase $p) => (float) $p->owed()) : null,
        ]);
    }

    public function export(Request $request, Here $here)
    {
        $purchases = $this->list($request, $here)->with(['supplier', 'lines.product'])->get();
        $title = __('Purchases');
        $goods = __('Products bought');
        $book = new Workbook($title.' · '.$here->name(), $title);
        $book->about($title, __('What :warehouse bought, what was paid for it and what is still owed.', ['warehouse' => $here->name()]),
            [__('Warehouse') => $here->warehouse->name, $title => count_text($purchases->count())],
            [__('Amounts in FCFA. A cancelled purchase is listed and is in no total.')],
            [$title => __('One line per purchase'), $goods => __('One line per product of each purchase')]);

        $s = $book->sheet($title);
        $s->widths([14, 32, 18, 14, 16, 16, 16, 14, 30]);
        $s->heading($title.' · '.$here->name(), local_time(now()), 9);
        $s->header([__('Bought on'), __('Supplier'), __('Invoice'), __('To pay before'), __('Total'), __('Paid'), __('Owed'), __('State'), __('Note')]);
        foreach ($purchases as $p) {
            $s->row([$p->bought_on->format('Y-m-d'), $p->supplier?->name ?? __('paid on the spot'), $p->invoice, $p->due_on?->format('Y-m-d'), Workbook::num($p->total), Workbook::num($p->paid), Workbook::num($p->owed()), $p->statusWords(), $p->note]);
        }
        $standing = $purchases->whereNull('cancelled_at');
        $sum = fn (\Closure $of) => Workbook::num($standing->sum($of));
        $s->row([__('Total'), null, null, null, $sum(fn ($p) => (float) $p->total), $sum(fn ($p) => (float) $p->paid), $sum(fn ($p) => (float) $p->owed())], 'total');
        $s->printSetup();

        $s = $book->sheet($goods);
        $s->widths([14, 32, 16, 38, 12, 12, 14, 16]);
        $s->heading($goods, $here->name(), 8);
        $s->header([__('Bought on'), __('Supplier'), __('Code'), __('Product'), __('Quantity'), __('Unit'), __('One cost'), __('Total')]);
        foreach ($standing as $p) {
            foreach ($p->lines as $l) {
                $s->row([$p->bought_on->format('Y-m-d'), $p->supplier?->name, $l->product->sku, $l->product->name, Workbook::num($l->qty), $l->product->unit, Workbook::num($l->unit_cost), Workbook::num($l->total)]);
            }
        }
        $s->printSetup();

        return $book->download(Workbook::filename($title, $here->name(), local_today()->toDateString()));
    }

    public function create(Request $request, Here $here)
    {
        return view('body.warehouse.purchase-form', [
            'id' => old('id', (string) Str::uuid()), 'goods' => $here->forms->toBuy(), 'max' => self::MAX,
            'suppliers' => $here->owner->suppliers()->where('is_active', true)->orderBy('name')->pluck('name'),
            'supplier' => is_string($request->query('supplier')) ? $here->owner->suppliers()->where('uuid', $request->query('supplier'))->value('name') : null,
        ]);
    }

    public function store(Request $request, Here $here)
    {
        $data = $request->validate([
            'id' => ['required', 'uuid'],
            'supplier' => ['nullable', 'string', 'max:191'],
            'bought_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.local_today()->toDateString(), 'after:2000-01-01'],
            'invoice' => ['nullable', 'string', 'max:100'],
            'due_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:bought_on'],
            'note' => ['nullable', 'string', 'max:500'],
            'paying' => ['required', Rule::in(['nothing', 'all', 'part'])],
            'paid' => ['nullable', 'string', 'max:20'],
            'method' => ['nullable', Rule::in(array_keys(SupplierPayment::methods()))],
            'paid_by' => ['nullable', 'string', 'max:191'],
        ], ['bought_on.before_or_equal' => __('A purchase cannot be of a day to come.')], ['bought_on' => __('day of the purchase'), 'due_on' => __('day to pay')]);

        $lines = $here->forms->read($request, self::MAX, ['qty' => 'qty', 'cost' => 'cost']);
        $total = array_reduce($lines, fn (BigDecimal $sum, array $l) => $sum->plus(Num::cents($l['cost']->multipliedBy($l['qty']))), BigDecimal::zero());
        $paid = match ($data['paying']) {
            'all' => $total,
            'part' => Num::cost(Num::money(trim((string) ($data['paid'] ?? '')))) ?? throw Refused::because('paid', __('Write how much was paid.')),
            default => BigDecimal::zero(),
        };
        $name = trim((string) ($data['supplier'] ?? ''));
        if ($name === '' && ! $paid->isEqualTo($total)) {
            throw Refused::because('supplier', __('Say who the supplier is, or that everything was paid: something is still owed.'));
        }
        $purchase = $here->purchasing->buy($here->warehouse, ['uuid' => $data['id'], 'supplier' => $name === '' ? null : $here->purchasing->supplier($name)] + $data, $lines,
            $paid->isGreaterThan(0) ? ['amount' => $paid, 'method' => $data['method'] ?? 'cash', 'paid_by' => $data['paid_by'] ?? null] : null);

        return redirect($here->url('purchases.show', purchase: $purchase))->with('saved_form', $data['id'])->with('success', __('Entered. The goods are in the stock.'));
    }

    public function show(Request $request, Here $here)
    {
        $p = $here->purchase($request->route('purchase'))->load(['supplier', 'lines.product', 'payments']);

        return view('body.warehouse.purchase', ['purchase' => $p, 'mayCorrect' => $here->may('purchase') && $here->costs() && ! $p->cancelled_at]);
    }

    public function correct(Request $request, Here $here)
    {
        $p = $here->purchase($request->route('purchase'));
        $line = $p->lines()->whereKey((int) $request->route('line'))->firstOrFail();
        $data = $request->validate(['id' => ['required', 'uuid'], 'qty' => ['required', 'string', 'max:20'], 'unit_cost' => ['required', 'string', 'max:20'], 'why' => ['nullable', 'string', 'max:500']], [], ['qty' => __('quantity'), 'unit_cost' => __('cost')]);
        $wrong = fn (string $v) => __('“:value” is not a number.', ['value' => $v]);
        $qty = Num::typed($data['qty'], 3) ?? throw Refused::because('qty', $wrong($data['qty']));
        $cost = Num::cost(Num::money($data['unit_cost'])) ?? throw Refused::because('unit_cost', $wrong($data['unit_cost']));
        $away = $here->purchasing->correct($line, $data['id'], $qty, $cost, $data['why'] ?? null);

        return redirect($here->url('purchases.show', purchase: $p))->with('success', __('Corrected.')
            .($away->isZero() ? '' : ' '.__(':amount FCFA of the difference left with goods already sent: it stays with them.', ['amount' => money_text((string) $away->abs())])));
    }

    public function cancel(Request $request, Here $here)
    {
        $p = $here->purchase($request->route('purchase'));
        $data = $request->validate(['why' => ['required', 'string', 'max:500']], ['why.required' => __('Say why it is cancelled.')]);
        $here->purchasing->cancel($p, $data['why']);

        return redirect($here->url('purchases.show', purchase: $p))->with('success', __('Cancelled. Its goods left the stock, and nothing is owed for it.'));
    }

    /** @return Builder<Purchase> as asked for in the address */
    private function list(Request $request, Here $here): Builder
    {
        $text = fn (string $k) => is_string($request->query($k)) ? trim($request->query($k)) : '';
        $like = '%'.addcslashes($text('q'), '%_\\').'%';

        return $here->purchases()->bought()
            ->when($text('supplier') !== '', fn ($p) => $p->whereIn('supplier_id', $here->owner->suppliers()->where('uuid', $text('supplier'))->select('id')))
            ->when(in_array($text('state'), ['owed', 'late'], true), fn ($p) => $p->owing())
            ->when($text('state') === 'late', fn ($p) => $p->whereDate('due_on', '<', local_today()->toDateString()))
            ->when($text('state') === 'cancelled', fn ($p) => $p->whereNotNull('cancelled_at'))
            ->when($text('q') !== '', fn ($p) => $p->where(fn ($x) => $x->where('invoice', 'like', $like)->orWhere('note', 'like', $like)
                ->orWhereHas('lines.product', fn ($y) => $y->where('name', 'like', $like)->orWhere('sku', 'like', $like))))
            ->orderByDesc('bought_on')->orderByDesc('id');
    }
}
