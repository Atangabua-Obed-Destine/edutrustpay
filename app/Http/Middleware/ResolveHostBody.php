<?php

namespace App\Http\Middleware;

use App\Support\BodyHost;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sends each address where it belongs, before anything else runs:
 *
 *   - a sub-address nobody has (or of a body switched off) goes to the main address;
 *   - www. in front of a body's own domain is dropped;
 *   - a body's sub-address, once its own domain is ready, moves to the domain;
 *   - a host that is neither the console's nor any body's is refused, so no
 *     page or link is ever built on a name the console does not answer for.
 *
 * Off (and does nothing) while bodies have no addresses of their own.
 */
class ResolveHostBody
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! BodyHost::enabled()) {
            return $next($request);
        }

        $host = strtolower($request->getHost());
        $body = BodyHost::body($request);
        $main = rtrim((string) config('app.url'), '/');

        if (BodyHost::labelOf($host) !== null) {
            if (! $body) {
                return redirect()->away($main.'/');
            }

            $own = BodyHost::ownUrl($body);
            if ($request->isMethod('GET') && $own && $body->custom_domain && $own === 'https://'.$body->custom_domain) {
                return redirect()->away($own.$request->getRequestUri(), 301);
            }

            return $next($request);
        }

        if (BodyHost::isPlatformHost($host)) {
            return $next($request);
        }

        if (! $body) {
            abort(404);
        }

        if (str_starts_with($host, 'www.') && $request->isMethod('GET')) {
            return redirect()->away('https://'.$body->custom_domain.$request->getRequestUri(), 301);
        }

        return $next($request);
    }
}
