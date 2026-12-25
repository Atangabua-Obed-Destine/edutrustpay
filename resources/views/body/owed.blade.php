@extends('layouts.console')

@section('title', __('What is owed'))
@section('subtitle', __('At the end of :month', ['month' => period_text($period)]).($filter->isOn() ? ' · '.$filter->label() : ''))

@section('header-actions')
    <x-print-button />
    @can('consolidation.export')
        <a href="{{ route('body.owed.xlsx', ['period' => $period] + $filter->query()) }}"
           class="no-print inline-flex items-center gap-1.5 rounded border border-rule-strong px-3 py-1.5 text-sm font-medium hover:bg-surface-sunk">{{ __('Download for Excel') }}</a>
    @endcan
    <x-month-picker :period="$period" />
@endsection

@php
    $words = institution_words();
    $sends = $rows->where('sends', true)->values();
    $silent = $rows->where('sends', false)->groupBy(fn ($row) => $row->receivables_total->label())->map(fn ($set) => $set->map(fn ($row) => $row->institution->name)->all());
    // Fees of the year are part of what is owed in all: more of them than of that is a mistake somewhere.
    $feesAbove = $sends->filter(fn ($row) => $row->fees_owed->hasValue() && $row->receivables_total->hasValue()
        && (float) $row->fees_owed->money()->value() - (float) $row->receivables_total->money()->value() >= 1)->map(fn ($row) => $row->institution->name);
    // The columns, and the heading each sits under.
    $groups = [
        __('Owed to the :one', $words) => [
            'receivables_total' => __('In all'), 'fees_owed' => __('Of which fees for this school year'), 'receivables_0_30' => __('Up to 30 days'), 'receivables_31_60' => __('31 to 60'), 'receivables_61_90' => __('61 to 90'), 'receivables_90_plus' => __('Over 90 days'),
        ],
        __('Owed by the :one', $words) => ['payables_total' => __('In all'), 'payables_90_plus' => __('Over 90 days')],
        __('Staff') => ['staff_cost' => __('Pay in the month'), 'statutory_liabilities' => __('Tax and social insurance not yet paid over')],
    ];
@endphp

