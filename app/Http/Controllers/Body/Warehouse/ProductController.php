<?php

namespace App\Http\Controllers\Body\Warehouse;

use App\Http\Controllers\Controller;
use App\Models\Institution;
use App\Models\WarehouseProduct;
use App\Services\Warehouse\Here;
use App\Services\Warehouse\Ledger;
use App\Services\Warehouse\Num;
use App\Services\Warehouse\Refused;
use App\Support\Excel\Workbook;
use App\Support\TypedLines;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/** The product list of the owner, what this warehouse holds of each, and how the branches stand for it. */
class ProductController extends Controller
{
    private const PER_PAGE = 100;

    public function index(Request $request, Here $here)
    {
        [$show, $q] = self::asked($request);
        $all = $this->rows($here, $show, $q);
        $page = max(1, (int) $request->query('page', 1));

        return view('body.warehouse.products', [
            'rows' => new LengthAwarePaginator($all->forPage($page, self::PER_PAGE)->values(), $all->count(), self::PER_PAGE, $page, ['path' => $request->url(), 'query' => $request->except('page')]),
            'show' => $show, 'q' => $q,
            'branches' => $here->owner->branches(),
            'value' => $here->costs() ? $all->sum(fn ($r) => (float) $r['value']) : null,
            'any' => $here->owner->hasProducts(),
            'toSettle' => $here->may('products') ? count($here->catalogue->proposals()) + $here->owner->matches()->whereNotNull('doubt')->count() : 0,
        ]);
    }

    public function export(Request $request, Here $here)
    {
        [$show, $q] = self::asked($request);
        $rows = $this->rows($here, $show, $q);
        $costs = $here->costs();
        $branches = $here->owner->branches();
        $title = __('Products and stock');

        $book = new Workbook($title.' · '.$here->name(), $title);
        $book->about($title, __('What :warehouse holds of each product, by its books, and how the branches stand for it.', ['warehouse' => $here->name()]),
            [__('Warehouse') => $here->warehouse->name, __('Search') => $q, __('Products') => count_text($rows->count())],
            array_values(array_filter([
                __('The branches\' figures come from the last stock list each of them sent. An empty cell: nobody has said which of its products this one is.'),
                $costs ? __('One costs: the average of what is held. Amounts in FCFA.') : null,
            ])), [$title => __('One line per product')]);

        $s = $book->sheet($title);
        $s->widths([16, 38, 20, 12, 12, 12, ...($costs ? [14, 16] : []), 14, ...array_fill(0, 2 * $branches->count(), 14)]);
        $s->heading($title.' · '.$here->name(), local_time(now()), 9);
        $heads = [__('Code'), __('Product'), __('Category'), __('Unit'), __('Held'), __('Alert level'), ...($costs ? [__('One costs'), __('Value')] : []), __('Selling price')];
        foreach ($branches as $b) {
            array_push($heads, __(':branch: held', ['branch' => $here->owner->shortName($b)]), __(':branch: sold in 30 days', ['branch' => $here->owner->shortName($b)]));
        }
        $s->header($heads, 45);
        foreach ($rows as $r) {
            $p = $r['product'];
            $cells = [$p->sku, $p->name, $p->category, $p->unit, Workbook::num($r['qty']), Workbook::num($p->alert), ...($costs ? [Workbook::num($r['cost']), Workbook::num($r['value'])] : []), Workbook::num($p->price)];
            foreach ($branches as $b) {
                $at = $here->needs->of($b)[$p->id] ?? null;
                array_push($cells, Workbook::num($at['held'] ?? null), Workbook::num($at['sold'] ?? null));
            }
            $s->row($cells);
        }
        if ($costs) {
            $s->row([__('Total'), null, null, null, null, null, null, Workbook::num($rows->sum(fn ($r) => (float) $r['value']))], 'total');
        }
        $s->printSetup();

        return $book->download(Workbook::filename($title, $here->name(), local_today()->toDateString()));
    }

