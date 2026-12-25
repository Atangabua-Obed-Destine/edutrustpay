@extends('layouts.console')

@section('title', __('Figures: :name', ['name' => $dataset->name()]))
@php $w = statistics_words(); $when = $dataset->periodName($period); $schools = \App\Support\Sector::isSchools(); @endphp
@section('subtitle', __(':month · added up from :reported of :expected', ['month' => $when, 'reported' => $completeness['complete'] + $completeness['partial'], 'expected' => $completeness['expected']]))

@section('header-actions')
    <x-print-button />
    @if ($dataset->frequency() === 'monthly')
        <x-month-picker :period="$period" />
    @else
        <x-form-period :dataset="$dataset" :chosen="$period" />
    @endif
    <a href="{{ route('body.indicators.analyse', ['dataset' => $dataset] + ($dataset->frequency() === 'monthly' ? ['period' => $period] : [])) }}" class="rounded border border-rule-strong px-3 py-1.5 text-sm text-ink-soft hover:bg-surface-sunk">{{ __('Analyse') }}</a>
    <a href="{{ route('body.indicators.report', ['dataset' => $dataset, 'period' => $period]) }}" class="rounded bg-accent px-3 py-1.5 text-sm font-semibold text-white hover:opacity-90">{{ $schools ? __('Report') : __('Data set report') }}</a>
    <a href="{{ route('body.indicators.export', ['dataset' => $dataset, 'period' => $period]) }}" class="rounded border border-rule-strong px-3 py-1.5 text-sm text-ink-soft hover:bg-surface-sunk">{{ __('Excel') }}</a>
@endsection

