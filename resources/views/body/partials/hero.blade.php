{{--
    PosInnova's home band: a greeting, the date and the body, the month, and
    the things done most, on the body's own colour.

    $line     what follows the date (the body, how many institutions)
    $period, $periodOptions   the month shown, and those that can be picked
    $actions  list of ['label', 'url', 'icon', 'primary' => bool, 'badge' => ?int, 'print' => bool]
--}}
@php
    $who = auth()->user()->name;
    $hour = (int) now()->format('G');
    $greeting = $hour < 12 ? __('Good morning, :name', ['name' => $who]) : ($hour < 18 ? __('Good afternoon, :name', ['name' => $who]) : __('Good evening, :name', ['name' => $who]));
    $button = 'inline-flex min-h-10 items-center gap-2 rounded-xl px-4 text-sm font-semibold';
@endphp

<section class="no-print relative z-10 px-6 pb-6 pt-6 text-white lg:px-8"
         style="background: linear-gradient(120deg, var(--color-accent) 0%, color-mix(in srgb, var(--color-accent) 55%, #0f172a) 100%)">
    <div class="pointer-events-none absolute inset-0 overflow-hidden" aria-hidden="true">
        <div class="absolute -right-16 -top-24 h-72 w-72 rounded-full bg-white/5"></div>
        <div class="absolute -bottom-32 right-40 h-64 w-64 rounded-full bg-white/5"></div>
    </div>

    <div class="relative flex flex-wrap items-start justify-between gap-4">
        <div class="min-w-0">
            <h1 class="text-[28px] font-bold leading-tight tracking-tight">{{ $greeting }}</h1>
            <p class="mt-1 text-sm text-white/80">{{ ucfirst(now()->translatedFormat('l j F Y')) }} · {{ $line }}</p>
        </div>

        @isset($periodOptions)
            <x-month-picker :period="$period" :options="$periodOptions" tone="hero" />
        @endisset
    </div>

    <div class="relative mt-5 flex flex-wrap gap-2">
        @foreach ($actions as $action)
            @php $class = $button.(! empty($action['primary']) ? ' bg-white text-ink shadow-sm hover:bg-slate-100' : ' border border-white/25 bg-white/10 hover:bg-white/20'); @endphp
            @if (! empty($action['print']))
                <button type="button" onclick="window.print()" class="{{ $class }}">{!! \App\Support\Icon::svg($action['icon'], 'h-[18px] w-[18px]') !!} {{ $action['label'] }}</button>
            @else
                <a href="{{ $action['url'] }}" class="{{ $class }}">{!! \App\Support\Icon::svg($action['icon'], 'h-[18px] w-[18px]') !!} {{ $action['label'] }}
                    @if (! empty($action['badge']))<span class="rounded-full bg-amber-400 px-2 text-xs font-bold text-amber-950">{{ $action['badge'] }}</span>@endif
                </a>
            @endif
        @endforeach
    </div>
</section>
{{-- On paper: the plain heading. --}}
<header class="hidden px-6 pt-5 print:block"><h1 class="font-serif text-2xl text-ink">{{ __('Overview') }} · {{ isset($period) ? period_text($period) : ucfirst(now()->translatedFormat('l j F Y')) }}</h1><p class="text-sm text-ink-soft">{{ $line }}</p></header>
