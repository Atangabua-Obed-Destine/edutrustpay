<?php

namespace App\Http\Controllers\Body;

use App\Http\Controllers\Controller;
use App\Services\BusinessService;
use App\Support\BodyContext;
use App\Support\Sector;
use Illuminate\Http\Request;

/**
 * A business body's console: one owner following his branches (contract 1.11),
 * and the warehouse that sends goods to them (1.12).
 *
 *   home    (the Overview) today, branch by branch, side by side
 *   sales   the days and months in charts, ready to present
 *   stock   every product across the branches, with what to do
 *   moves   goods asked for and sent between branches
 *   checks  what to look into
 */
class BusinessController extends Controller
{
    public function __construct(private BusinessService $shops)
    {
    }

    public function home(Request $request)
    {
        $money = $request->user()->can('finance.view');
        $today = $this->shops->today();
        $stock = $this->shops->stock($money);
        $checks = $this->shops->checks(7, $money);

        return view('body.business.home', [
            'today' => $today,
            'advice' => array_slice($stock['advice'], 0, 5),
            'adviceCount' => count($stock['advice']),
            'stockValue' => $stock['value'],
            'warehouses' => $this->shops->warehouseCards($stock, $money),
            'road' => $stock['road'],
            'places' => $this->shops->places()->count(),
            'checks' => array_slice($checks, 0, 6),
            'checkCount' => count($checks),
            'unseen' => $checks ? [] : $this->shops->unseen(7),
            'moves' => $this->shops->moves(7),
        ]);
    }

    public function sales(Request $request)
    {
        $this->business();
        $span = in_array((int) $request->query('days'), [7, 30, 90, 180, 365], true) ? (int) $request->query('days') : 30;

        return view('body.business.sales', ['span' => $span, 'data' => $this->shops->sales($span), 'shops' => $this->shops->shops()]);
    }

    public function stock(Request $request)
    {
        $this->business();
        $stock = $this->shops->stock($request->user()->can('finance.view'));
        $q = trim((string) $request->query('q'));
        $rows = $stock['rows'];
        if ($q !== '') {
            $rows = array_values(array_filter($rows, fn ($r) => stripos($r['name'].' '.$r['sku'].' '.$r['category'], $q) !== false));
        }

        return view('body.business.stock', [
            // The branches, then the warehouses: a column each.
            'shops' => $this->shops->places(),
            'mayOrder' => $this->shops->mayOrder($request->user()),
            'rows' => $rows,
            'stock' => $stock,
            'q' => $q,
            'body' => BodyContext::currentBody(),
        ]);
    }

    public function moves(Request $request)
    {
        $this->business();

        return view('body.business.moves', [
            'moves' => $this->shops->moves(30),
            'service' => $this->shops,
            'heard' => $this->shops->heardPlaces()->count(),
            'places' => $this->shops->places()->count(),
            'warehouses' => $this->shops->warehouses()->count(),
            'mayOrder' => $this->shops->mayOrder($request->user()),
        ]);
    }

    public function checks(Request $request)
    {
        $this->business();

        $money = $request->user()->can('finance.view');
        // One place alone, from its own page.
        $only = $request->filled('branch') ? $this->shops->places()->firstWhere('uuid', $request->query('branch')) : null;

        return view('body.business.checks', [
            'checks' => $checks = $only ? $this->shops->checksOf($only, 30, $money) : $this->shops->checks(30, $money),
            'shops' => $this->shops->places(),
            'only' => $only ? $this->shops->shortName($only) : null,
            'unseen' => $checks ? [] : $this->shops->unseen(30, $only),
        ]);
    }

    public function shareStock(Request $request)
    {
        $this->business();
        $body = BodyContext::currentBody();
        $body->update(['share_stock' => $request->boolean('share')]);

        $warehouse = $this->shops->warehouses()->isNotEmpty();

        return back()->with('success', $body->share_stock
            ? __('The branches can see each other\'s stock again.').($warehouse ? ' '.__('The warehouse can read again what each branch holds and sells.') : '')
            : __('The branches no longer see each other\'s stock.').($warehouse ? ' '.__('The warehouse no longer reads what they hold and sell either.') : ''));
    }

    private function business(): void
    {
        abort_unless(Sector::isBusiness(), 404);
    }
}
