@extends('layouts.console')

@section('title', __('Budgets compared'))
@section('subtitle', __('To the end of :month', ['month' => period_text($period)]).($filter->isOn() ? ' · '.$filter->label() : ''))

@section('header-actions')
    <x-print-button />
    @can('consolidation.export')
        <a href="{{ route('body.budgets.compare.xlsx', ['period' => $period] + $filter->query()) }}"
           class="no-print inline-flex items-center gap-1.5 rounded border border-rule-strong px-3 py-1.5 text-sm font-medium hover:bg-surface-sunk">{{ __('Download for Excel') }}</a>
    @endcan
    <x-month-picker :period="$period" :options="$periodOptions" />
@endsection

@php
    $currency = config('platform.currency');

    /*
     * One bar per total: how much of the budget is used (the fill), against how
     * much of the school's budget year has gone (the mark). Every bar also says
     * it in words, so nothing rests on colour.
     */
    $meter = function (int|float|null $share, int|float $yearGone, bool $warn) {
        $fill = $share === null ? 0 : min(100, $share);

        return '<div class="relative mt-1.5 h-2.5 rounded-full bg-accent-soft" aria-hidden="true">'
            .'<div class="h-full rounded-full '.($warn ? 'bg-rose-600' : 'bg-accent').'" style="width: '.$fill.'%"></div>'
            .'<div class="absolute -top-1 h-[18px] w-0.5 rounded bg-ink" style="left: calc('.$yearGone.'% - 1px)"></div>'
            .'</div>';
    };
@endphp

