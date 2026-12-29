<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="h-full"
      style="--body-accent: {{ \App\Support\BodyContext::accent() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    {{-- A long form the server has now: the draft this browser kept of it is thrown away (resources/js/goods.js). --}}
    @if (session('saved_form'))<meta name="etp-saved" content="{{ session('saved_form') }}">@endif


    {{-- The brand is configuration, never a literal: this console will outgrow
         a payments name once it carries hospitals and shops (brief §16). --}}
    <title>@yield('title', __('Overview')) — {{ console_name() }}</title>

    @include('layouts.partials.pwa-head')
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="h-full antialiased etp-desk">

@php
    // chromeBody(), not currentBody(): the operator belongs to no body and must
    // wear the platform's identity, not that of whichever body sorts first.
    $body = \App\Support\BodyContext::chromeBody();
    $isOperator = \App\Support\BodyContext::isSuperAdmin();
    $impersonating = \App\Support\BodyContext::impersonatedBody();
@endphp

{{-- Viewing as another body.

     Deliberately loud, fixed to the top, and above the sidebar rather than
     inside the page: the failure this prevents is an operator forgetting which
     hat they are wearing and reading one body's shortfall as the group's. An
     amber strip that cannot be scrolled away is the cheapest possible guard
     against that, and the way out is in it. --}}
@if ($impersonating)
    <div class="no-print sticky top-0 z-50 flex flex-wrap items-center justify-between gap-3 bg-amber-400 px-4 py-2 text-sm text-amber-950">
        <p class="font-medium">
            {{ __('Viewing as :body — read-only. You are signed in as :user.', [
                'body' => $impersonating->name,
                'user' => auth()->user()->email,
            ]) }}
        </p>
        <form method="POST" action="{{ route('impersonate.stop') }}">
            @csrf
            <button type="submit"
                    class="rounded bg-amber-950 px-3 py-1 text-xs font-semibold text-amber-50 hover:bg-amber-900">
                {{ __('Leave this view') }}
            </button>
        </form>
    </div>
@endif

{{-- PosInnova's desktop window (resources/css/desk.css): on a wide screen the
     menus live in a slate title bar and a status bar runs along the bottom;
     a phone keeps its own menu below. --}}
@php
    $menu = \App\Support\ConsoleMenu::groups($openFindingCount ?? null);
    $me = auth()->user();
    $initials = collect(preg_split('/\s+/', trim($me->name)))->filter()->take(2)->map(fn ($w) => mb_strtoupper(mb_substr($w, 0, 1)))->implode('');
@endphp
<header id="etp-titlebar" class="etp-desk-only no-print">
    <a href="{{ $isOperator ? route('admin.dashboard') : route('body.dashboard') }}" class="etp-brand" title="{{ __('Overview') }}">
        @if ($body?->logoUrl())
            <img src="{{ $body->logoUrl() }}" alt="">
        @else
            <span class="etp-mono">{{ mb_substr($body?->name ?? platform_name(), 0, 1) }}</span>
        @endif
        <span class="etp-name">{{ $body?->name ?? platform_name() }}</span>
        <span class="etp-dot" aria-hidden="true"></span>
    </a>

    <nav class="etp-menubar" aria-label="{{ __('Menu') }}" data-etp-menubar>
        @foreach ($menu as $group)
            @php $here = collect($group['items'])->contains('active', true); $badge = collect($group['items'])->sum('badge'); @endphp
            <div @class(['etp-mb-item', 'current' => $here])>
                <button type="button" class="etp-mb-top" aria-haspopup="true" aria-expanded="false">
                    {!! \App\Support\Icon::svg($group['icon'], '') !!}<span>{{ $group['label'] }}</span>
                    @if ($badge)<span class="etp-mb-badge">{{ $badge }}</span>@endif
                </button>
                <div class="etp-mb-drop" role="menu">
                    <p class="etp-mb-head">{{ $group['label'] }}</p>
                    @foreach ($group['items'] as $item)
                        <a href="{{ $item['url'] }}" role="menuitem" @class(['etp-mb-link', 'current' => $item['active']]) @if ($item['active']) aria-current="page" @endif>
                            {!! \App\Support\Icon::svg($item['icon'], '') !!}<span>{{ $item['label'] }}</span>
                            @if ($item['badge'])<span class="etp-mb-badge">{{ $item['badge'] }}</span>@endif
                        </a>
                    @endforeach
                </div>
            </div>
        @endforeach
    </nav>

    <span class="etp-tb-gap"></span>

    {{-- A body over both sectors works in one panel at a time: never mixed. --}}
    @if (! $isOperator && \App\Support\Sector::hasPanels())
        @php $sectorPanel = \App\Support\Sector::panel(); @endphp
        <div class="etp-panel-switch" role="group" aria-label="{{ __('Panel') }}">
            @foreach ([\App\Support\Sector::SCHOOLS => __('Schools'), \App\Support\Sector::HEALTH => __('Health')] as $panelKey => $panelLabel)
                <form method="POST" action="{{ route('body.panel', $panelKey) }}">
                    @csrf
                    <button @if ($sectorPanel === $panelKey) aria-current="true" @endif>{{ $panelLabel }}</button>
                </form>
            @endforeach
        </div>
    @endif

    <button type="button" class="etp-tb-btn" data-etp-goto>
        {!! \App\Support\Icon::svg('search', '') !!}<span>{{ __('Go to…') }}</span><kbd>Ctrl K</kbd>
    </button>

    <div class="etp-mb-item" data-etp-menubar-user>
        <button type="button" class="etp-avatar" aria-haspopup="true" aria-expanded="false" title="{{ $me->name }}">{{ $initials ?: '?' }}</button>
        <div class="etp-mb-drop etp-user-drop" role="menu">
            <div class="etp-user-card">
                <strong>{{ $me->name }}</strong>
                <span>{{ $me->email }}</span>
                @if ($me->roles->first()?->display_name)<span>{{ $me->roles->first()->display_name }}</span>@endif
            </div>
            <button type="button" class="etp-mb-link as-button" role="menuitem" data-etp-install data-etp-install-btn style="display:none">{!! \App\Support\Icon::svg('download', '') !!}<span>{{ __('Install the app') }}</span></button>
            <a href="{{ route('account.password') }}" class="etp-mb-link" role="menuitem">{!! \App\Support\Icon::svg('key', '') !!}<span>{{ __('Change password') }}</span></a>
            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <button type="submit" class="etp-mb-link as-button" role="menuitem">{!! \App\Support\Icon::svg('logout', '') !!}<span>{{ __('Sign out') }}</span></button>
            </form>
        </div>
    </div>
