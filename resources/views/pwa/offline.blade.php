<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ __('No connection') }} — {{ console_name() }}</title>
    {{-- Kept by the service worker and shown with no connection: everything is inline, nothing else is loaded. --}}
    <style>
        html, body { height: 100%; margin: 0; }
        body { display: flex; align-items: center; justify-content: center; background: #f4f6f9; color: #101828;
               font: 15px/1.5 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; padding: 24px; box-sizing: border-box; }
        .box { max-width: 420px; text-align: center; }
        .icon { width: 64px; height: 64px; margin: 0 auto 18px; border-radius: 18px; background: #fef3f2; color: #b42318;
                display: flex; align-items: center; justify-content: center; }
        h1 { font-size: 22px; margin: 0 0 8px; }
        p { color: #475467; margin: 0 0 22px; }
        button { border: 0; border-radius: 12px; background: #1f3a5f; color: #fff; font: inherit; font-weight: 600; padding: 12px 22px; cursor: pointer; }
        small { display: block; margin-top: 18px; color: #667085; font-size: 12px; }
    </style>
</head>
<body>
    <div class="box">
        <div class="icon" aria-hidden="true">
            <svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 18h.01"/><path d="M9.17 15.17a4 4 0 0 1 5.66 0"/><path d="M6.34 12.34a8 8 0 0 1 4.2-2.2"/><path d="M3.51 9.51a12 12 0 0 1 3.83-2.56"/><path d="M3 3l18 18"/></svg>
        </div>
        <h1>{{ __('No connection') }}</h1>
        <p>{{ __('This device is not connected to the internet, so the console cannot be reached. Nothing is lost: the reports wait on the server. Try again once the connection is back.') }}</p>
        <button type="button" onclick="location.reload()">{{ __('Try again') }}</button>
        <small>{{ console_name() }}</small>
    </div>
    <script>window.addEventListener('online', function () { location.reload(); });</script>
</body>
</html>
