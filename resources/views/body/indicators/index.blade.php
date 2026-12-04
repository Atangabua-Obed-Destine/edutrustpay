@extends('layouts.console')

@section('title', __('Statistics'))
@section('subtitle', __('The indicators your :many report each month, and who has reported.', institution_words()))

@section('header-actions')
    <form method="GET" class="flex items-center gap-2">
        <label for="period" class="text-sm text-ink-muted">{{ __('Month') }}</label>
        <input type="month" id="period" name="period" value="{{ $period }}" max="{{ now()->format('Y-m') }}" onchange="this.form.submit()"
               class="rounded border border-rule-strong bg-surface px-2 py-1.5 text-sm">
    </form>
@endsection

@section('content')
    @if ($datasets->isEmpty())
        <div class="max-w-2xl rounded border border-rule bg-surface p-6">
            <h2 class="font-serif text-lg text-ink">{{ __('No indicators yet') }}</h2>
            <p class="mt-2 text-sm text-ink-soft">
                {{ __('Define the figures you want every month: consultations by sex and age, malaria, deliveries, deaths, staff, and the sets your projects need. Each facility then sends them by itself from its own system, or types them in here if it has none.') }}
            </p>
            @if ($canManage)
                <div class="mt-5 flex flex-wrap items-center gap-3">
                    <form method="POST" action="{{ route('body.indicators.starter') }}">
                        @csrf
                        <button class="rounded bg-accent px-4 py-2 text-sm font-semibold text-white hover:opacity-90">{{ __('Start with the CHS monthly set') }}</button>
                    </form>
                    <form method="POST" action="{{ route('body.indicators.starter') }}">
                        @csrf
                        <input type="hidden" name="set" value="rma2-2026">
                        <button class="rounded border border-rule-strong px-4 py-2 text-sm text-ink-soft hover:bg-surface-sunk" title="{{ __('Ministry monthly activity report for district hospitals and CMAs, 2026') }}">{{ __('Load the Ministry RMA 2026') }}</button>
                    </form>
                    <a href="{{ route('body.indicators.create') }}" class="text-sm text-accent hover:underline">{{ __('or build your own') }}</a>
                </div>
                <p class="mt-3 text-xs text-ink-muted">{{ __('The starter set has 31 standard indicators (consultations, malaria, HIV, mothers and newborns, admissions, deaths, workforce) and an example Global Fund project set. Change anything afterwards.') }}</p>
            @endif
        </div>
    @else
        <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
            <p class="text-sm text-ink-soft">{{ __('For :month. A facility that has not reported is listed by name on its dataset, with who to call.', ['month' => period_text($period)]) }}</p>
            @if ($canManage)
                <div class="flex flex-wrap items-center gap-2">
                    @if ($datasets->contains(fn ($row) => $row->dataset->starter === 'rma2-2026'))
                        <a href="{{ route('body.indicators.starter.update', 'rma2-2026') }}" class="rounded border border-rule-strong px-3 py-1.5 text-sm text-ink-soft hover:bg-surface-sunk">{{ __('Check the Ministry RMA for changes') }}</a>
                    @endif
                    @if (! $datasets->contains(fn ($row) => $row->dataset->code === 'RMA2-2026'))
                        <form method="POST" action="{{ route('body.indicators.starter') }}">
                            @csrf
                            <input type="hidden" name="set" value="rma2-2026">
                            <button class="rounded border border-rule-strong px-3 py-1.5 text-sm text-ink-soft hover:bg-surface-sunk" title="{{ __('Ministry monthly activity report for district hospitals and CMAs, 2026') }}">{{ __('Load the Ministry RMA 2026') }}</button>
                        </form>
                    @endif
                    <a href="{{ route('body.indicators.create') }}" class="rounded border border-rule-strong px-3 py-1.5 text-sm text-ink-soft hover:bg-surface-sunk">{{ __('New dataset') }}</a>
                </div>
            @endif
        </div>

        <div class="grid gap-4 lg:grid-cols-2">
            @foreach ($datasets as $row)
                @php
                    $d = $row->dataset;
                    $c = $row->completeness;
                    $expected = $c['institutions']->count();
                    $reported = $c['complete'] + $c['partial'];
                @endphp
                <div class="rounded border border-rule bg-surface p-5">
                    <div class="flex items-start justify-between gap-3">
                        <div>
                            <p class="font-mono text-xs text-ink-muted">{{ $d->code }}</p>
                            <h2 class="font-serif text-lg leading-tight text-ink">{{ $d->name() }}</h2>
                            <p class="mt-1 text-xs text-ink-muted">{{ trans_choice('{1}1 indicator|[2,*]:count indicators', $d->indicators_count, ['count' => $d->indicators_count]) }}@unless ($d->is_active) · {{ __('switched off') }}@endunless</p>
                        </div>
                        <div class="text-right">
                            <p class="text-2xl font-semibold tabular-nums {{ $expected && $reported < $expected ? 'text-amber-800' : 'text-ink' }}">{{ $reported }} <span class="text-base font-normal text-ink-muted">{{ __('of :n', ['n' => $expected]) }}</span></p>
                            <p class="text-xs text-ink-muted">{{ __('reported') }}</p>
                        </div>
                    </div>

                    @if ($expected === 0)
                        <p class="mt-3 text-sm text-amber-800">{{ __('Not given to anyone yet. Open it to choose who reports it.') }}</p>
                    @else
                        <div class="mt-3 flex h-2 overflow-hidden rounded bg-surface-sunk" aria-hidden="true">
                            <div class="bg-emerald-600" style="width: {{ round($c['complete'] / $expected * 100) }}%"></div>
                            <div class="bg-amber-400" style="width: {{ round($c['partial'] / $expected * 100) }}%"></div>
                        </div>
                        <p class="mt-2 text-xs text-ink-muted">{{ __(':complete complete, :partial with gaps, :missing not yet', ['complete' => $c['complete'], 'partial' => $c['partial'], 'missing' => $c['missing']]) }}</p>
                    @endif

                    <div class="mt-4 flex flex-wrap gap-4 text-sm">
                        <a href="{{ route('body.indicators.results', ['dataset' => $d, 'period' => $period]) }}" class="font-medium text-accent hover:underline">{{ __('Figures') }} →</a>
                        <a href="{{ route('body.indicators.show', ['dataset' => $d, 'period' => $period]) }}" class="text-ink-soft hover:underline">{{ __('Who has reported') }}</a>
                        <a href="{{ route('body.indicators.analyse', ['dataset' => $d, 'period' => $period]) }}" class="text-ink-soft hover:underline">{{ __('Analyse') }}</a>
                    </div>
                </div>
            @endforeach
        </div>
    @endif
@endsection
