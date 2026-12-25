{{--
    The console as an app (PWA), as PosInnova does it: the manifest of this
    body (its name, colour and crest as the icon) and the phone tags.

    The body: the one whose address this is; else $pwaBody (a body's sign-in
    page on the main address); else the signed-in person's. On the main address,
    a body with its own address ready installs there (another site to the
    phone: its own app), so "Install the app" leads to it.
--}}
@php
    $pwaHost = \App\Support\BodyHost::body(request());
    $pwaBody = $pwaHost ?? ($pwaBody ?? null) ?? (auth()->check() ? \App\Support\BodyContext::chromeBody() : null);
    $pwaOwn = ! $pwaHost && $pwaBody ? \App\Support\BodyHost::ownUrl($pwaBody) : null;
    $pwaHome = $pwaOwn ? \App\Support\BodyHost::loginUrl($pwaBody).'?install=1' : null;
    $pwaKey = $pwaBody ? ($pwaBody->subdomain ?: $pwaBody->slug) : \App\Http\Controllers\PwaController::CONSOLE;
    // $pwaBar: the sign-in page's own panel colour, so the phone's bar continues it.
    $pwaColour = ($pwaBar ?? null) ?? $pwaBody?->accent() ?? config('platform.accent', '#1f3a5f');
    $pwaTitle = $pwaBody?->name ?? console_name();
@endphp
<link rel="manifest" href="{{ route('pwa.manifest') }}{{ $pwaBody && ! $pwaHost && ! $pwaHome ? '?b='.urlencode($pwaKey) : '' }}">
@if ($pwaHome)<meta name="etp-app-home" content="{{ $pwaHome }}">@endif
<meta name="theme-color" content="{{ $pwaColour }}">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="default">
<meta name="apple-mobile-web-app-title" content="{{ $pwaTitle }}">
<link rel="icon" type="image/png" sizes="192x192" href="{{ route('pwa.icon', [$pwaKey, 192]) }}">
<link rel="apple-touch-icon" href="{{ route('pwa.icon', [$pwaKey, 180]) }}">