@section('content')

    @php
        $difference = fn (string $part, float $by) => __(match (true) {
            $part === 'income' && $by > 0 => ':amount more received',
            $part === 'income' => ':amount less received',
            $by > 0 => ':amount more spent',
            default => ':amount less spent',
        }, ['amount' => money_text(abs($by))]);
    @endphp

    <p class="mb-6 max-w-3xl text-sm text-ink-soft">
        {{ __('Each :one keeps its own budget for the year in its own system. Here they are set side by side on their totals: what each planned to receive and spend, and how far it has got. For :a_one\'s lines, open its budget sheet.', institution_words()) }}
    </p>

    <x-institution-filter :filter="$filter" />

    @php
        $withSheet = $rows->filter(fn ($row) => $row->sheet !== null);
        [$noSheet, $settingUp] = $rows->filter(fn ($row) => $row->sheet === null)->partition(fn ($row) => $row->institution->isLive())->map(fn ($set) => $set->map(fn ($row) => $row->institution->name)->values());
    @endphp
    @if ($rows->isNotEmpty() && $noSheet->isNotEmpty())
        <div class="mb-6 rounded border border-rule bg-surface px-4 py-3">
            <p class="text-sm font-medium text-amber-700">{{ __('No budget sheet for :month from :count of :total :many. Either no budget covers this month, or it has not arrived yet.', institution_words_of($counted) + ['month' => period_text($period), 'count' => $noSheet->count(), 'total' => $counted]) }} {{ \App\Support\FigureAggregate::settingUpText($settingUp->count()) }}</p>
            <x-names-fold :groups="[__('No budget sheet for this month') => $noSheet->all(), __('still being set up') => $settingUp->all()]" />
        </div>
    @endif

    @if ($rows->isEmpty())
        <div class="rounded border border-dashed border-rule-strong bg-surface p-8 text-center text-sm text-ink-muted">{{ __('No :many are connected yet.', institution_words()) }}</div>
    @elseif ($withSheet->isNotEmpty())
        <x-part-months :parts="$parts" class="mb-6" />
        {{-- 1. AT A GLANCE: one card per school. Many of them fill ten sheets of
             paper with what the table says on two, so only the table prints. --}}
        @php $cardsOff = $withSheet->count() > 6 ? 'print:hidden' : ''; @endphp
        <section class="{{ $cardsOff }} mb-8 grid gap-4 lg:grid-cols-2">
            @foreach ($withSheet as $row)
                <div class="break-inside-avoid rounded border border-rule bg-surface p-5">
                    <div class="flex flex-wrap items-baseline justify-between gap-2">
                        <a href="{{ route('body.institutions.budget', ['institution' => $row->institution, 'period' => $period]) }}"
                           class="font-serif text-lg text-ink underline-offset-2 hover:underline">{{ $row->institution->name }}</a>
                        <span class="text-xs text-ink-muted">{{ __(':title budget · :gone% of the year gone', ['title' => $row->sheet->budget_title, 'gone' => $row->year_gone]) }}</span>
                    </div>

                        <dl class="mt-4 space-y-4 text-sm">
                            @foreach ([
                                ['income', __('Income received'), $row->income_behind, __('behind the year')],
                                ['spending', __('Spending used'), $row->spending_ahead, __('ahead of the year')],
                                ['capital', __('Capital used'), false, ''],
                            ] as [$key, $label, $warn, $warnText])
                                @php $part = $row->{$key}; @endphp
                                <div>
                                    <div class="flex flex-wrap items-baseline justify-between gap-x-3">
                                        <dt class="font-medium text-ink">{{ $label }}</dt>
                                        <dd class="text-ink-soft">
                                            @if ($part['share'] === null)
                                                <span class="italic text-ink-muted">{{ __('nothing budgeted') }}</span>
                                            @else
                                                <span class="tabular-nums"><span class="font-semibold text-ink">{{ $part['share'] }}%</span>
                                                {{ __(':done of :budget', ['done' => money_text($part['to_date']), 'budget' => money_text($part['budget'])]) }}</span>
                                                @if ($warn)
                                                    <span class="ml-1 inline-block rounded bg-rose-100 px-1.5 py-0.5 text-xs font-semibold text-rose-800">{{ $warnText }}</span>
                                                @endif
                                            @endif
                                        </dd>
                                    </div>
                                    @if ($part['share'] !== null)
                                        {!! $meter($part['share'], $row->year_gone, $warn) !!}
                                    @endif
                                </div>
                            @endforeach
                        </dl>

                        <div class="mt-4 grid grid-cols-2 gap-3 border-t border-rule pt-3 text-sm">
                            <div>
                                <p class="text-xs text-ink-muted">{{ __('Planned for the year') }}</p>
                                <p class="font-semibold tabular-nums {{ $row->planned < 0 ? 'text-rose-700' : 'text-ink' }}">{{ $row->planned < 0 ? __('deficit') : __('surplus') }} {{ money_text(abs($row->planned)) }}</p>
                            </div>
                            <div>
                                <p class="text-xs text-ink-muted">{{ __('So far') }}</p>
                                <p class="font-semibold tabular-nums {{ $row->so_far < 0 ? 'text-rose-700' : 'text-ink' }}">{{ $row->so_far < 0 ? __('deficit') : __('surplus') }} {{ money_text(abs($row->so_far)) }}</p>
                            </div>
                        </div>
                        @if ($row->daybook?->whole?->differs)
                            <p class="mt-3 text-xs text-amber-800">{{ __('With everything on its budget sheet counted, its daybook for the same months still differs by :amount.', ['amount' => money_text(abs($row->daybook->whole->difference))]) }}</p>
                        @elseif ($row->daybook?->state === \App\Services\BudgetDaybookCheck::DIFFER)
                            <p class="mt-3 text-xs text-amber-800">{{ __('Its daybook for the same months shows :what than its budget lines.', ['what' => collect([$row->daybook->income, $row->daybook->spending])->filter(fn ($side) => $side->differs)->map(fn ($side) => $difference($side->part, $side->difference))->implode(__(' and '))]) }}</p>
                        @endif
                </div>
            @endforeach
        </section>
        <p class="{{ $cardsOff }} -mt-5 mb-8 flex items-center gap-2 text-xs text-ink-muted">
            <span class="inline-block h-3 w-0.5 rounded bg-ink" aria-hidden="true"></span>
            {{ __('The mark on each bar is how much of that :one\'s budget year has gone. Spending well past it is shown in red and said in words.', institution_words()) }}
        </p>

        {{-- 2. THE TOTALS, IN ONE TABLE. --}}
        <section>
            <h2 class="mb-3 text-sm font-semibold uppercase tracking-wide text-ink-muted">{{ __('The totals side by side') }}</h2>
            <div class="print-wide overflow-x-auto rounded border border-rule">
                <table class="stack min-w-full divide-y divide-rule text-sm [&_td]:whitespace-nowrap [&_th]:whitespace-nowrap">
                    <thead class="bg-surface-sunk text-left text-xs uppercase tracking-wide text-ink-muted">
                        <tr>
                            <th rowspan="2" class="px-4 py-2 align-bottom font-semibold">{{ __(':One', institution_words()) }}</th>
                            <th rowspan="2" class="px-4 py-2 align-bottom font-semibold">{{ __('Budget year') }}</th>
                            <th colspan="2" class="border-l border-rule px-4 pt-2 text-center font-semibold">{{ __('Income') }}</th>
                            <th colspan="2" class="border-l border-rule px-4 pt-2 text-center font-semibold">{{ __('Spending') }}</th>
                            <th colspan="2" class="border-l border-rule px-4 pt-2 text-center font-semibold">{{ __('Capital') }}</th>
                            <th colspan="2" class="border-l border-rule px-4 pt-2 text-center font-semibold">{{ __('Income less spending and capital') }}</th>
                        </tr>
                        <tr>
                            @foreach ([__('Budgeted'), __('So far'), __('Budgeted'), __('So far'), __('Budgeted'), __('So far'), __('Planned'), __('So far')] as $i => $heading)
                                <th class="{{ $i % 2 === 0 ? 'border-l border-rule' : '' }} px-4 pb-2 text-right font-semibold">{{ $heading }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    {{-- On a phone the cards above already give each one's figures: only the totals here. --}}
                    <tbody class="divide-y divide-rule bg-surface {{ $totals && $rows->count() > 1 ? 'max-sm:hidden!' : '' }}">
                        @php $parts = ['income' => __('Income'), 'spending' => __('Spending'), 'capital' => __('Capital')]; @endphp
                        @foreach ($withSheet as $row)
                            <tr>
                                <td class="min-w-44 whitespace-normal! px-4 py-2 font-medium text-ink">{{ $row->institution->name }}</td>
                                    <td data-label="{{ __('Budget year') }}" class="px-4 py-2 text-ink-soft"><div>{{ $row->sheet->budget_title }} <span class="block text-xs text-ink-muted">{{ __(':gone% gone', ['gone' => $row->year_gone]) }}</span></div></td>
                                    @foreach ($parts as $key => $partName)
                                        <td data-label="{{ $partName }}, {{ mb_strtolower(__('Budgeted')) }}" class="border-rule px-4 py-2 text-right tabular-nums sm:border-l">{{ money_text($row->{$key}['budget']) }}</td>
                                        <td data-label="{{ $partName }}, {{ mb_strtolower(__('So far')) }}" class="px-4 py-2 text-right tabular-nums {{ $key === 'spending' && $row->spending_ahead ? 'font-semibold text-rose-700' : 'text-ink-soft' }}">
                                            <div>{{ money_text($row->{$key}['to_date']) }}
                                            @if ($row->{$key}['share'] !== null)<span class="block text-xs text-ink-muted">{{ $row->{$key}['share'] }}%</span>@endif</div>
                                        </td>
                                    @endforeach
                                    <td data-label="{{ __('In less out, planned') }}" class="border-rule px-4 py-2 text-right tabular-nums sm:border-l {{ $row->planned < 0 ? 'text-rose-700' : '' }}">{{ money_text($row->planned) }}</td>
                                    <td data-label="{{ __('In less out, so far') }}" class="px-4 py-2 text-right tabular-nums {{ $row->so_far < 0 ? 'text-rose-700' : 'text-ink-soft' }}">{{ money_text($row->so_far) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                    @if ($totals && $rows->count() > 1)
                        <tfoot class="border-t-2 border-rule-strong bg-surface-sunk font-medium">
                            <tr>
                                <td class="px-4 py-2 text-ink" colspan="2">
                                    {{ $totals->covered === $totals->of ? trans_choice('{1}Total|[2,*]All :count :many', $totals->of, institution_words() + ['count' => $totals->of]) : __('Total for :covered of :total :many', institution_words_of($totals->of) + ['covered' => $totals->covered, 'total' => $totals->of]) }}
                                </td>
                                @foreach ($parts as $key => $partName)
                                    <td data-label="{{ $partName }}, {{ mb_strtolower(__('Budgeted')) }}" class="border-rule px-4 py-2 text-right tabular-nums sm:border-l">{{ money_text($totals->{$key}['budget']) }}</td>
                                    <td data-label="{{ $partName }}, {{ mb_strtolower(__('So far')) }}" class="px-4 py-2 text-right tabular-nums">{{ money_text($totals->{$key}['to_date']) }}</td>
                                @endforeach
                                <td data-label="{{ __('In less out, planned') }}" class="border-rule px-4 py-2 text-right tabular-nums sm:border-l">{{ money_text($totals->planned) }}</td>
                                <td data-label="{{ __('In less out, so far') }}" class="px-4 py-2 text-right tabular-nums">{{ money_text($totals->so_far) }}</td>
                            </tr>
                        </tfoot>
                    @endif
                </table>
            </div>
            <p class="mt-2 text-xs text-ink-muted">
                {{ __('Amounts are in :currency. "So far" runs from the start of each :one\'s budget year to the end of the month chosen above.', institution_words() +  ['currency' => $currency]) }}
                @if ($totals?->years_differ)
                    {{ __('These :many\' budget years are not the same, so their totals cover different twelve months.', institution_words()) }}
                @endif
                @if ($totals && $totals->covered < $totals->of)
                    {{ __('The total leaves out the :many with no budget sheet for this month.', institution_words()) }}
                @endif
            </p>
        </section>

        {{-- 3. WHAT THE BUDGETS LEAVE OUT. "So far" adds up the lines of a budget; money booked to none of them is only in the daybook. --}}
        @if ($daybooks->differ->isNotEmpty() || $daybooks->unknown !== [])
            <section class="mt-8 rounded border border-rule bg-surface px-4 py-3">
                <h2 class="text-sm font-semibold text-ink">{{ __('Do the budget sheets agree with the daybooks?') }}</h2>
                @if ($daybooks->differ->isNotEmpty())
                    <p class="mt-1 max-w-4xl text-sm text-ink-soft">
                        {{ __('At :count of :total :many the daybook of the same months shows other amounts than the lines of the budget add up to.', institution_words_of($daybooks->checked) + ['count' => $daybooks->differ->count(), 'total' => $daybooks->checked]) }}
                        @if ($daybooks->by_lines > 0)
                        {{ __('In all: :what.', ['what' => collect(['income' => $daybooks->income, 'spending' => $daybooks->spending])->filter(fn ($by) => abs($by) >= 1)->map(fn ($by, $part) => $difference($part, $by))->implode(__(' and ')) ?: __('the differences cancel out')]) }}
                        {{ __('"So far" on this page counts the lines of each budget only. Money booked to no line is not in it, and that is most often the reason.') }}
                        @endif
                        @if ($daybooks->whole > 0)
                        {{ trans_choice('{1}At 1 of them the sheet also gives what is neither income nor spending, and a difference is still left.|[2,*]At :count of them the sheet also gives what is neither income nor spending, and a difference is still left.', $daybooks->whole, ['count' => $daybooks->whole]) }}
                        @endif
                    </p>
                    <details data-print-open class="mt-2 text-xs text-ink-muted">
                        <summary class="cursor-pointer underline-offset-2 hover:underline">{{ __('Show each of them') }}</summary>
                        <div class="print-wide mt-2 overflow-x-auto rounded border border-rule">
                            <table class="stack min-w-full divide-y divide-rule text-sm">
                                <thead class="bg-surface-sunk text-left text-xs uppercase tracking-wide text-ink-muted">
                                    <tr>
                                        <th class="px-4 py-2 font-semibold">{{ __(':One', institution_words()) }}</th>
                                        @foreach ([__('Income by the budget lines'), __('Received by the daybook'), __('Spending and capital by the budget lines'), __('Spent by the daybook')] as $heading)
                                            <th class="px-4 py-2 text-right font-semibold">{{ $heading }}</th>
                                        @endforeach
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-rule bg-surface">
                                    @foreach ($daybooks->differ as $row)
                                        <tr>
                                            <td class="px-4 py-2 font-medium text-ink"><a href="{{ route('body.institutions.budget', ['institution' => $row->institution, 'period' => $period]) }}" class="hover:underline">{{ $row->institution->name }}</a></td>
                                            @if ($row->daybook->whole)
                                            <td colspan="4" class="px-4 py-2 text-ink-soft">
                                                <div>{{ __('Checked as a whole. Income less everything else comes to :lines on its budget sheet. Money in less money out comes to :daybook in its daybook:', ['lines' => money_text($row->daybook->whole->lines), 'daybook' => money_text($row->daybook->whole->daybook)]) }}
                                                <span class="font-medium text-amber-800">{{ $row->daybook->whole->difference > 0 ? __(':amount more', ['amount' => money_text($row->daybook->whole->difference)]) : __(':amount less', ['amount' => money_text(-$row->daybook->whole->difference)]) }}</span></div>
                                            </td>
                                            @else
                                            @foreach ([[$row->daybook->income, __('Income by the budget lines'), __('Received by the daybook')], [$row->daybook->spending, __('Spending and capital by the budget lines'), __('Spent by the daybook')]] as [$side, $byLines, $byDaybook])
                                                <td data-label="{{ $byLines }}" class="px-4 py-2 text-right tabular-nums text-ink-soft">{{ money_text($side->lines) }}</td>
                                                <td data-label="{{ $byDaybook }}" class="px-4 py-2 text-right tabular-nums {{ $side->differs ? 'text-ink' : 'text-ink-soft' }}">
                                                    <div>{{ money_text($side->daybook) }}
                                                    @if ($side->differs)<span class="block text-xs font-medium text-amber-800">{{ $side->difference > 0 ? __(':amount more', ['amount' => money_text($side->difference)]) : __(':amount less', ['amount' => money_text(-$side->difference)]) }}</span>@endif</div>
                                                </td>
                                            @endforeach
                                            @endif
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </details>
                    <x-print-open />
                @endif
                @if ($daybooks->unknown !== [])
                    <p class="mt-2 max-w-4xl text-sm text-ink-soft">{{ __('For :count of :total :many it cannot be told, because the daybook did not arrive for every month since the budget year began.', institution_words_of($daybooks->checked) + ['count' => count($daybooks->unknown), 'total' => $daybooks->checked]) }}</p>
                    <x-names-fold :groups="[__('Daybook not complete') => $daybooks->unknown]" />
                @endif
            </section>
        @endif
    @endif

@endsection
