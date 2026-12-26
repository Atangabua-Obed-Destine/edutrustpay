@extends('layouts.console')

@section('title', __('All :many together', ['many' => institution_words()['many']]))
@section('subtitle', __(':month · :body', ['month' => $span, 'body' => $filter->label() ?? $body?->name ?? platform_name()]))

@section('header-actions')
    @php $same = ['period' => $period] + ($ranged ? ['from' => $from] : []) + $filter->query(); @endphp
    <div class="flex flex-wrap items-center gap-2">
        <x-print-button />
        <x-month-picker :period="$period" :href="fn ($m) => route('body.consolidation', ['period' => $m] + ($ranged && $from < $m ? ['from' => $from] : []) + $filter->query())" />
        @can('consolidation.export')
            <a href="{{ route('body.consolidation.xlsx', $same) }}"
               class="no-print rounded border border-rule-strong px-3 py-1.5 text-sm font-medium hover:bg-surface-sunk">
                {{ __('Download for Excel') }}
            </a>
            <a href="{{ route('body.consolidation.export', $same) }}"
               class="no-print rounded bg-accent px-3 py-1.5 text-sm font-semibold text-white hover:opacity-90">
                {{ __('Download PDF') }}
            </a>
        @endcan
    </div>
@endsection

@section('content')

    <p class="mb-4 max-w-3xl text-sm text-ink-soft">
        {{ __('Every :one\'s income and spending, added up by account class. :A_one whose figure is missing is left out of the totals, never counted as zero.', institution_words()) }}
    </p>

    <x-institution-filter :filter="$filter" />

    {{-- One month, or a year up to it: the bursar's report to the council is on the year. --}}
    @if ($starts)
        <form method="GET" action="{{ route('body.consolidation') }}" class="no-print mb-4 flex flex-wrap items-center gap-2 text-sm">
            <input type="hidden" name="period" value="{{ $period }}">
            @foreach ($filter->query() as $name => $value)
                <input type="hidden" name="{{ $name }}" value="{{ $value }}">
            @endforeach
            <label for="from" class="text-ink-muted">{{ __('Months') }}</label>
            <select id="from" name="from" onchange="this.form.submit()" class="max-w-full rounded border border-rule-strong bg-surface px-2 py-1.5 text-sm text-ink">
                <option value="">{{ __(':month alone', ['month' => period_text($period)]) }}</option>
                @foreach ($starts as $start => $label)
                    <option value="{{ $start }}" @selected($ranged && $from === $start)>{{ $label }}</option>
                @endforeach
            </select>
            <noscript><button type="submit" class="rounded border border-rule-strong px-3 py-1.5">{{ __('Show') }}</button></noscript>
        </form>
    @endif

    {{-- Which schools are in the totals comes first, before any total. --}}
    <div class="mb-6 rounded border border-rule bg-surface px-4 py-3">
        <x-coverage :aggregate="$position['income']" :names="$leftOut" />
        <x-part-months :parts="$parts" class="mt-2" />
        @if ($gaps->isNotEmpty())
            <p class="mt-2 text-sm font-medium text-amber-700">{{ trans_choice('{1}One :one in the totals did not send every month. The months it did not send are not counted.|[2,*]:count :many in the totals did not send every month. The months they did not send are not counted.', $gaps->count(), institution_words() + ['count' => $gaps->count()]) }}</p>
            <x-print-open />
            <details data-print-open class="mt-1 text-xs text-ink-muted">
                <summary class="cursor-pointer underline-offset-2 hover:underline">{{ __('Which months are missing') }}</summary>
                <ul class="mt-1 space-y-1">
                    @foreach ($gaps as $row)
                        <li><span class="font-medium text-ink-soft">{{ $row->institution->name }}:</span> {{ implode(', ', array_map('period_text', $row->missing_months)) }}</li>
                    @endforeach
                </ul>
            </details>
        @endif
    </div>

    @php
        $totalLabel = fn ($aggregate) => $aggregate->isComplete()
            ? __('Total')
            : __('Total for :n of :total :many', institution_words_of($aggregate->total_sources()) + ['n' => $aggregate->coveredCount(), 'total' => $aggregate->total_sources()]);
    @endphp

    <div class="grid gap-6 lg:grid-cols-2 print:grid-cols-2">
        @foreach ([['income', __('Income')], ['expenditure', __('Spending')]] as [$section, $heading])
            <section>
                <h2 class="mb-3 text-sm font-semibold uppercase tracking-wide text-ink-muted">{{ $heading }}</h2>
                <div class="overflow-x-auto rounded border border-rule">
                    <table class="stack min-w-full divide-y divide-rule text-sm">
                        <thead class="bg-surface-sunk text-left text-xs uppercase tracking-wide text-ink-muted">
                            <tr>
                                <th class="px-4 py-2 font-semibold">{{ __('Account class') }}</th>
                                <th class="px-4 py-2 text-right font-semibold">{{ __('Amount') }}</th>
                                <th class="px-4 py-2 text-right font-semibold">{{ __(':Many', institution_words()) }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-rule bg-surface">
                            @forelse ($$section as $group => $aggregate)
                                <tr>
                                    <td class="px-4 py-2 text-ink-soft">{{ class_label($group, $classNames[$group] ?? null) }}</td>
                                    <td data-label="{{ __('Amount') }}" class="whitespace-nowrap px-4 py-2 text-right tabular-nums">{{ $aggregate->formatted() }}</td>
                                    <td data-label="{{ __(':Many', institution_words()) }}" class="px-4 py-2 text-right text-xs text-ink-muted">{{ $aggregate->coveredCount() }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="3" class="px-4 py-3 text-sm italic text-ink-muted">
                                    {{ $position[$section]->hasFigures() ? __('None recorded by the :many that sent figures.', institution_words()) : __('No :one sent figures for this month.', institution_words()) }}
                                </td></tr>
                            @endforelse
                        </tbody>
                        @if ($position[$section]->hasFigures())
                            <tfoot class="bg-surface-sunk">
                                <tr>
                                    <td class="px-4 py-2 text-left text-xs font-semibold text-ink-muted">{{ $totalLabel($position[$section]) }}</td>
                                    <td data-label="{{ __('Amount') }}" class="whitespace-nowrap px-4 py-2 text-right font-semibold tabular-nums">{{ $position[$section]->formatted() }}</td>
                                    <td></td>
                                </tr>
                            </tfoot>
                        @endif
                    </table>
                </div>
            </section>
        @endforeach
    </div>

    <section class="mt-6 grid gap-4 sm:grid-cols-2">
        @foreach ([['surplus', __('Income less spending')], ['cash_closing', __('Cash at the end of :month', ['month' => period_text($period)])]] as [$key, $label])
            <div class="rounded border border-rule bg-surface p-4">
                <p class="text-xs uppercase tracking-wide text-ink-muted">{{ $label }}</p>
                <p class="mt-1 text-2xl font-semibold tabular-nums">{{ $position[$key]->formatted() }}</p>
                @if ($position[$key]->hasFigures() && ! $position[$key]->isComplete())
                    <p class="mt-1 text-xs text-amber-700">{{ __('From :n of :total :many only.', institution_words_of($position[$key]->total_sources()) + ['n' => $position[$key]->coveredCount(), 'total' => $position[$key]->total_sources()]) }}</p>
                @endif
            </div>
        @endforeach
    </section>

    {{-- Each school's share, so a total can be traced back to who sent it. --}}
    <section class="mt-8">
        <h2 class="mb-3 text-sm font-semibold uppercase tracking-wide text-ink-muted">{{ __('By :one', institution_words()) }}</h2>
        <div class="print-wide overflow-x-auto rounded border border-rule">
            <table class="stack min-w-full divide-y divide-rule text-sm">
                <thead class="bg-surface-sunk text-left text-xs uppercase tracking-wide text-ink-muted">
                    <tr>
                        <th class="px-4 py-2 font-semibold">{{ __(':One', institution_words()) }}</th>
                        @if ($ranged)
                            <th class="px-4 py-2 font-semibold">{{ __('Months counted') }}</th>
                        @endif
                        <th class="px-4 py-2 text-right font-semibold">{{ __('Income') }}</th>
                        <th class="px-4 py-2 text-right font-semibold">{{ __('Spending') }}</th>
                        <th class="px-4 py-2 text-right font-semibold">{{ __('Income less spending') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-rule bg-surface">
                    @if ($listed->isEmpty())
                        <tr><td colspan="{{ $ranged ? 5 : 4 }}" class="px-4 py-3 text-sm italic text-ink-muted">{{ __('No :one sent income or spending.', institution_words()) }}</td></tr>
                    @endif
                    @foreach ($listed as $row)
                        <tr>
                            <td class="px-4 py-2">
                                <a href="{{ route('body.institutions.monthly', [$row->institution, $period]) }}" class="font-medium text-ink hover:underline">{{ $row->institution->name }}</a>
                            </td>
                            @if ($ranged)
                                <td data-label="{{ __('Months counted') }}" class="whitespace-nowrap px-4 py-2 {{ $row->missing_months ? 'font-medium text-amber-700' : 'text-ink-soft' }}">{{ __(':sent of :total', ['sent' => $row->months_sent, 'total' => count($months)]) }}</td>
                            @endif
                            @foreach (['income' => __('Income'), 'expenditure' => __('Spending'), 'surplus' => __('Income less spending')] as $col => $label)
                                <td data-label="{{ $label }}" class="px-4 py-2 text-right">
                                    <x-figure :figure="$row->{$col}" />
                                </td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @if ($unlisted)
            <p class="mt-2 text-sm text-ink-muted">{{ __('Not listed here, because they sent no income or spending: :count of :total :many. Their names are at the top of the page, under "Which ones".', institution_words_of($counted) + ['count' => $unlisted, 'total' => $counted]) }}</p>
        @endif
    </section>

    <p class="mt-8 border-t border-rule pt-4 text-xs text-ink-muted">
        {{ __('Added up from the monthly reports the :many sent, not read from their books. Account classes are OHADA classes as each :one uses them: 70 to 79 income, 60 to 69 spending. The names are the :many\' own, and where two :many name a class differently both names are shown. :Many may book the same kind of money under different classes, so compare :many by class with care; the daybooks show what the money was.', institution_words()) }}
    </p>

@endsection