</header>

<div class="flex min-h-full">
    <div id="etp-page" class="flex min-w-0 flex-1 flex-col">

        {{-- A phone has no title bar: PosInnova's phone bar instead, with the
             menu sliding in from the left (desk.js, initDrawer). --}}
        <header class="etp-appbar etp-phone-only no-print">
            <button type="button" class="etp-appbar-btn" data-etp-drawer-open aria-controls="etp-drawer" aria-expanded="false" aria-label="{{ __('Menu') }}">{!! \App\Support\Icon::svg('menu-2', '') !!}</button>
            <a href="{{ $isOperator ? route('admin.dashboard') : route('body.dashboard') }}" class="etp-appbar-brand">
                @if ($body?->logoUrl())
                    <img src="{{ $body->logoUrl() }}" alt="">
                @else
                    <span class="etp-mono">{{ mb_substr($body?->name ?? platform_name(), 0, 1) }}</span>
                @endif
                <span class="etp-appbar-name">{{ $body?->name ?? platform_name() }}</span>
            </a>
            <button type="button" class="etp-appbar-btn" data-etp-goto aria-label="{{ __('Go to…') }}">{!! \App\Support\Icon::svg('search', '') !!}</button>
        </header>
        <div class="etp-drawer-back etp-phone-only no-print" data-etp-drawer-close hidden></div>
        <aside id="etp-drawer" class="etp-drawer etp-phone-only no-print" hidden aria-label="{{ __('Menu') }}">
            <div class="etp-drawer-head">
                <span class="etp-avatar">{{ $initials ?: '?' }}</span>
                <div class="min-w-0 flex-1">
                    <strong>{{ $me->name }}</strong>
                    <span>{{ $me->email }}</span>
                </div>
                <button type="button" class="etp-appbar-btn" data-etp-drawer-close aria-label="{{ __('Close') }}">{!! \App\Support\Icon::svg('x', '') !!}</button>
            </div>
            @include('layouts.partials.console-nav')
            <div class="etp-drawer-foot">
                <button type="button" data-etp-install data-etp-install-btn style="display:none">{!! \App\Support\Icon::svg('download', '') !!} {{ __('Install the app') }}</button>
                <a href="{{ route('account.password') }}">{!! \App\Support\Icon::svg('key', '') !!} {{ __('Change password') }}</a>
                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <button type="submit">{!! \App\Support\Icon::svg('logout', '') !!} {{ __('Sign out') }}</button>
                </form>
            </div>
        </aside>

        {{-- Header. The accent rule beneath the title is the only place a body's
             colour touches the content area — enough to make the page theirs,
             not enough to colour the figures. --}}
        {{-- A home page brings its own band (greeting, month, actions), PosInnova's
             home; every other page has the plain header. --}}
        @hasSection('hero')
            @yield('hero')
        @else
        <header class="border-b border-rule bg-surface px-6 pt-5 lg:px-8">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div class="min-w-0">
                    <h1 class="truncate font-serif text-[26px] leading-tight text-ink">@yield('title', __('Overview'))</h1>
                    @hasSection('subtitle')
                        <p class="mt-1 text-sm text-ink-soft">@yield('subtitle')</p>
                    @endif
                </div>

                <div class="no-print flex flex-wrap items-center gap-2">@yield('header-actions')</div>
            </div>

            <div class="mt-4 h-1 w-14 rounded-full bg-accent"></div>
        </header>
        @endif

        <main class="flex-1 px-6 py-6 lg:px-8">
            {{-- What this page is for and how to use it, from App\Support\PageHelp. --}}
            @include('layouts.partials.page-help')

            {{-- Flash messages.

                 Class names are written out in full rather than interpolated.
                 Tailwind v4 scans source files for literal class strings, so
                 "border-{{ $colour }}-200" produces no CSS at all — the markup
                 looks right and the styling silently does not exist. --}}
            @php
                $flashStyles = [
                    'success' => 'border-emerald-400 bg-emerald-50 text-emerald-900',
                    'error'   => 'border-rose-400 bg-rose-50 text-rose-900',
                    'warning' => 'border-amber-400 bg-amber-50 text-amber-900',
                ];
            @endphp

            @foreach ($flashStyles as $key => $classes)
                @if (session($key))
                    <div class="mb-5 rounded-lg border-l-4 px-4 py-3 text-sm shadow-sm {{ $classes }}">
                        {{ session($key) }}
                    </div>
                @endif
            @endforeach

            @includeWhen(session('secret'), 'admin.partials.secret-once')
            @includeWhen(session('invite'), 'admin.partials.invite-once')

            @yield('content')
        </main>

        <footer class="border-t border-rule px-6 py-4 text-xs text-ink-muted lg:px-8">
            <p class="hidden print:block">{{ __('Printed from :platform by :name on :date.', ['platform' => platform_name(), 'name' => auth()->user()?->name, 'date' => local_time(now())]) }}</p>
            {{ \App\Support\Sector::isBusiness() && ! \App\Support\BodyContext::isSuperAdmin()
                ? __(':platform receives the branches\' figures; it never holds money and never changes a branch\'s stock or books.', ['platform' => platform_name()])
                : __(':platform receives figures; it never holds funds and is never the authority on an institution\'s books.', ['platform' => platform_name()]) }}
        </footer>
    </div>
