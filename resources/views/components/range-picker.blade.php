{{--
    Which months a report covers, picked as in PosInnova: one button naming
    the range, a list of ready ranges under it, and a range of one's own at the
    foot. Everything else in the address (the line, the facility, the view) is
    kept, so changing the months changes nothing else.

    $range      App\Support\MonthRange, or App\Support\DayRange for days
    $yearStart  the body's first month of its financial year, if not January
    $align      'left' or 'right': which edge the list opens from
--}}
@props(['range', 'yearStart' => null, 'align' => 'right'])
@php
    $kind = get_class($range);
    $presets = $kind::presets($yearStart);
    $input = $kind::INPUT;
    $keep = collect(request()->query())->except(['range', 'from', 'to', 'period', 'page'])->filter(fn ($v) => is_scalar($v))->all();
    $href = fn (string $key) => url()->current().'?'.http_build_query($keep + ['range' => $key]);
    $now = local_today()->format($input === 'date' ? 'Y-m-d' : 'Y-m');
@endphp
<details class="etp-pick no-print" data-etp-pick>
    <summary class="etp-pick-btn" aria-label="{{ __('Months shown: :range', ['range' => $range->label($yearStart)]) }}">
        {!! \App\Support\Icon::svg('calendar-event', 'h-[18px] w-[18px] text-ink-muted') !!}
        <span class="font-semibold text-ink">{{ $range->label($yearStart) }}</span>
        @if ($range->key !== 'custom' && $range->count() > 1)<span class="hidden text-xs text-ink-muted sm:inline">{{ $kind::shortSpanOf($range->from, $range->to) }}</span>@endif
        {!! \App\Support\Icon::svg('chevron-down', 'etp-pick-chev h-4 w-4 text-ink-muted') !!}
    </summary>
    <div class="etp-pick-drop {{ $align === 'left' ? 'left-0' : 'right-0' }}">
        <ul>
            @foreach ($presets as $key => $preset)
                <li>
                    <a href="{{ $href($key) }}" @class(['etp-pick-item', 'on' => $range->key === $key]) @if ($range->key === $key) aria-current="true" @endif>
                        <span>{{ $preset['label'] }}</span>
                        <small>{{ $kind::shortSpanOf($preset['from'], $preset['to']) }}</small>
                    </a>
                </li>
            @endforeach
        </ul>
        <form method="GET" action="{{ url()->current() }}" class="etp-pick-custom">
            @foreach ($keep as $name => $value)<input type="hidden" name="{{ $name }}" value="{{ $value }}">@endforeach
            <input type="hidden" name="range" value="custom">
            <p @class(['etp-pick-head', 'on' => $range->key === 'custom'])>{{ $input === 'date' ? __('Days of your own') : __('Months of your own') }}</p>
            <div class="flex items-end gap-2">
                <label class="flex-1 text-xs text-ink-muted">{{ __('From') }}
                    <input type="{{ $input }}" name="from" value="{{ $range->from }}" max="{{ $now }}" required class="mt-0.5 block w-full rounded-lg border border-rule-strong bg-surface px-2 py-1.5 text-sm text-ink">
                </label>
                <label class="flex-1 text-xs text-ink-muted">{{ __('To') }}
                    <input type="{{ $input }}" name="to" value="{{ $range->to }}" max="{{ $now }}" required class="mt-0.5 block w-full rounded-lg border border-rule-strong bg-surface px-2 py-1.5 text-sm text-ink">
                </label>
            </div>
            <p class="mt-1.5 text-[11px] text-ink-muted">{{ $kind::limitText() }}</p>
            <button class="mt-2 w-full rounded-lg bg-accent px-3 py-2 text-sm font-semibold text-white hover:opacity-90">{{ $input === 'date' ? __('Show these days') : __('Show these months') }}</button>
        </form>
    </div>
</details>