    public function show(Request $request, Here $here)
    {
        $p = $here->product($request->route('product'));

        return view('body.warehouse.product', [
            'product' => $p,
            'row' => $row = $here->stock()->where('warehouse_product_id', $p->id)->first(),
            'cost' => $row && $here->costs() ? Ledger::unitCost($row) : null,
            'matches' => $here->owner->matches()->where('warehouse_product_id', $p->id)->get()->keyBy('institution_id'),
            'entries' => $here->entries()->where('warehouse_product_id', $p->id)->with(['product', 'move.from', 'move.to', 'purchaseLine.purchase', 'stockCount'])->orderByDesc('id')->paginate(50),
        ]);
    }

    public function create(Request $request, Here $here)
    {
        $for = old('for', $request->query('for'));

        return view('body.warehouse.product-form', ['product' => new WarehouseProduct] + ($for ? ['for' => $here->move($for)] : []) + $this->hints($here));
    }

    public function store(Request $request, Here $here)
    {
        $product = $here->catalogue->add($this->said($request));
        if ($request->expectsJson()) {
            return response()->json(['product' => $here->forms->product($product)], 201);
        }

        // Added while receiving goods: back to them, where what was typed is kept.
        if ($request->filled('for')) {
            return redirect($here->url('moves.show', move: $here->move($request->input('for'))))
                ->with('success', __(':name is in the list now. Say below that it is this one.', ['name' => $product->name]));
        }

        return redirect($request->boolean('another') ? $here->url('products.create') : $here->url('products.show', product: $product))
            ->with('success', __(':name was added to the list, with the code :code.', ['name' => $product->name, 'code' => $product->sku]));
    }

    public function edit(Request $request, Here $here)
    {
        return view('body.warehouse.product-form', ['product' => $here->product($request->route('product'))] + $this->hints($here));
    }

    public function update(Request $request, Here $here)
    {
        $p = $here->product($request->route('product'));
        $here->catalogue->update($p, $this->said($request, true) + ['is_active' => $request->boolean('is_active')]);

        return redirect($here->url('products.show', product: $p))->with('success', __('Saved.'));
    }

    /** The products of the list that a name could be: asked while somebody types a new one. */
    public function nearest(Request $request, Here $here)
    {
        $name = is_string($request->query('name')) ? mb_substr(trim($request->query('name')), 0, 200) : '';

        return response()->json(['products' => $name === '' ? [] : array_map(fn ($n) => ['id' => $n['product']->uuid, 'sku' => $n['product']->sku, 'name' => $n['product']->name], $here->catalogue->nearest($name))]);
    }

    /** A branch's products brought into the list. */
    public function import(Request $request, Here $here)
    {
        $branches = $here->owner->branches()->filter(fn (Institution $b) => $here->owner->list($b) !== null)->values();
        $branch = $branches->firstWhere('uuid', $request->query('branch')) ?? $branches->first();

        return view('body.warehouse.import', [
            'branches' => $branches, 'branch' => $branch,
            'suggestions' => $branch ? $here->catalogue->suggestions($branch) : ['sure' => [], 'maybe' => []],
        ]);
    }

    public function saveImport(Request $request, Here $here)
    {
        $branch = self::branch($request, $here);
        $done = $here->catalogue->import($branch, self::chosen($request, $here));

        return redirect($here->url('products'))->with('success', trans_choice('{0}No product was added|{1}1 product was added|[2,*]:count products were added', $done['added'])
            .($done['matched'] ? ', '.trans_choice('{1}1 was in the list already and is matched now|[2,*]:count were in the list already and are matched now', $done['matched']) : '').'.');
    }

    /** The branch a form names, one of the owner's. */
    public static function branch(Request $request, Here $here): Institution
    {
        $said = $request->input('branch');

        return (is_string($said) ? $here->owner->branch($said) : null) ?? abort(404);
    }

    /**
     * Which product each chosen code of a branch is: [{sku, as}], where `as` is
     * a product's number or its code, or "new".
     *
     * @return array<string, ?WarehouseProduct>
     */
    public static function chosen(Request $request, Here $here): array
    {
        $lines = TypedLines::read($request, 5000);
        $as = array_unique(array_filter(array_map(fn ($l) => is_string($l['as'] ?? null) ? strtolower($l['as']) : '', $lines), fn ($v) => $v !== '' && $v !== 'new'));
        $products = collect(array_chunk($as, 400))->flatMap(fn ($some) => $here->owner->products()->where(fn ($q) => $q->whereIn('uuid', $some)->orWhereIn('sku_key', $some))->get());
        $by = $products->keyBy('uuid')->union($products->keyBy('sku_key'));
        $out = [];
        foreach ($lines as $l) {
            $sku = $l['sku'] ?? null;
            if (! is_string($sku) || $sku === '') {
                continue;
            }
            $said = strtolower((string) ($l['as'] ?? ''));
            $out[$sku] = $said === 'new' ? null : ($by[$said] ?? throw Refused::because('lines', __('“:code” is no code of the warehouse\'s list.', ['code' => mb_substr((string) ($l['as'] ?? ''), 0, 60)])));
        }

        return $out;
    }

