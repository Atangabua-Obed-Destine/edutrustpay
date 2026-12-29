<?php

namespace App\Http\Middleware;

use App\Services\Warehouse\Here;
use App\Services\Warehouse\Owner;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\View;
use Symfony\Component\HttpFoundation\Response;

/** The one place where {warehouse} becomes a warehouse: the owner's, and one this person may open; else there is no such page. */
class OpenWarehouse
{
    public function handle(Request $request, Closure $next): Response
    {
        $owner = Owner::current();
        $warehouse = $owner?->warehousesFor($request->user())->firstWhere('uuid', strtolower((string) $request->route('warehouse')));
        abort_unless($warehouse !== null, 404);

        $here = new Here($owner, $warehouse, $request->user());
        app()->instance(Here::class, $here);
        View::share('here', $here);
        $request->route()->setParameter('warehouse', $warehouse);

        return $next($request);
    }
}
