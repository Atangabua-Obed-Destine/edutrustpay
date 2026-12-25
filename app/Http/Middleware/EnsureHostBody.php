<?php

namespace App\Http\Middleware;

use App\Models\AuditLog;
use App\Support\BodyContext;
use App\Support\BodyHost;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * On a body's own address, only that body's people are signed in.
 *
 * Sign-in there already refuses anyone else, and each address keeps its own
 * session cookie, so this should never fire. It is here so that a session
 * that somehow arrives on the wrong address (a cookie set for a parent
 * domain, say) is ended rather than shown another body's console. The
 * superadmin works on the main address only.
 */
class EnsureHostBody
{
    public function handle(Request $request, Closure $next): Response
    {
        $body = BodyHost::body($request);
        $user = $request->user();

        if (! $body || ! $user) {
            return $next($request);
        }

        $belongs = ! $user->isSuperAdmin()
            && $user->body_id
            && in_array((int) $user->body_id, $body->subtreeIds(), true);

        if ($belongs) {
            return $next($request);
        }

        AuditLog::log('auth.wrong_address', \App\Models\User::class, $user->id, null, ['host' => $request->getHost()]);

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        BodyContext::flush();

        return redirect()->route('login')->withErrors(['email' => __('This sign-in page is for :body. Sign in here with an account of theirs.', ['body' => $body->name])]);
    }
}
