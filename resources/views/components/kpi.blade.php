@props([
    'label',
    'value',                 // already formatted, or null for "not reported"
    'icon' => 'activity',
    'tone' => 'slate',       // amber | green | blue | violet | teal | red | slate
    'sub' => null,
    'alert' => false,        // the sub-line needs acting on
    'delta' => null,         // ['pct' => float|null, 'note' => string, 'good' => 'up'|'down'|null]
    'series' => null,        // a year, for the trend line
    'href' => null,
])

{{--
    A headline figure as PosInnova draws it: a tinted icon, the figure, and
    what it means: change since last month, a year's trend, where it comes
    from. The change is shown only when both months come from the same
    facilities; otherwise it says why it is not shown. A total of whoever
    happened to send is never compared with another.
--}}

@php
    $tones = [
        'amber' => ['#fffaeb', '#b54708'], 'green' => ['#ecfdf3', '#067647'], 'blue' => ['#eff8ff', '#175cd3'],
        'violet' => ['#f4f3ff', '#5925dc'], 'teal' => ['#f0fdf9', '#107569'], 'red' => ['#fef3f2', '#b42318'],
        'slate' => ['#f2f4f7', '#344054'],
    ];
    [$bg, $fg] = $tones[$tone] ?? $tones['slate'];
    $tag = $href ? 'a' : 'div';
    $pct = $delta['pct'] ?? null;
    $diff = $delta['diff'] ?? null;
    $move = $pct !== null && abs($pct) >= 0.5 ? $pct : ($diff ?: null);
    $deltaClass = 'text-ink-muted';
    if ($move !== null && ($delta['good'] ?? null)) {
        $better = ($move > 0) === ($delta['good'] === 'up');
        $deltaClass = $better ? 'text-emerald-700' : 'text-rose-700';
    }
@endphp

<{{ $tag }} @if ($href) href="{{ $href }}" @endif
    {{ $attributes->merge(['class' => 'group flex min-w-0 flex-col rounded-2xl border border-rule bg-surface p-4 shadow-[0_1px_2px_rgba(16,24,40,.05)] transition '.($href ? 'hover:-translate-y-px hover:shadow-[0_6px_16px_rgba(16,24,40,.10)]' : '')]) }}>
    <div class="flex items-start gap-3">
        <span class="flex h-10 w-10 flex-none items-center justify-center rounded-xl" style="background: {{ $bg }}; color: {{ $fg }}">{!! \App\Support\Icon::svg($icon, 'h-[22px] w-[22px]') !!}</span>
        <div class="min-w-0 flex-1">
            <p class="truncate text-[13px] font-medium text-ink-soft">{{ $label }}</p>
            <p class="mt-0.5 text-[26px] font-bold leading-tight tabular-nums text-ink">{{ $value ?? '—' }}</p>
        </div>
    </div>

    @if ($delta)
        <p class="mt-2 text-xs {{ $deltaClass }}">
            @if ($diff !== null)
                <span class="font-semibold">{{ $diff === 0 ? '=' : ($diff > 0 ? '▲ '.$diff : '▼ '.abs($diff)) }}</span> <span class="text-ink-muted">{{ $delta['note'] }}</span>
            @elseif ($pct === null)
                <span class="text-ink-muted">{{ $delta['note'] }}</span>
            @elseif (abs($pct) < 0.5)
                <span class="font-semibold">= 0%</span> <span class="text-ink-muted">{{ $delta['note'] }}</span>
            @else
                <span class="font-semibold">{{ $pct > 0 ? '▲' : '▼' }} {{ number_format(abs($pct), abs($pct) < 10 ? 1 : 0) }}%</span> <span class="text-ink-muted">{{ $delta['note'] }}</span>
            @endif
        </p>
    @endif

    @if ($series)
        <div class="mt-2" style="color: {{ $fg }}">
            <x-sparkline :series="$series" :label="$label" :width="220" :height="34" />
        </div>
    @endif

    @if ($sub || $slot->isNotEmpty())
        <p class="mt-1.5 text-xs {{ $alert ? 'font-semibold text-amber-700' : 'text-ink-muted' }}">{{ $sub }}{{ $slot }}</p>
    @endif
</{{ $tag }}>
