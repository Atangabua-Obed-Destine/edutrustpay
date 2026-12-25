@extends('layouts.console')

@section('title', __(':name budget sheet', ['name' => $institution->name]))
@section('subtitle', __('Up to the end of :month', ['month' => period_text($period)]))

@section('header-actions')
    <x-print-button />
    @if ($sheet)
        <a href="{{ route('body.institutions.budget.xlsx', ['institution' => $institution, 'period' => $period]) }}"
           class="no-print inline-flex items-center gap-1.5 rounded border border-rule-strong px-3 py-1.5 text-sm font-medium hover:bg-surface-sunk">{{ __('Download for Excel') }}</a>
    @endif
    <x-month-picker :period="$period" :options="$periods" />
@endsection

@php
    $sectionNames = ['income' => __('Income'), 'expenditure' => __('Expenditure'), 'capital' => __('Capital'), \App\Services\BudgetDaybookCheck::OTHER => \App\Services\BudgetDaybookCheck::otherHeading()];
@endphp

@section('content')

    <x-breadcrumb :items="[__('All :many', ['many' => institution_words()['many']]) => route('body.institutions.index'), $institution->name => route('body.institutions.show', ['institution' => $institution, 'period' => $period]), __('Budget sheet') => null]" />

    @if (! $sheet)
        <div class="rounded border border-dashed border-rule-strong bg-surface p-8 text-center">
            <p class="text-sm font-medium text-ink">{{ __(':name has not sent a budget sheet for :month', ['name' => $institution->name, 'month' => period_text($period)]) }}</p>
            <p class="mx-auto mt-1 max-w-xl text-sm text-ink-muted">{{ __('Either no budget covers this month in its system, or nothing has arrived here yet.') }}</p>
        </div>
    @else
        <div class="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <div class="rounded border border-rule bg-surface p-4">
                <p class="text-xs uppercase tracking-wide text-ink-muted">{{ __('Budget year') }}</p>
                <p class="mt-1 text-lg font-semibold text-ink">{{ $sheet->budget_title }}</p>
                <p class="text-xs text-ink-muted">{{ $sheet->budget_starts->translatedFormat('j F Y') }} – {{ $sheet->budget_ends->translatedFormat('j F Y') }}</p>
            </div>
            <div class="rounded border border-rule bg-surface p-4">
                <p class="text-xs uppercase tracking-wide text-ink-muted">{{ __('Year gone') }}</p>
                <p class="mt-1 text-2xl font-semibold tabular-nums text-ink">{{ $sheet->yearGoneShare() }}%</p>
            </div>
            <div class="rounded border border-rule bg-surface p-4">
                <p class="text-xs uppercase tracking-wide text-ink-muted">{{ __('Spending budget used') }}</p>
                <p class="mt-1 text-2xl font-semibold tabular-nums {{ $sheet->spentShare() !== null && $sheet->spentShare() > $sheet->yearGoneShare() + 10 ? 'text-rose-700' : 'text-ink' }}">{{ $sheet->spentShare() !== null ? $sheet->spentShare().'%' : '—' }}</p>
                <p class="text-xs text-ink-muted">{{ (float) $sheet->expenditure_budget > 0 ? money_text($sheet->expenditure_to_date).' '.__('of').' '.money_text($sheet->expenditure_budget) : __(':amount spent, nothing budgeted', ['amount' => money_text($sheet->expenditure_to_date)]) }}</p>
            </div>
            <div class="rounded border border-rule bg-surface p-4">
                <p class="text-xs uppercase tracking-wide text-ink-muted">{{ __('Budgeted income received') }}</p>
                <p class="mt-1 text-2xl font-semibold tabular-nums text-ink">{{ $sheet->receivedShare() !== null ? $sheet->receivedShare().'%' : '—' }}</p>
                <p class="text-xs text-ink-muted">{{ (float) $sheet->income_budget > 0 ? money_text($sheet->income_to_date).' '.__('of').' '.money_text($sheet->income_budget) : __(':amount received, nothing budgeted', ['amount' => money_text($sheet->income_to_date)]) }}</p>
            </div>
        </div>

        @if ((float) $sheet->expenditure_budget == 0.0 && (float) $sheet->income_budget == 0.0)
            <p class="mb-4 rounded border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
                {{ __('This budget has no amounts allocated yet, so spending can be seen but not measured against a plan.') }}
            </p>
        @endif

        {{-- The sheet adds up its lines, so money booked to none of them is not in it. The daybook of the same months has it. --}}
        @if ($daybook?->state === \App\Services\BudgetDaybookCheck::DIFFER)
            <div class="mb-6 max-w-4xl rounded border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
                @foreach (\App\Services\BudgetDaybookCheck::differences($daybook) as $side)
                    <p class="{{ $loop->first ? '' : 'mt-1' }}">{{ \App\Services\BudgetDaybookCheck::sentence($side, $institution->name) }}</p>
                @endforeach
            </div>
        @elseif ($daybook?->state === \App\Services\BudgetDaybookCheck::UNKNOWN && $daybook->months_sent < $daybook->months)
            <p class="mb-6 max-w-4xl text-sm text-ink-muted">{{ __('This sheet cannot be checked against the daybook: the daybook arrived for :sent of the :months months since the budget year began.', ['sent' => $daybook->months_sent, 'months' => $daybook->months]) }}</p>
        @endif

        @foreach (collect($document['lines'])->groupBy('section') as $section => $lines)
            @if ($section === \App\Services\BudgetDaybookCheck::OTHER)
            {{-- Not budget lines: what leads from the lines above to the money that moved. No budget to hold them against. --}}
            <section class="mb-6">
                <h2 class="mb-1 text-sm font-semibold uppercase tracking-wide text-ink-muted">{{ $sectionNames[$section] }}</h2>
                @php [$what, $which, $signs, $sum] = \App\Services\BudgetDaybookCheck::otherExplained(); @endphp
                <p class="mb-2 max-w-4xl text-sm text-ink-soft">{{ $what }} {{ $which }}</p>
                <div class="print-wide overflow-x-auto rounded border border-rule">
                    <table class="stack min-w-full divide-y divide-rule text-sm">
                        <thead class="bg-surface-sunk text-left text-xs uppercase tracking-wide text-ink-muted">
                            <tr>
                                <th class="px-4 py-2 font-semibold">{{ __('What it is') }}</th>
                                <th class="px-4 py-2 text-right font-semibold">{{ __('This month') }}</th>
                                <th class="px-4 py-2 text-right font-semibold">{{ __('So far') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-rule bg-surface">
                            @foreach ($lines as $line)
                                <tr @class(['bg-surface-sunk font-semibold' => $line['heading']])>
                                    <td class="px-4 py-2 {{ $line['heading'] ? 'text-ink' : 'text-ink-soft sm:pl-8' }}">{{ $line['name'] }}</td>
                                    <td data-label="{{ __('This month') }}" class="whitespace-nowrap px-4 py-2 text-right tabular-nums">{{ money_text($line['month']) }}</td>
                                    <td data-label="{{ __('So far') }}" class="whitespace-nowrap px-4 py-2 text-right tabular-nums">{{ money_text($line['to_date']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                        @isset($document['totals'][$section])
                            <tfoot class="border-t-2 border-rule-strong bg-surface-sunk font-medium">
                                <tr>
                                    <td class="px-4 py-2">{{ __('Total') }}</td>
                                    <td data-label="{{ __('This month') }}" class="whitespace-nowrap px-4 py-2 text-right tabular-nums">{{ money_text($document['totals'][$section]['month']) }}</td>
                                    <td data-label="{{ __('So far') }}" class="whitespace-nowrap px-4 py-2 text-right tabular-nums">{{ money_text($document['totals'][$section]['to_date']) }}</td>
                                </tr>
                            </tfoot>
                        @endisset
                    </table>
                </div>
                <p class="mt-2 max-w-4xl text-xs text-ink-muted">{{ $signs }} {{ $sum }}</p>
            </section>
            @continue
            @endif
            <section class="mb-6">
                <h2 class="mb-2 text-sm font-semibold uppercase tracking-wide text-ink-muted">{{ $sectionNames[$section] ?? ucfirst($section) }}</h2>
                <div class="print-wide overflow-x-auto rounded border border-rule">
                    <table class="stack min-w-full divide-y divide-rule text-sm">
                        <thead class="bg-surface-sunk text-left text-xs uppercase tracking-wide text-ink-muted">
                            <tr>
                                <th class="px-4 py-2 font-semibold">{{ __('Line') }}</th>
                                <th class="px-4 py-2 text-right font-semibold">{{ __('Budget') }}</th>
                                <th class="px-4 py-2 text-right font-semibold">{{ __('This month') }}</th>
                                <th class="px-4 py-2 text-right font-semibold">{{ __('So far') }}</th>
                                <th class="px-4 py-2 text-right font-semibold">{{ $section === 'income' ? __('Still to come') : __('Left') }}</th>
                                <th class="px-4 py-2 text-right font-semibold">{{ $section === 'income' ? __('Received') : __('Used') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-rule bg-surface">
                            @foreach ($lines as $line)
                                @php
                                    $budget = (float) $line['budget'];
                                    $soFar = (float) $line['to_date'];
                                    $used = $budget > 0 ? (int) round($soFar / $budget * 100) : null;
                                    $over = $section !== 'income' && $budget > 0 && $soFar > $budget;
                                    $unplanned = $section !== 'income' && $budget == 0.0 && $soFar > 0;
                                    // On a phone a line with neither budget nor money says so once, not five times.
                                    $empty = $budget == 0.0 && $soFar == 0.0 && (float) $line['month'] == 0.0;
                                    $skip = $empty ? 'stack-skip' : '';
                                @endphp
                                <tr @class(['bg-surface-sunk font-semibold' => $line['heading'], 'bg-rose-50' => ! $line['heading'] && ($over || $unplanned)])>
                                    <td class="px-4 py-2 {{ $line['heading'] ? 'text-ink' : 'text-ink-soft sm:pl-8' }}">
                                        @if ($line['code'])<span class="mr-2 text-xs text-ink-muted">{{ $line['code'] }}</span>@endif{{ $line['name'] }}
                                        @if ($over)<span class="ml-2 text-xs font-medium text-rose-700">{{ __('over budget') }}</span>@endif
                                        @if ($unplanned)<span class="ml-2 text-xs font-medium text-rose-700">{{ __('spent with no budget') }}</span>@endif
                                        @if ($empty)<span class="block text-xs font-normal text-ink-muted sm:hidden print:hidden">{{ __('Nothing budgeted, nothing recorded') }}</span>@endif
                                    </td>
                                    <td data-label="{{ __('Budget') }}" class="{{ $skip }} px-4 py-2 text-right tabular-nums">{{ money_text($line['budget']) }}</td>
                                    <td data-label="{{ __('This month') }}" class="{{ $skip }} px-4 py-2 text-right tabular-nums">{{ money_text($line['month']) }}</td>
                                    <td data-label="{{ __('So far') }}" class="{{ $skip }} px-4 py-2 text-right tabular-nums">{{ money_text($line['to_date']) }}</td>
                                    <td data-label="{{ $section === 'income' ? __('Still to come') : __('Left') }}" class="{{ $budget > 0 ? '' : 'stack-skip' }} px-4 py-2 text-right tabular-nums {{ $budget - $soFar < 0 && $section !== 'income' ? 'text-rose-700' : '' }}">@if ($budget > 0 && $section === 'income' && $soFar > $budget)<span class="text-emerald-700">{{ __(':amount more than budgeted', ['amount' => money_text($soFar - $budget)]) }}</span>@else{{ $budget > 0 ? money_text($budget - $soFar) : '—' }}@endif</td>
                                    <td data-label="{{ $section === 'income' ? __('Received') : __('Used') }}" class="{{ $used !== null ? '' : 'stack-skip' }} px-4 py-2 text-right tabular-nums text-ink-muted">{{ $used !== null ? $used.'%' : '—' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                        @isset($document['totals'][$section])
                            <tfoot class="border-t-2 border-rule-strong bg-surface-sunk font-medium">
                                <tr>
                                    <td class="px-4 py-2">{{ __('Total') }}</td>
                                    <td data-label="{{ __('Budget') }}" class="px-4 py-2 text-right tabular-nums">{{ money_text($document['totals'][$section]['budget']) }}</td>
                                    <td data-label="{{ __('This month') }}" class="px-4 py-2 text-right tabular-nums">{{ money_text($document['totals'][$section]['month']) }}</td>
                                    <td data-label="{{ __('So far') }}" class="px-4 py-2 text-right tabular-nums">{{ money_text($document['totals'][$section]['to_date']) }}</td>
                                    <td data-label="{{ $section === 'income' ? __('Still to come') : __('Left') }}" class="px-4 py-2 text-right tabular-nums">{{ (float) $document['totals'][$section]['budget'] > 0 ? money_text((float) $document['totals'][$section]['budget'] - (float) $document['totals'][$section]['to_date']) : '—' }}</td>
                                    <td></td>
                                </tr>
                            </tfoot>
                        @endisset
                    </table>
                </div>
            </section>
        @endforeach

        <p class="text-xs text-ink-muted">
            {{ __('Amounts are in :currency. This is :name\'s own budget sheet, sent on :date. A heading\'s figures include the lines under it.', ['currency' => $sheet->currency, 'name' => $institution->name, 'date' => local_time($sheet->received_at, 'j F Y')]) }}
        </p>
    @endif

@endsection
