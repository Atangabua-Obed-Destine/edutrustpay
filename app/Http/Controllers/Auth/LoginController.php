<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Body;
use App\Support\BodyContext;
use App\Support\BodyHost;
use App\Support\LoginLook;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * Session login for the console.
 *
 * Hand-rolled rather than Breeze, matching edutrustshsm: the brief specifies a
 * custom RBAC and no scaffolding, and an auth flow that everyone can read in one
 * file is worth more here than one nobody has looked at.
 */
class LoginController extends Controller
{
    public function show(Request $request, \App\Services\PlatformInstaller $installer)
    {
        // Nobody can sign in yet: the console still has to create its first account.
        if (! $installer->isInstalled()) {
            return redirect()->route('install.show');
        }

        // On a body's own address, its own page; on the main address, the platform's.
        return $this->page(BodyHost::body($request));
    }

    /**
     * A body's sign-in page on the main address: /b/{name}. Once the body's
     * own address is ready, people are sent there instead, so that is the
     * one they keep.
     */
    public function showBody(Request $request, \App\Services\PlatformInstaller $installer, string $name)
    {
        if (! $installer->isInstalled()) {
            return redirect()->route('install.show');
        }

        $host = BodyHost::body($request);
        $body = BodyHost::byName($name);

        // Another body's page is never shown on a body's own address.
        if (! $body || ($host && $host->id !== $body->id)) {
            return redirect()->route('login');
        }

        if (! $host && ($own = BodyHost::ownUrl($body))) {
            return redirect()->away($own.'/login');
        }

        return $this->page($body, $host ? null : ($body->subdomain ?: $body->slug));
    }

    private function page(?Body $body, ?string $name = null)
    {
        return view('auth.login', ['look' => LoginLook::for($body), 'bodyName' => $name, 'pwaBody' => $body]);
    }

    public function store(Request $request)
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required'],
        ]);

        // On a body's page, only that body's people (its own and those of the
        // bodies within it) can sign in; the superadmin signs in on the main page.
        $body = BodyHost::body($request) ?? ($request->filled('b') ? BodyHost::byName((string) $request->input('b')) : null);
        $belongs = fn ($user) => ! $body || (! $user->isSuperAdmin() && $user->body_id && in_array((int) $user->body_id, $body->subtreeIds(), true));

        if (! Auth::attemptWhen($credentials, $belongs, $request->boolean('remember'))) {
            // One message for a wrong password and an unknown address alike:
            // saying which is which tells an attacker who has an account here.
            throw ValidationException::withMessages([
                'email' => __('Those credentials do not match our records.'),
            ]);
        }

        if (! $request->user()->is_active) {
            Auth::logout();

            throw ValidationException::withMessages([
                'email' => __('This account is not active. Ask your body administrator.'),
            ]);
        }

        $request->session()->regenerate();

        // The body context is per-request and memoized; a stale memo from before
        // login would scope this session to the wrong body.
        BodyContext::flush();

        $request->user()->forceFill(['last_login_at' => now()])->saveQuietly();

        AuditLog::log('auth.login', \App\Models\User::class, $request->user()->id, null, $body ? ['body_page' => $body->id, 'host' => $request->getHost()] : null);

        // Signing out leads back to the page they signed in on.
        if ($body && ! BodyHost::body($request)) {
            $request->session()->put('login_page', $body->subdomain ?: $body->slug);
        }

        return redirect()->intended($request->user()->isSuperAdmin() ? route('admin.dashboard') : route('body.dashboard'));
    }

    public function destroy(Request $request)
    {
        AuditLog::log('auth.logout', \App\Models\User::class, $request->user()?->id);

        $page = $request->session()->get('login_page');

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        BodyContext::flush();

        return $page ? redirect()->route('login.body', $page) : redirect()->route('login');
    }
}