@section('content')
    @php
        $plain = fn ($v) => $v === null ? null : \App\Http\Controllers\Body\IndicatorController::plain((string) $v);
        $show = fn ($v) => $v === null ? '—' : (str_contains($plain($v), '.') ? $plain($v) : count_text((int) $plain($v)));
        $missingNames = $completeness['institutions']->reject(fn ($i) => $completeness['submissions']->has($i->id) || $completeness['setting_up']->contains('id', $i->id))->pluck('name');
    @endphp
    <x-breadcrumb :items="[__('Statistics') => route('body.indicators.index'), $dataset->code => route('body.indicators.show', ['dataset' => $dataset, 'period' => $period]), __('Figures') => null]" />

    @if ($schools && $missingNames->count() > 12)
        {{-- Forty names would push the figures off the screen: the count, and the names when asked for. --}}
        <details class="mb-4 rounded border border-amber-200 print:hidden bg-amber-50 px-4 py-2 text-sm text-amber-900">
            <summary class="cursor-pointer">{{ __(':n of the :expected :many are not in these totals, because they have not reported :month. See which.', ['n' => $missingNames->count(), 'expected' => $completeness['expected'], 'month' => $when] + $w) }}</summary>
            <p class="mt-2">{{ $missingNames->implode(', ') }}</p>
        </details>
        {{-- Nothing can be opened on paper. --}}
        <p class="mb-4 hidden text-xs print:block">{{ __('Not in these totals, because they have not reported :month: :names.', ['month' => $when, 'names' => $missingNames->implode(', ')]) }}</p>
    @elseif ($missingNames->isNotEmpty())
        <p class="mb-4 rounded border border-amber-200 bg-amber-50 px-4 py-2 text-sm text-amber-900">
            {{ __('Not in these totals, because they have not reported :month: :names.', ['month' => $when, 'names' => $missingNames->implode(', ')]) }}
        </p>
    @endif
    @if ($completeness['setting_up']->isNotEmpty())
        <p class="mb-4 text-sm text-ink-muted">{{ \App\Support\FigureAggregate::settingUpText($completeness['setting_up']->count()) }} {{ __('Not counted here: :names.', ['names' => $completeness['setting_up']->pluck('name')->implode(', ')]) }}</p>
    @endif

    <div class="mb-8 overflow-x-auto rounded border border-rule">
        <table class="stack min-w-full divide-y divide-rule text-sm">
            <thead class="bg-surface-sunk text-left text-xs uppercase tracking-wide text-ink-muted">
                <tr>
                    <th class="px-4 py-2 font-semibold">{{ __(':Line', $w) }}</th>
                    <th class="px-4 py-2 text-right font-semibold">{{ __('Total') }}</th>
                    <th class="px-4 py-2 text-right font-semibold">{{ __('Sent by') }}</th>
                    <th class="px-4 py-2 font-semibold">{{ $trendOver }}</th>
                    <th class="px-4 py-2"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-rule bg-surface">
                @foreach ($indicators->groupBy(fn ($i) => $i->section() ?? '') as $section => $group)
                    @if ($section !== '')
                        <tr class="bg-surface-sunk/50"><td colspan="5" class="px-4 py-1.5 text-xs font-semibold uppercase tracking-wide text-ink-muted">{{ $section }}</td></tr>
                    @endif
                    @foreach ($group as $ind)
                        @php
                            $t = $totals[$ind->id] ?? null;
                            // Averaging a rate is meaningless when facilities differ in size: show the range instead.
                            $isRate = $ind->value_type === 'number';
                        @endphp
                        <tr class="{{ $focus?->id === $ind->id ? 'bg-accent/5' : '' }}">
                            <td class="px-4 py-2 text-ink-soft">
                                {{ $ind->name() }}
                                @if ($often = \App\Support\FormCalendar::word($ind->frequency ?? 'monthly'))
                                    <span class="ml-1 rounded bg-surface-sunk px-1.5 py-0.5 text-[11px] text-ink-muted">{{ $often }}</span>
                                @endif
                                @if ($t && $t['by'])
                                    <details class="mt-1 text-xs">
                                        <summary class="cursor-pointer text-ink-muted">{{ __('by :what', ['what' => $ind->breakdownText()]) }}</summary>
                                        @include('body.indicators.partials.breakdown', ['by' => $t['by'], 'indicator' => $ind, 'show' => $show])
                                    </details>
                                @endif
                            </td>
                            <td class="px-4 py-2 text-right font-semibold tabular-nums" data-label="{{ __('Total') }}">
                                @if ($ind->value_type === 'option')
                                    <span class="text-xs font-normal text-ink-soft">
                                        @forelse ($t['options'] ?? [] as $code => $n)
                                            {{ $ind->optionName($code) }} <span class="font-semibold tabular-nums text-ink">{{ $n }}</span>@if (! $loop->last) · @endif
                                        @empty
                                            —
                                        @endforelse
                                    </span>
                                @elseif ($isRate)
                                    <span class="text-xs font-normal text-ink-muted">{{ __('per :one', $w) }}</span>
                                @else
                                    {{ $t ? $show($t['total']) : '—' }}
                                @endif
                            </td>
                            <td class="px-4 py-2 text-right tabular-nums text-ink-muted" data-label="{{ __('Sent by') }}"><span>
                                {{ $t ? $t['reported'] : ($schools && ! $ind->isDue($period) ? __('not asked for then') : 0) }}
                                @if ($t && $t['missing'])
                                    <span class="block text-xs text-amber-800">{{ __(':n not recorded', ['n' => $t['missing']]) }}</span>
                                @endif
                                @if ($t && $t['not_applicable'])
                                    <span class="block text-xs">{{ __('does not apply to :n', ['n' => $t['not_applicable']]) }}</span>
                                @endif
                            </span></td>
                            <td class="px-4 py-2" data-label="{{ $trendOver }}"><x-sparkline :series="$trends[$ind->id]" :label="$ind->name()" /></td>
                            <td class="px-4 py-2 text-right"><a href="{{ route('body.indicators.results', ['dataset' => $dataset, 'period' => $period, 'indicator' => $ind->id]) }}#one-by-one" class="text-xs text-accent hover:underline">{{ __('By :one', $w) }}</a></td>
                        </tr>
                    @endforeach
                @endforeach
            </tbody>
        </table>
    </div>

    @if ($levels->count() > 1)
        <section class="mb-8">
            <h2 class="mb-2 font-serif text-lg text-ink">{{ __('By level') }}</h2>
            <div class="overflow-x-auto rounded border border-rule">
                <table class="min-w-full divide-y divide-rule text-sm">
                    <thead class="bg-surface-sunk text-left text-xs uppercase tracking-wide text-ink-muted">
                        <tr>
                            <th class="px-4 py-2 font-semibold">{{ __(':Line', $w) }}</th>
                            @foreach ($levels as $level)
                                <th class="px-4 py-2 text-right font-semibold">{{ $level->name }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-rule bg-surface">
                        @foreach ($indicators->where('value_type', 'integer') as $ind)
                            <tr>
                                <td class="px-4 py-2 text-ink-soft">{{ $ind->name() }}</td>
                                @foreach ($levels as $level)
                                    <td class="px-4 py-2 text-right tabular-nums">{{ isset($level->totals[$ind->id]) ? $show($level->totals[$ind->id]['total']) : '—' }}</td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif

    @if ($focus)
        <section id="one-by-one" class="scroll-mt-4">
            <h2 class="mb-2 font-serif text-lg text-ink">{{ __(':name, :one by :one', ['name' => $focus->name()] + $w) }}</h2>
            <div class="overflow-x-auto rounded border border-rule">
                <table class="min-w-full divide-y divide-rule text-sm">
                    <thead class="bg-surface-sunk text-left text-xs uppercase tracking-wide text-ink-muted">
                        <tr>
                            <th class="px-4 py-2 font-semibold">{{ __(':One', $w) }}</th>
                            <th class="px-4 py-2 text-right font-semibold">{{ $when }}</th>
                            <th class="px-4 py-2 font-semibold">{{ __('How it was sent') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-rule bg-surface">
                        @foreach ($institutions as $institution)
                            @php $v = $byFacility->get($institution->id); @endphp
                            <tr>
                                <td class="px-4 py-2 text-ink-soft">{{ $institution->name }}</td>
                                <td class="px-4 py-2 text-right tabular-nums">
                                    @if (! $v)
                                        <span class="text-xs italic text-ink-muted">{{ __('not reported') }}</span>
                                    @elseif ($v->option !== null)
                                        <span class="font-semibold">{{ $focus->optionName($v->option) }}</span>
                                    @elseif ($v->value === null)
                                        <span class="text-xs italic text-amber-800">{{ $v->reason === 'not_applicable' ? __('does not apply') : __('not recorded') }}</span>
                                    @else
                                        <span class="font-semibold">{{ $show($v->value) }}</span>
                                        @if ($v->by)
                                            @include('body.indicators.partials.breakdown', ['by' => $v->by, 'indicator' => $focus, 'show' => $show])
                                        @endif
                                    @endif
                                </td>
                                <td class="px-4 py-2 text-xs text-ink-muted">{{ $v ? ($v->source === 'auto' ? __('counted from its records') : __('typed in')) : '' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif
@endsection