</div>

{{-- Status bar: connection, who and where, "Go to…", the time. --}}
<footer id="etp-status" class="etp-desk-only no-print">
    <span id="etp-conn" class="etp-sb-item" data-state="online"><span class="etp-dot"></span><span data-conn-text data-online="{{ __('Connected') }}" data-offline="{{ __('No connection: what you see may be out of date') }}">{{ __('Connected') }}</span></span>
    @if ($body)<span class="etp-sb-item">{!! \App\Support\Icon::svg($body->sector === 'schools' ? 'school' : 'building-community', '') !!} {{ $body->name }}</span>@endif
    <span class="etp-sb-item">{!! \App\Support\Icon::svg('user', '') !!} {{ $me->name }}</span>
    <span class="etp-sb-gap"></span>
    <button type="button" class="etp-sb-btn" data-etp-goto><kbd>Ctrl K</kbd> {{ __('Go to…') }}</button>
    <span id="etp-clock" class="etp-sb-item" data-locale="{{ str_replace('_', '-', app()->getLocale()) }}"></span>
</footer>

{{-- The activity bubble, for a body's people (and the operator viewing as a body). --}}
@if (! $isOperator && auth()->check() && request()->routeIs('body.*'))
    @include('layouts.partials.activity')
@endif

{{-- "Go to…": every page in the menu and every institution, by typing. --}}
<div id="etp-palette" hidden role="dialog" aria-modal="true" aria-label="{{ __('Go to…') }}">
    <div class="etp-pal-box">
        <label class="etp-pal-search">{!! \App\Support\Icon::svg('search', '') !!}<input type="text" autocomplete="off" spellcheck="false" placeholder="{{ __('A page or a name…') }}"></label>
        <ul class="etp-pal-list" role="listbox"></ul>
        <p class="etp-pal-hint">{{ __('↑ ↓ to choose · Enter to open · Esc to close') }}</p>
    </div>
</div>
<script type="application/json" id="etp-destinations">{!! json_encode(\App\Support\ConsoleMenu::destinations(), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) !!}</script>
<script type="application/json" id="etp-present-words">{!! json_encode(['where' => $body?->name ?? platform_name(), 'prev' => __('Previous'), 'next' => __('Next'), 'stop' => __('End (Esc)')], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) !!}</script>
<script type="application/json" id="etp-words">{!! json_encode(['nothing' => __('Nothing by that name.'), 'confirm' => __('Are you sure?'), 'ok' => __('Yes, go ahead'), 'cancel' => __('Cancel')], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) !!}</script>

{{-- The question before an action that cannot be taken back (data-confirm on a form). --}}
<dialog id="etp-confirm" class="etp-dialog">
    <form method="dialog">
        <div class="etp-dialog-body">
            <span class="etp-dialog-icon">{!! \App\Support\Icon::svg('alert-triangle', '') !!}</span>
            <div><h3 data-title></h3><p data-text></p></div>
        </div>
        <div class="etp-dialog-row">
            <button value="cancel" class="etp-btn" data-cancel></button>
            <button value="ok" class="etp-btn primary" data-ok></button>
        </div>
    </form>
</dialog>

@stack('scripts')
@include('layouts.partials.pwa-install')
</body>
</html>
