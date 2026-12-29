<?php

namespace App\Http\Middleware;

use App\Models\Institution;
use App\Services\Warehouse\Owner;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * An owner's warehouse is an institution that never reports: it has no month,
 * no daybook, no budget sheet, no key and nothing to set up but its name. Every
 * page about one institution, those written later included, turns it away here;
 * who may open its own pages is taken there.
 *
 * Its card (institutions.show) says for itself what it is, behind the
 * permission of that page.
 */
class KeepWarehouseApart
{
    private const CARDS = ['body.institutions.show', 'admin.institutions.show'];

    public function handle(Request $request, Closure $next): Response
    {
        $place = $request->route('institution');

        if (! $place instanceof Institution || ! $place->isWarehouse() || ! $request->user() || $request->routeIs(self::CARDS)) {
            return $next($request);
        }

        if ($request->isMethod('GET') && Owner::current()?->warehousesFor($request->user())->contains('id', $place->id)) {
            return redirect()->route($request->routeIs('body.manage.*') ? 'body.warehouse.settings' : 'body.warehouse.home', $place);
        }

        abort(404);
    }
}