@section('content')

    <p class="mb-4 max-w-3xl text-sm text-ink-soft">
        {{ __('A row for each :one: what it was owed and for how long, what it owed to suppliers and others, what it paid its staff through payroll, and the tax and social insurance it had kept back and not yet paid over.', $words) }}
    </p>

    <x-institution-filter :filter="$filter" />

    @if ($sends->isEmpty())
        <div class="rounded border border-dashed border-rule-strong bg-surface p-8 text-center">
            <p class="text-sm font-medium text-ink">{{ __('No :one sent any of these figures for :month.', $words + ['month' => period_text($period)]) }}</p>
            <p class="mt-1 text-sm text-ink-muted">{{ __('That does not mean nothing is owed. Nothing has arrived here yet.') }}</p>
        </div>
    @else
        <x-part-months :parts="$parts" class="mb-4" />
        <div class="print-wide overflow-x-auto rounded border border-rule">
            <table class="stack min-w-full divide-y divide-rule text-sm">
                <thead class="bg-surface-sunk text-left text-xs uppercase tracking-wide text-ink-muted">
                    <tr>
                        <th rowspan="2" class="px-3 py-2 align-bottom font-semibold">{{ __(':One', $words) }}</th>
                        @foreach ($groups as $heading => $columns)
                            <th colspan="{{ count($columns) }}" class="border-l border-rule px-3 pt-2 text-center font-semibold">{{ $heading }}</th>
                        @endforeach
                    </tr>
                    <tr>
                        @foreach ($groups as $columns)
                            @foreach ($columns as $label)
                                <th class="{{ $loop->first ? 'border-l border-rule' : '' }} px-3 pb-2 text-right align-bottom font-semibold">{{ $label }}</th>
                            @endforeach
                        @endforeach
                    </tr>
                </thead>
                <tbody class="divide-y divide-rule bg-surface">
                    @foreach ($sends as $row)
                        <tr>
                            <td class="px-3 py-2"><a href="{{ route('body.institutions.monthly', [$row->institution, $period]) }}" class="font-medium text-ink hover:underline">{{ $row->institution->name }}</a></td>
                            @foreach ($groups as $heading => $columns)
                                @foreach ($columns as $column => $label)
                                    @php $figure = $row->{$column}; $old = str_ends_with($column, '90_plus') || $column === 'statutory_liabilities'; @endphp
                                    <td data-label="{{ $column === 'statutory_liabilities' ? __('Tax and insurance to pay over') : $heading.', '.mb_strtolower($label) }}" class="{{ $loop->first ? 'border-rule sm:border-l' : '' }} px-3 py-2 text-right tabular-nums {{ $figure->hasValue() ? 'whitespace-nowrap' : '' }} {{ $old && $figure->hasValue() && ! $figure->money()->isZero() ? 'font-semibold text-amber-800' : '' }}">
                                        @if ($figure->hasValue())
                                            {{ $figure->formatted() }}
                                        @else
                                            <span class="text-xs italic text-ink-muted">{{ $figure->label() }}</span>
                                        @endif
                                    </td>
                                @endforeach
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
                @if ($sends->count() > 1)
                    <tfoot class="border-t-2 border-rule-strong bg-surface-sunk font-medium">
                        <tr>
                            <td class="px-3 py-2 text-ink">{{ __('Total') }}</td>
                            @foreach ($groups as $heading => $columns)
                                @foreach ($columns as $column => $label)
                                    <td data-label="{{ $column === 'statutory_liabilities' ? __('Tax and insurance to pay over') : $heading.', '.mb_strtolower($label) }}" class="{{ $loop->first ? 'border-rule sm:border-l' : '' }} px-3 py-2 text-right tabular-nums">
                                        <div><span class="whitespace-nowrap">{{ $totals[$column]->hasFigures() ? $totals[$column]->formatted() : __('not sent') }}</span>
                                        <span class="block text-xs font-normal text-ink-muted">{{ __('from :n of :total', ['n' => $totals[$column]->coveredCount(), 'total' => $totals[$column]->total_sources()]) }}</span></div>
                                    </td>
                                @endforeach
                            @endforeach
                        </tr>
                    </tfoot>
                @endif
            </table>
        </div>
        <p class="mt-2 max-w-4xl text-xs text-ink-muted">
            {{ __('Amounts are in :currency.', ['currency' => config('platform.currency')]) }}
            {{ trans_choice('{1}A figure that was not sent is in no total.|[0,*]Each total says how many of the :total :many it adds up: one that did not send a figure is not in it.', $counted, $words + ['total' => $counted]) }}
            {{ __('Staff pay counts payroll only; salaries recorded as ordinary spending are not in it.', $words) }}
        </p>
        <p class="mt-2 max-w-4xl text-sm text-ink-soft">
            {{ __('What is owed in all comes from the books of :a_one, and can hold fees of earlier years and other debts. The fees for this school year come from its fee records, so the two can differ. When the difference is large, ask the :one what makes it up.', $words) }}
            @if ($feesAbove->isNotEmpty())
                {{ __('At :names the fees for this school year are more than all that is owed in the books, which cannot both be right.', ['names' => $feesAbove->implode(', ')]) }}
            @endif
        </p>

        @if ($silent->isNotEmpty())
            <div class="mt-6 rounded border border-rule bg-surface px-4 py-3">
                <p class="text-sm font-medium text-amber-700">{{ __(':count of :total :many sent none of these figures for :month.', institution_words_of($counted, $words) + ['count' => $counted - $sends->count(), 'total' => $counted, 'month' => period_text($period)]) }} {{ \App\Support\FigureAggregate::settingUpText($rows->count() - $counted) }}</p>
                <x-names-fold :groups="$silent->all()" />
            </div>
        @endif
    @endif

@endsection
