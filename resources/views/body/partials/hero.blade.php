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
    $at = array_search($period, $periodOptions, true);
    $newer = $at !== false && $at > 0 ? $periodOptions[$at - 1] : null;
    $older = $at !== false && $at < count($periodOptions) - 1 ? $periodOptions[$at + 1] : null;
    $button = 'inline-flex min-h-10 items-center gap-2 rounded-xl px-4 text-sm font-semibold';
@endphp

<section class="no-print relative overflow-hidden px-6 pb-6 pt-6 text-white lg:px-8"
         style="background: linear-gradient(120deg, var(--color-accent) 0%, color-mix(in srgb, var(--color-accent) 55%, #0f172a) 100%)">
    <div class="pointer-events-none absolute -right-16 -top-24 h-72 w-72 rounded-full bg-white/5"></div>
    <div class="pointer-events-none absolute -bottom-32 right-40 h-64 w-64 rounded-full bg-white/5"></div>

    <div class="relative flex flex-wrap items-start justify-between gap-4">
        <div class="min-w-0">
            <h1 class="text-[28px] font-bold leading-tight tracking-tight">{{ $greeting }}</h1>
            <p class="mt-1 text-sm text-white/80">{{ ucfirst(now()->translatedFormat('l j F Y')) }} · {{ $line }}</p>
        </div>

        <form method="GET" class="flex items-center gap-1 rounded-xl bg-white/10 p-1 ring-1 ring-white/20">
            @if ($older)
                <a href="{{ request()->fullUrlWithQuery(['period' => $older]) }}" class="flex h-9 w-9 items-center justify-center rounded-lg text-white/80 hover:bg-white/15 hover:text-white" title="{{ period_text($older) }}" aria-label="{{ period_text($older) }}">{!! \App\Support\Icon::svg('chevron-left', 'h-5 w-5') !!}</a>
            @endif
            <label for="period" class="sr-only">{{ __('Month') }}</label>
            <select name="period" id="period" onchange="this.form.submit()" class="h-9 rounded-lg border-0 bg-white py-1 pl-3 pr-8 text-sm font-semibold text-ink">
                @foreach ($periodOptions as $option)
                    <option value="{{ $option }}" @selected($option === $period)>{{ period_text($option) }}</option>
                @endforeach
            </select>
            @if ($newer)
                <a href="{{ request()->fullUrlWithQuery(['period' => $newer]) }}" class="flex h-9 w-9 items-center justify-center rounded-lg text-white/80 hover:bg-white/15 hover:text-white" title="{{ period_text($newer) }}" aria-label="{{ period_text($newer) }}">{!! \App\Support\Icon::svg('chevron-right', 'h-5 w-5') !!}</a>
            @endif
        </form>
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
<header class="hidden px-6 pt-5 print:block"><h1 class="font-serif text-2xl text-ink">{{ __('Overview') }} · {{ period_text($period) }}</h1><p class="text-sm text-ink-soft">{{ $line }}</p></header>
