@extends('layouts.console')

@php
    $month = period_text($period);
    $yearStart = period_text($statement['fiscal_start']);
    $income = $statement['sections']['income'];
    $spending = $statement['sections']['expenditure'];
    $classNames = $institution->accountClassNames();
@endphp

@section('title', __('The year so far'))
@section('subtitle', $institution->name . ' · ' . (in_array($institution->type, \EdutrustPay\Contract\Capability::WITHOUT_PUPILS, true) ? __('financial year starting :month', ['month' => $yearStart]) : __('school year starting :month', ['month' => $yearStart])))

@section('header-actions')
    <x-month-picker :period="$period" :options="$history" />

    <a href="{{ route('body.institutions.monthly', [$institution, $period]) }}"
       class="rounded border border-rule-strong px-3 py-1.5 text-sm font-medium hover:bg-surface-sunk">
        {{ __('Everything sent for :month', ['month' => $month]) }}
    </a>

    <x-print-button />
@endsection

@section('content')

    <x-breadcrumb :items="[
        __('All :many', ['many' => institution_words()['many']]) => route('body.institutions.index'),
        $institution->name => route('body.institutions.show', ['institution' => $institution, 'period' => $period]),
        __('The year so far') => null,
    ]" />

    {{--
        The months added up, in the columns the school's own bursar reads every
        month: this month, the months before it, and the year so far. Inventing a
        different layout would mean the body and the school discussing the same
        year in two vocabularies. The budget lives on the budget sheet, which the
        school sends separately and which carries its real budget lines.

        Which months arrived comes first, above any total: the school's own books
        always have every month, the console may not, and a year-so-far that
        quietly skipped a month would be a confident wrong number.
    --}}
    @php
        $elapsed = count($statement['elapsed']);
        // In the totals, and not the whole of their month.
        $inPart = array_filter([...array_column($statement['parts']->all(), 'period'), $statement['running']]);
        $ownStart = $institution->fiscal_year_start_month;
        $budgetStart = $ownStart ? $institution->budgetYearStartMonth() : null;
    @endphp

    @if ($ownStart && $budgetStart && $ownStart !== $budgetStart)
        {{-- The same words as on the school's set-up page, where the setting is. --}}
        <div class="mb-4 rounded border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900">
            {{ __('Its year is set to start in :own, but its budget year starts in :budget. "The year so far" adds up from :own, the budget sheet from :budget. If the budget year is right, clear "Its year starts in" on Edit.', [
                'own' => \Carbon\Carbon::create(null, $ownStart, 1)->translatedFormat('F'),
                'budget' => \Carbon\Carbon::create(null, $budgetStart, 1)->translatedFormat('F'),
            ]) }}
            @can('institution.update')
                <a href="{{ route('body.manage.institutions.edit', $institution) }}" class="no-print whitespace-nowrap font-medium underline underline-offset-2">{{ __('Open Edit') }}</a>
            @endcan
        </div>
    @endif

    @if ($statement['sends_ledger'] || $statement['arrived'] === [])
    <div class="mb-4 rounded border-l-4 px-4 py-3 text-sm
                {{ $statement['complete'] ? 'border-emerald-400 bg-emerald-50 text-emerald-900' : 'border-amber-400 bg-amber-50 text-amber-900' }}">
        <p class="font-medium">{{ $annual->coverageStatement($elapsed, $statement['missing'], $statement['without_ledger'], count($inPart)) }}</p>
        <x-part-months :parts="$statement['parts']" class="mt-1" />
        @if ($statement['running'])
            <p class="mt-1">{{ __(':month is still running, so its amounts are not final.', ['month' => period_text($statement['running'])]) }}</p>
        @endif

        @if ($statement['missing'] !== [])
            <p class="mt-1 text-xs">
                {{ __('The totals below leave those months out. They are missing, not zero: the real income and spending are likely to be higher than shown, and the result can be higher or lower.') }}
            </p>
        @endif
    </div>
    @endif

    {{-- The year at a glance. A month that arrived opens that month. --}}
    <div class="mb-2 flex flex-wrap gap-1.5">
        @foreach ($statement['months'] as $m)
            @php
                $label = \Carbon\Carbon::createFromFormat('!Y-m', $m)->translatedFormat('M Y');
                $isFuture = $m > $statement['period'];
                $isMissing = in_array($m, $statement['missing'], true);
                $isPartial = in_array($m, $statement['without_ledger'], true);
            @endphp

            @if ($isFuture)
                <span class="rounded border border-dashed border-rule px-2 py-1 text-xs text-ink-muted opacity-60"
                      title="{{ __('Still to come') }}">{{ $label }}</span>
            @elseif ($isPartial)
                <a href="{{ route('body.institutions.monthly', [$institution, $m]) }}" class="rounded border border-amber-300 bg-amber-50 px-2 py-1 text-xs font-medium text-amber-900 underline decoration-dotted underline-offset-2 hover:bg-amber-100"
                   title="{{ __('A report came for this month, without income and spending. Open it.') }}">{{ $label }}</a>
            @elseif ($isMissing)
                <span class="rounded border border-amber-300 bg-amber-50 px-2 py-1 text-xs font-medium text-amber-900"
                      title="{{ __('Nothing arrived for this month') }}">{{ $label }}</span>
            @elseif (in_array($m, $inPart, true))
                <a href="{{ route('body.institutions.monthly', [$institution, $m]) }}"
                   @class(['rounded border border-amber-300 bg-amber-50 px-2 py-1 text-xs font-medium text-amber-900 hover:bg-amber-100', 'ring-2 ring-amber-500' => $m === $period])
                   title="{{ $m === $statement['running'] ? __('Still running: open what was sent so far') : __('Only part of this month arrived: open what was sent') }}">{{ $label }} ½</a>
            @else
                <a href="{{ route('body.institutions.monthly', [$institution, $m]) }}"
                   @class([
                       'rounded border px-2 py-1 text-xs font-medium',
                       'border-emerald-300 bg-emerald-50 text-emerald-900 hover:bg-emerald-100',
                       'ring-2 ring-emerald-500' => $m === $period,
                   ])
                   title="{{ __('Arrived: open everything sent for this month') }}">{{ $label }}</a>
            @endif
        @endforeach
    </div>
    <p class="mb-8 text-xs text-ink-muted">{{ $statement['without_ledger'] !== []
        ? __('Green arrived (click to open it). Amber is not in the totals: no report came, or, where it is underlined, one came without income and spending. Dashed is still to come.')
        : __('Green arrived (click to open it), amber is missing, dashed is still to come.') }}@if ($inPart) {{ __('½ is in the totals, but is not the whole month.') }}@endif</p>

    @if (! $statement['sends_ledger'] && $statement['arrived'] !== [])
        <p class="rounded border border-dashed border-rule-strong bg-surface px-4 py-6 text-center text-sm italic text-ink-muted">
            {{ __(':school sends its monthly report but not its income and spending, so there is nothing here to add up. That is missing information, not a year of zeroes.', institution_words_for($institution->type ?? null) +  ['school' => $institution->name]) }}
        </p>
    @elseif ($statement['arrived'] === [])
        <p class="rounded border border-dashed border-rule-strong bg-surface px-4 py-6 text-center text-sm italic text-ink-muted">
            {{ __('Nothing has arrived for this year yet.') }}
        </p>
    @else
        {{-- The year in three numbers, before the detail. --}}
        @php
            $net = (float) $income['totals']->cumulative->value() - (float) $spending['totals']->cumulative->value();
        @endphp
        <div class="mb-8 grid gap-4 sm:grid-cols-3">
            <div class="rounded border border-rule bg-surface p-4">
                <p class="text-xs uppercase tracking-wide text-ink-muted">{{ __('Income so far') }}</p>
                <p class="mt-1 text-xl font-semibold tabular-nums">{{ money_text($income['totals']->cumulative->value()) }}</p>
            </div>
            <div class="rounded border border-rule bg-surface p-4">
                <p class="text-xs uppercase tracking-wide text-ink-muted">{{ __('Spending so far') }}</p>
                <p class="mt-1 text-xl font-semibold tabular-nums">{{ money_text($spending['totals']->cumulative->value()) }}</p>
            </div>
            <div class="rounded border border-rule bg-surface p-4">
                <p class="text-xs uppercase tracking-wide text-ink-muted">{{ __('Income less spending so far') }}</p>
                <p class="mt-1 text-xl font-semibold tabular-nums {{ $net < 0 ? 'text-rose-700' : '' }}">{{ money_text($net) }}</p>
            </div>
        </div>

        @foreach ([['income', __('Income')], ['expenditure', __('Spending')]] as [$key, $heading])
            @php
                $section = $statement['sections'][$key];
                // None of the earlier months came: there is no sum of them to give, not a sum of nought.
                $noEarlier = $section['brought_months'] > 0 && count($section['brought_missing']) === $section['brought_months'];
                $earlier = fn ($money) => $noEarlier ? __('not sent') : money_text($money->value());
            @endphp

            <section class="mb-8">
                <h2 class="mb-3 font-serif text-lg text-ink">{{ $heading }}</h2>

                @if (empty($section['rows']))
                    <p class="rounded border border-dashed border-rule-strong bg-surface px-4 py-6 text-center text-sm italic text-ink-muted">
                        {{ $statement['missing'] === [] ? __('None recorded so far this year.') : __('None recorded in the months that arrived.') }}
                    </p>
                @else
                    <div class="overflow-x-auto rounded border border-rule bg-surface">
                        <table class="stack min-w-full text-sm">
                            <thead>
                                <tr class="border-b border-rule bg-surface-sunk text-left text-xs uppercase tracking-wide text-ink-muted">
                                    <th class="px-4 py-2 font-semibold">{{ __('Account class') }}</th>
                                    <th class="px-4 py-2 text-right font-semibold">{{ $month }}</th>
                                    <th class="px-4 py-2 text-right font-semibold">{{ __('Earlier months') }}</th>
                                    <th class="px-4 py-2 text-right font-semibold">{{ __('Year so far') }}</th>
                                </tr>
                            </thead>

                            <tbody class="divide-y divide-rule">
                                @foreach ($section['rows'] as $row)
                                    <tr>
                                        <td class="px-4 py-2 text-ink-soft">{{ class_label($row->group, $classNames[$row->group] ?? null) }}</td>
                                        <td class="px-4 py-2 text-right" data-label="{{ $month }}"><x-figure :figure="$row->month" /></td>
                                        <td class="px-4 py-2 text-right tabular-nums {{ $noEarlier ? 'italic text-ink-muted' : 'text-ink-soft' }}" data-label="{{ __('Earlier months') }}">{{ $earlier($row->brought) }}</td>
                                        <td class="px-4 py-2 text-right font-medium tabular-nums" data-label="{{ __('Year so far') }}">{{ money_text($row->cumulative->value()) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>

                            <tfoot>
                                <tr class="border-t-2 border-rule-strong font-semibold">
                                    <td class="px-4 py-2">{{ __('Total') }}</td>
                                    <td class="px-4 py-2 text-right" data-label="{{ $month }}"><x-figure :figure="$section['totals']->month" /></td>
                                    <td class="px-4 py-2 text-right tabular-nums {{ $noEarlier ? 'font-normal italic text-ink-muted' : '' }}" data-label="{{ __('Earlier months') }}">{{ $earlier($section['totals']->brought) }}</td>
                                    <td class="px-4 py-2 text-right tabular-nums" data-label="{{ __('Year so far') }}">{{ money_text($section['totals']->cumulative->value()) }}</td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>

                    @if (! empty($section['brought_missing']))
                        <p class="mt-2 text-xs italic text-amber-700">
                            {{ __('"Earlier months" covers :n of the :total months before :month. Not in it: :missing.', [
                                'n' => $section['brought_months'] - count($section['brought_missing']),
                                'total' => $section['brought_months'],
                                'month' => $month,
                                'missing' => implode(', ', array_map('period_text', $section['brought_missing'])),
                            ]) }}
                        </p>
                    @endif
                @endif
            </section>
        @endforeach
    @endif

    <p class="border-t border-rule pt-4 text-xs text-ink-muted">
        {{ __('Added up from the monthly reports this :one sent, not read from its books.', institution_words_for($institution->type ?? null)) }}
        {{ __('Account classes are OHADA classes as the :one uses them: 70 to 79 income, 60 to 69 spending. The names are the :one\'s own, from its chart of accounts.', institution_words_for($institution->type ?? null)) }}
        @can('daybook.view')
            {{ __('For what the money actually was, open the') }}
            <a href="{{ route('body.institutions.daybook', ['institution' => $institution, 'period' => $period]) }}" class="underline hover:text-ink">{{ __('daybook') }}</a>;
        @endcan
        {{ __('for the budget against spending, the') }}
        <a href="{{ route('body.institutions.budget', ['institution' => $institution, 'period' => $period]) }}" class="underline hover:text-ink">{{ __('budget sheet') }}</a>.
    </p>

@endsection