    /** @return array{0: string, 1: string} */
    private static function asked(Request $request): array
    {
        $show = $request->query('show');
        $q = $request->query('q');

        return [in_array($show, ['held', 'low', 'off'], true) ? $show : 'all', is_string($q) ? mb_substr(trim($q), 0, 100) : ''];
    }

    /** @return Collection<int, array{product: WarehouseProduct, qty: string, value: ?string, cost: ?string, low: bool}> */
    private function rows(Here $here, string $show, string $q): Collection
    {
        $stock = $here->stock()->get()->keyBy('warehouse_product_id');
        $held = $stock->filter(fn ($s) => (float) $s->qty > 0)->keys();
        $words = array_filter(explode(' ', Str::lower(Str::ascii($q))));

        // A product no longer used that is still held is shown with the others: it is on the shelf.
        return $here->owner->products()->when($show === 'off', fn ($p) => $p->where('is_active', false), fn ($p) => $p->where(fn ($x) => $x->where('is_active', true)->orWhereIn('id', $held)))
            ->orderBy('name')->orderBy('id')->get()
            ->map(function (WarehouseProduct $p) use ($stock, $here) {
                $row = $stock[$p->id] ?? null;
                $qty = Num::q($row?->qty);
                $cost = $row && $here->costs() ? Ledger::unitCost($row) : null;

                return ['product' => $p, 'qty' => $qty, 'value' => $here->costs() ? Num::m($row?->value) : null, 'cost' => $cost ? (string) $cost : null,
                    'low' => $p->is_active && (float) $p->alert > 0 && Num::of($qty)->isLessThanOrEqualTo($p->alert)];
            })
            ->filter(fn ($r) => ($show !== 'held' || $r['qty'] !== '0') && ($show !== 'low' || $r['low']))
            ->filter(function ($r) use ($words) {
                $text = Str::lower(Str::ascii($r['product']->name.' '.$r['product']->sku.' '.$r['product']->category));

                return ! array_filter($words, fn ($w) => ! str_contains($text, $w));
            })->values();
    }

    /** @return array<string, mixed> */
    private function said(Request $request, bool $changing = false): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:200'],
            'sku' => [$changing ? 'required' : 'nullable', 'string', 'max:60', 'regex:/^[A-Za-z0-9._-]+$/'],
            'category' => ['nullable', 'string', 'max:100'],
            'unit' => ['nullable', 'string', 'max:60'],
            'price' => ['nullable', 'string', 'max:20'],
            'alert' => ['nullable', 'string', 'max:20'],
        ], ['sku.regex' => __('A code has letters without accents, digits, dots, hyphens and underscores only.')], ['sku' => __('code'), 'price' => __('selling price'), 'alert' => __('alert level')]);
        $out = ['name' => Str::squish($data['name']), 'category' => $data['category'] ?? null, 'unit' => $data['unit'] ?? null] + (isset($data['sku']) ? ['sku' => $data['sku']] : []);
        foreach (['price' => 2, 'alert' => 3] as $field => $decimals) {
            $typed = trim((string) ($data[$field] ?? ''));
            $n = $typed === '' ? null : (Num::typed($typed, $decimals) ?? throw Refused::because($field, __('“:value” is not a number.', ['value' => $typed])));
            $out[$field] = $n ? (string) $n : null;
        }

        return $out;
    }

    /** What the others are called: for the boxes to offer. */
    private function hints(Here $here): array
    {
        $of = fn (string $column) => $here->owner->products()->whereNotNull($column)->distinct()->orderBy($column)->limit(200)->pluck($column);

        return ['categories' => $of('category'), 'units' => $of('unit')];
    }
}
