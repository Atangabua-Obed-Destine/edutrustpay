{{--
    Which month a one-month report shows, as in PosInnova's date button:
    ‹ and › step a month at a time, and the button opens a calendar of months,
    a year to a row, with the usual choices on top. Everything else in the
    address is kept.

    $period   the month shown, YYYY-MM
    $options  the months that can be picked, if only some can (those with a
              filing, say); otherwise any month up to this one
    $href     fn (string $month): string, when the month is in the path
              rather than ?period=
    $tone     'light', or 'hero' on the home band's colour
--}}
@props(['period', 'options' => null, 'href' => null, 'tone' => 'light'])
@php
    $now = local_today()->format('Y-m');
    $month = fn (string $p) => \Illuminate\Support\Carbon::createFromFormat('!Y-m', $p);
    $keep = collect(request()->query())->except(['period', 'page'])->filter(fn ($v) => is_scalar($v))->all();
    $url = $href ?? fn (string $p) => url()->current().'?'.http_build_query($keep + ['period' => $p]);

    $allowed = $options !== null ? collect($options)->map(fn ($o) => is_object($o) ? $o->period : $o)->unique()->sortDesc()->values() : null;
    $can = fn (string $p) => $p <= $now && ($allowed === null || $allowed->contains($p));

    if ($allowed !== null) {
        $at = $allowed->search($period);
        $newer = $at === false ? $allowed->filter(fn ($p) => $p > $period)->last() : ($at > 0 ? $allowed[$at - 1] : null);
        $older = $at === false ? $allowed->first(fn ($p) => $p < $period) : $allowed->get($at + 1);
    } else {
        $newer = $month($period)->addMonthNoOverflow()->format('Y-m');
        $newer = $newer <= $now ? $newer : null;
        $older = $month($period)->subMonthNoOverflow()->format('Y-m');
    }

    // The years the calendar shows: those with a month to pick, newest first.
    $years = $allowed !== null
        ? $allowed->map(fn ($p) => (int) substr($p, 0, 4))->push((int) substr($period, 0, 4))->unique()->sortDesc()->values()
        : collect([local_today()->year, local_today()->year - 1, (int) substr($period, 0, 4)])->unique()->sortDesc()->values();

    $lastMonth = \App\Support\ReportingState::lastFinishedMonth();
    $yearAgo = $month($period)->subYear()->format('Y-m');
    $quick = collect([
        [__('Last month'), $lastMonth],
        [__('This month'), $now],
        [__('Same month a year before'), $yearAgo],
    ])->filter(fn ($q) => $can($q[1]));

    $hero = $tone === 'hero';
    $step = $hero
        ? 'flex h-9 w-9 items-center justify-center rounded-lg text-white/80 hover:bg-white/15 hover:text-white'
        : 'flex h-9 w-8 items-center justify-center rounded-lg text-ink-muted hover:bg-surface-sunk hover:text-ink';
@endphp
<div @class(['etp-month no-print flex items-center gap-0.5 rounded-xl p-1', 'bg-white/10 ring-1 ring-white/20' => $hero, 'border border-rule-strong bg-surface shadow-sm' => ! $hero])>
    @if ($older)
        <a href="{{ $url($older) }}" class="{{ $step }}" title="{{ period_text($older) }}" aria-label="{{ __('Month before: :month', ['month' => period_text($older)]) }}">{!! \App\Support\Icon::svg('chevron-left', 'h-5 w-5') !!}</a>
    @endif
    <details class="etp-pick" data-etp-pick>
        <summary @class(['etp-pick-btn', 'etp-pick-flat' => ! $hero]) aria-label="{{ __('Month shown: :month', ['month' => period_text($period)]) }}">
            {!! \App\Support\Icon::svg('calendar-event', 'h-[18px] w-[18px] text-ink-muted') !!}
            <span class="font-semibold text-ink">{{ period_text($period) }}</span>
            {!! \App\Support\Icon::svg('chevron-down', 'etp-pick-chev h-4 w-4 text-ink-muted') !!}
        </summary>
        <div class="etp-pick-drop right-0 w-[18rem]">
            @if ($quick->isNotEmpty())
                <ul class="mb-1 border-b border-rule pb-1">
                    @foreach ($quick as [$name, $p])
                        <li><a href="{{ $url($p) }}" @class(['etp-pick-item', 'on' => $p === $period])><span>{{ $name }}</span><small>{{ period_text($p) }}</small></a></li>
                    @endforeach
                </ul>
            @endif
            @foreach ($years as $year)
                <p class="etp-pick-head">{{ $year }}</p>
                <div class="grid grid-cols-4 gap-1 px-1 pb-1">
                    @foreach (range(1, 12) as $m)
                        @php $p = sprintf('%04d-%02d', $year, $m); @endphp
                        @if ($p === $period)
                            <span class="etp-pick-cell on" aria-current="true">{{ $month($p)->translatedFormat('M') }}</span>
                        @elseif ($can($p))
                            <a href="{{ $url($p) }}" class="etp-pick-cell" title="{{ period_text($p) }}">{{ $month($p)->translatedFormat('M') }}</a>
                        @else
                            <span class="etp-pick-cell off" aria-hidden="true">{{ $month($p)->translatedFormat('M') }}</span>
                        @endif
                    @endforeach
                </div>
            @endforeach
            @if ($allowed === null)
                <form method="GET" action="{{ url()->current() }}" class="etp-pick-custom" @if ($href) onsubmit="event.preventDefault(); window.location = {{ \Illuminate\Support\Js::from($url('0000-00')) }}.replace('0000-00', this.period.value);" @endif>
                    @foreach ($keep as $name => $value)<input type="hidden" name="{{ $name }}" value="{{ $value }}">@endforeach
                    <label class="block text-xs text-ink-muted">{{ __('Another month') }}
                        <span class="mt-0.5 flex gap-2">
                            <input type="month" name="period" value="{{ $period }}" max="{{ $now }}" required class="block w-full rounded-lg border border-rule-strong bg-surface px-2 py-1.5 text-sm text-ink">
                            <button class="rounded-lg bg-accent px-3 text-sm font-semibold text-white hover:opacity-90">{{ __('Go') }}</button>
                        </span>
                    </label>
                </form>
            @elseif ($allowed->isEmpty())
                <p class="px-2 py-1 text-xs text-ink-muted">{{ __('Nothing sent yet for another month.') }}</p>
            @endif
        </div>
    </details>
    @if ($newer)
        <a href="{{ $url($newer) }}" class="{{ $step }}" title="{{ period_text($newer) }}" aria-label="{{ __('Month after: :month', ['month' => period_text($newer)]) }}">{!! \App\Support\Icon::svg('chevron-right', 'h-5 w-5') !!}</a>
    @endif
</div>
