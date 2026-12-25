@extends('layouts.console')

@section('title', __('Statistics'))
@section('subtitle', $health
    ? __('The indicators your :many report each month, and who has reported.', institution_words())
    : __('The figures you ask your :many for, and which of them have answered.', institution_words()))

@section('header-actions')
    <x-month-picker :period="$period" />
@endsection

@section('content')
    @if ($datasets->isEmpty() && ! $health)
        <div class="max-w-2xl rounded border border-rule bg-surface p-6">
            <h2 class="font-serif text-lg text-ink">{{ __('No forms yet') }}</h2>
            <p class="mt-2 text-sm text-ink-soft">
                {{ __('A form asks your :many for figures their monthly report does not carry: pupils by class, boys and girls, teachers, days taught, exam results. You choose the lines, how often it is filled and which :many fill it. The figures are typed in here, and the console adds them up.', institution_words()) }}
            </p>
            @if ($canManage)
                <div class="mt-5 flex flex-wrap items-center gap-3">
                    <a href="{{ route('body.indicators.create') }}" class="rounded bg-accent px-4 py-2 text-sm font-semibold text-white hover:opacity-90">{{ __('New form') }}</a>
                    @include('body.indicators.partials.schools-example')
                </div>
                <p class="mt-3 text-xs text-ink-muted">{{ __('The example form has a few lines: pupils by class level, boys and girls, teachers in post, days taught. It is only an example to change. It is not an official form, and no :one gets it until you say so.', institution_words()) }}</p>
            @endif
        </div>
    @elseif ($datasets->isEmpty())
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
            <p class="text-sm text-ink-soft">{{ __('For :month. :A_one that has not reported is listed by name on its :form, with who to call.', ['month' => period_text($period)] + statistics_words()) }}</p>
            @if ($canManage)
                <div class="flex flex-wrap items-center gap-2">
                    @if (! $health)
                        @unless ($datasets->contains(fn ($row) => $row->dataset->starter === 'schools-example'))
                            @include('body.indicators.partials.schools-example', ['small' => true])
                        @endunless
                    @elseif ($datasets->contains(fn ($row) => $row->dataset->starter === 'rma2-2026'))
                        <a href="{{ route('body.indicators.starter.update', 'rma2-2026') }}" class="rounded border border-rule-strong px-3 py-1.5 text-sm text-ink-soft hover:bg-surface-sunk">{{ __('Check the Ministry RMA for changes') }}</a>
                    @endif
                    @if ($health && ! $datasets->contains(fn ($row) => $row->dataset->code === 'RMA2-2026'))
                        <form method="POST" action="{{ route('body.indicators.starter') }}">
                            @csrf
                            <input type="hidden" name="set" value="rma2-2026">
                            <button class="rounded border border-rule-strong px-3 py-1.5 text-sm text-ink-soft hover:bg-surface-sunk" title="{{ __('Ministry monthly activity report for district hospitals and CMAs, 2026') }}">{{ __('Load the Ministry RMA 2026') }}</button>
                        </form>
                    @endif
                    <a href="{{ route('body.indicators.create') }}" class="rounded border border-rule-strong px-3 py-1.5 text-sm text-ink-soft hover:bg-surface-sunk">{{ __('New :form', statistics_words()) }}</a>
                </div>
            @endif
        </div>

        <div class="grid gap-4 lg:grid-cols-2">
            @foreach ($datasets as $row)
                @php
                    $d = $row->dataset;
                    $c = $row->completeness;
                    $expected = $c['expected'];
                    $reported = $c['complete'] + $c['partial'];
                    // A term or a year still running: nobody is late with it yet.
                    $open = $d->isOpen($row->period);
                @endphp
                <div class="rounded border border-rule bg-surface p-5">
                    <div class="flex items-start justify-between gap-3">
                        <div>
                            <p class="font-mono text-xs text-ink-muted">{{ $d->code }}</p>
                            <h2 class="font-serif text-lg leading-tight text-ink">{{ $d->name() }}</h2>
                            <p class="mt-1 text-xs text-ink-muted">{{ $d->indicators_count }} {{ $d->indicators_count === 1 ? statistics_words()['line'] : statistics_words()['lines'] }}@if ($d->frequency() !== 'monthly') · {{ \App\Support\FormCalendar::options()[$d->frequency()] }}@endif @unless ($d->is_active) · {{ __('switched off') }}@endunless</p>
                        </div>
                        {{-- "0 of 0" on a school's form given to nobody says less than the line below it. --}}
                        @if ($expected || ! \App\Support\Sector::isSchools())
                        <div class="shrink-0 whitespace-nowrap text-right">
                            <p class="text-2xl font-semibold tabular-nums {{ $expected && $reported < $expected && ! $open ? 'text-amber-800' : 'text-ink' }}">{{ $reported }} <span class="text-base font-normal text-ink-muted">{{ __('of :n', ['n' => $expected]) }}</span></p>
                            <p class="text-xs text-ink-muted">{{ __('reported') }}</p>
                        </div>
                        @endif
                    </div>
                    @if ($d->frequency() !== 'monthly')
                        <p class="mt-2 text-sm text-ink-soft">{{ __('For :period.', ['period' => $d->periodName($row->period)]) }}@if ($open) {{ __('Still open: figures can be typed in now.') }}@endif</p>
                    @endif

                    @if ($c['institutions']->isEmpty())
                        <p class="mt-3 text-sm text-amber-800">{{ __('Not given to anyone yet. Open it to choose who reports it.') }}</p>
                    @elseif ($expected === 0)
                        <p class="mt-3 text-sm text-ink-muted">{{ \App\Support\FigureAggregate::settingUpText($c['setting_up']->count()) }}</p>
                    @else
                        <div class="mt-3 flex h-2 overflow-hidden rounded bg-surface-sunk" aria-hidden="true">
                            <div class="bg-emerald-600" style="width: {{ round($c['complete'] / $expected * 100) }}%"></div>
                            <div class="bg-amber-400" style="width: {{ round($c['partial'] / $expected * 100) }}%"></div>
                        </div>
                        <p class="mt-2 text-xs text-ink-muted">{{ __(':complete complete, :partial with gaps, :missing not yet', ['complete' => $c['complete'], 'partial' => $c['partial'], 'missing' => $c['missing']]) }}@if ($c['setting_up']->isNotEmpty()). {{ \App\Support\FigureAggregate::settingUpText($c['setting_up']->count()) }}@endif</p>
                    @endif

                    <div class="mt-4 flex flex-wrap gap-4 text-sm">
                        <a href="{{ route('body.indicators.results', ['dataset' => $d, 'period' => $row->period]) }}" class="font-medium text-accent hover:underline">{{ __('Figures') }} →</a>
                        <a href="{{ route('body.indicators.show', ['dataset' => $d, 'period' => $row->period]) }}" class="text-ink-soft hover:underline">{{ __('Who has reported') }}</a>
                        <a href="{{ route('body.indicators.analyse', ['dataset' => $d] + ($d->frequency() === 'monthly' ? ['period' => $period] : [])) }}" class="text-ink-soft hover:underline">{{ __('Analyse') }}</a>
                    </div>
                </div>
            @endforeach
        </div>
    @endif
@endsection
