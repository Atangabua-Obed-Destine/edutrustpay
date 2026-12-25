<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="robots" content="noindex">
    <title>{{ __('Welcome to :platform', ['platform' => platform_name()]) }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-full bg-surface-sunk antialiased">
    <header class="text-white" style="background: linear-gradient(160deg, #0f1f35 0%, #1f3a5f 50%, #2b5283 100%);">
        <div class="mx-auto max-w-3xl px-4 py-8 sm:px-6">
            <div class="flex items-center gap-3">
                <x-brand-mark class="h-12 w-12 shrink-0" />
                <div class="leading-tight">
                    <p class="font-serif text-3xl">{{ platform_name() }}</p>
                    <p class="mt-0.5 text-sm text-white/75">{{ __('powered by') }} <span class="font-semibold tracking-[0.18em] text-[#e8b54a]">I-NNOVA</span></p>
                </div>
            </div>
            @php
                // The words of the body this address or this person belongs to. An
                // error page must never fail itself, so any doubt reads as schools.
                try {
                    $pageSector = \App\Support\Sector::ofBody(\App\Support\BodyHost::body(request()) ?? (auth()->check() ? \App\Support\BodyContext::currentBody() : null));
                } catch (\Throwable) {
                    $pageSector = 'schools';
                }
            @endphp
            <p class="mt-4 max-w-xl text-sm text-white/80">{{ match ($pageSector) {
                'health' => __('Oversight for the organisations that run health facilities: every facility\'s monthly figures, checked against your rules, in one place.'),
                'business' => __('One console for the owner of several branches: each one\'s sales, stock and accounts, side by side.'),
                'both' => __('Oversight for the organisations that run schools and health facilities: every one\'s monthly figures, checked against your rules, in one place.'),
                default => __('Oversight for the organisations that run schools: every school\'s monthly figures, checked against your rules, in one place.'),
            } }}</p>
        </div>
    </header>

    <main class="mx-auto max-w-3xl px-4 py-8 sm:px-6">
        @yield('content')
    </main>

    <footer class="mx-auto max-w-3xl px-4 pb-10 text-xs text-ink-muted sm:px-6">
        {{ __(':platform receives figures; it never holds funds and is never the authority on an institution\'s books.', ['platform' => platform_name()]) }}
    </footer>
</body>
</html>
