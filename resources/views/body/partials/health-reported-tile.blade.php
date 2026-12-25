{{--
    How many facilities sent the month, and whether there is somebody to call:
    on the health overview and the dashboard. In the first days of a month
    nobody is late, so the ring is grey then, not amber.

    Expects $reporting (HealthOverviewService::build), $period, $href, $size (of
    the ring) and $big (the figure's letters).
--}}
@php
    $ring = ['good' => '#16a34a', 'warn' => '#f59e0b', 'muted' => '#98a2b3'][$reporting->tone];
    $line = ['good' => 'text-emerald-700', 'warn' => 'font-semibold text-amber-700', 'muted' => 'text-ink-muted'][$reporting->tone];
@endphp
<a href="{{ $href }}" class="flex items-center gap-4 rounded-2xl border border-rule bg-surface p-4 shadow-[0_1px_2px_rgba(16,24,40,.05)] transition hover:-translate-y-px hover:shadow-[0_6px_16px_rgba(16,24,40,.10)]">
    @if ($reporting->expected > 0)
        <x-ring :value="$reporting->received" :max="$reporting->expected" :size="$size" :color="$ring" :label="__(':n of :all reported', ['n' => $reporting->received, 'all' => $reporting->expected])" />
    @endif
    <div class="min-w-0">
        <p class="text-[13px] font-medium text-ink-soft">{{ __('Reported for :month', ['month' => period_text($period)]) }}</p>
        @if ($reporting->expected > 0)
            <p class="{{ $big }} font-bold leading-tight tabular-nums text-ink">{{ $reporting->received }} <span class="text-base font-medium text-ink-muted">{{ __('of :n', ['n' => $reporting->expected]) }}</span></p>
        @else
            <p class="{{ $big }} font-bold leading-tight text-ink">{{ __('not due') }}</p>
        @endif
        <p class="text-xs {{ $line }}">{{ $reporting->line }}</p>
    </div>
</a>
