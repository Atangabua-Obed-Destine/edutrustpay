<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>{{ __('All :many together', institution_words()) }}: {{ $span }}</title>
    <style>
        /* dompdf: no external stylesheets, no flexbox, no grid. Tables and
           inline styles only. */
        @page { margin: 22mm 16mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #1e293b; }
        h1 { font-size: 16px; margin: 0 0 2px; }
        h2 { font-size: 11px; text-transform: uppercase; letter-spacing: .05em; color: #64748b;
             margin: 18px 0 6px; border-bottom: 1px solid #e2e8f0; padding-bottom: 3px; }
        .muted { color: #64748b; }
        table { width: 100%; border-collapse: collapse; }
        th, td { padding: 4px 6px; border-bottom: 1px solid #e2e8f0; }
        th { text-align: left; font-size: 9px; text-transform: uppercase; color: #64748b; }
        td.num, th.num { text-align: right; }
        tfoot td { font-weight: bold; border-top: 1px solid #94a3b8; border-bottom: none; }
        .coverage { border: 1px solid #f59e0b; background: #fffbeb; padding: 8px 10px; margin: 10px 0 14px; }
        .coverage.complete { border-color: #cbd5e1; background: #f8fafc; }
        .excluded { margin: 4px 0 0; padding-left: 14px; }
        .footnote { margin-top: 22px; font-size: 8px; color: #94a3b8; border-top: 1px solid #e2e8f0; padding-top: 6px; }
    </style>
</head>
<body>

<h1>{{ $body?->name ?? platform_name() }}</h1>
@if ($filter->isOn())
    <p style="margin: 0 0 2px; font-weight: bold;">{{ __('Only :what. Every figure and total on this page covers these alone.', ['what' => $filter->inWords()]) }}</p>
@endif
<p class="muted">
    {{ __('All :many together', institution_words()) }} · {{ $span }} ·
    {{ __('by OHADA account class') }} · {{ config('platform.currency') }}
</p>

{{--
    THE COVERAGE STATEMENT TRAVELS INTO THE PDF, and near the top.

    An exported statement loses every hyperlink and tooltip that might have
    explained a gap on screen, and it is the artefact that gets printed, filed
    and quoted in a meeting. If coverage were shown only in the console, the
    export would be the most authoritative-looking and least honest thing the
    platform produces.
--}}
<div class="coverage {{ $position['income']->isUnqualified() && $parts->isEmpty() ? 'complete' : '' }}">
    <strong>{{ $position['income']->coverageStatement() }}</strong>
    @if ($position['income']->hasStale())
        {{ __('Some of these figures were sent more than :count days ago.', ['count' => (int) config('findings.stale_after_days', 45)]) }}
    @endif
    @if ($gaps->isNotEmpty())
        {{ trans_choice('{1}One :one in the totals did not send every month. The months it did not send are not counted.|[2,*]:count :many in the totals did not send every month. The months they did not send are not counted.', $gaps->count(), institution_words() + ['count' => $gaps->count()]) }}
    @endif
    @if ($leftOut || $gaps->isNotEmpty())
        {{ __('Their names are at the end.') }}
    @endif
    @if ($parts->text() !== null)
        <br>{{ $parts->text() }}
    @endif
</div>

<h2>{{ __('Income') }}</h2>
<table>
    <thead>
        <tr>
            <th style="width: 30%">{{ __('Account class') }}</th>
            <th class="num">{{ __('Amount') }}</th>
            <th class="num" style="width: 22%">{{ __(':Many', institution_words()) }}</th>
        </tr>
    </thead>
    <tbody>
        @forelse ($income as $group => $aggregate)
            <tr>
                <td>{{ class_label($group, $classNames[$group] ?? null) }}</td>
                <td class="num">{{ $aggregate->formatted() }}</td>
                <td class="num">{{ $aggregate->coveredCount() }}</td>
            </tr>
        @empty
            <tr><td colspan="3" class="muted">{{ $position['income']->hasFigures() ? __('None recorded by the :many that sent figures.', institution_words()) : __('No :one sent figures for this month.', institution_words()) }}</td></tr>
        @endforelse
    </tbody>
    <tfoot>
        <tr>
            <td>{{ __('Total') }}</td>
            <td class="num">{{ $position['income']->formatted() }}</td>
            <td class="num">{{ $position['income']->coveredCount() }} / {{ $position['income']->total_sources() }}</td>
        </tr>
    </tfoot>
</table>

<h2>{{ __('Spending') }}</h2>
<table>
    <thead>
        <tr>
            <th style="width: 30%">{{ __('Account class') }}</th>
            <th class="num">{{ __('Amount') }}</th>
            <th class="num" style="width: 22%">{{ __(':Many', institution_words()) }}</th>
        </tr>
    </thead>
    <tbody>
        @forelse ($expenditure as $group => $aggregate)
            <tr>
                <td>{{ class_label($group, $classNames[$group] ?? null) }}</td>
                <td class="num">{{ $aggregate->formatted() }}</td>
                <td class="num">{{ $aggregate->coveredCount() }}</td>
            </tr>
        @empty
            <tr><td colspan="3" class="muted">{{ $position['expenditure']->hasFigures() ? __('None recorded by the :many that sent figures.', institution_words()) : __('No :one sent figures for this month.', institution_words()) }}</td></tr>
        @endforelse
    </tbody>
    <tfoot>
        <tr>
            <td>{{ __('Total') }}</td>
            <td class="num">{{ $position['expenditure']->formatted() }}</td>
            <td class="num">{{ $position['expenditure']->coveredCount() }} / {{ $position['expenditure']->total_sources() }}</td>
        </tr>
    </tfoot>
</table>

<h2>{{ $ranged ? __('The result') : __('The month') }}</h2>
<table>
    <tbody>
        <tr>
            <td>{{ __('Income less spending') }}</td>
            <td class="num">{{ $position['surplus']->formatted() }}</td>
            <td class="num" style="width: 22%">{{ $position['surplus']->coveredCount() }} / {{ $position['surplus']->total_sources() }}</td>
        </tr>
        <tr>
            <td>{{ __('Cash at the end of :month', ['month' => period_text($period)]) }}</td>
            <td class="num">{{ $position['cash_closing']->formatted() }}</td>
            <td class="num">{{ $position['cash_closing']->coveredCount() }} / {{ $position['cash_closing']->total_sources() }}</td>
        </tr>
    </tbody>
</table>

<h2>{{ __('By :one', institution_words()) }}</h2>
@if ($listed->isNotEmpty())
<table>
    <thead>
        <tr>
            <th>{{ __(':One', institution_words()) }}</th>
            @if ($ranged)
                <th class="num">{{ __('Months counted') }}</th>
            @endif
            <th class="num">{{ __('Income') }}</th>
            <th class="num">{{ __('Spending') }}</th>
            <th class="num">{{ __('Income less spending') }}</th>
        </tr>
    </thead>
    <tbody>
        @foreach ($listed as $row)
            <tr>
                <td>{{ $row->institution->name }}</td>
                @if ($ranged)
                    <td class="num">{{ __(':sent of :total', ['sent' => $row->months_sent, 'total' => count($months)]) }}</td>
                @endif
                {{-- A figure nobody sent prints as words here too. There is no
                     branch in this file that turns an absence into a 0. --}}
                <td class="num">{{ $row->income->formatted() ?? $row->income->label() }}</td>
                <td class="num">{{ $row->expenditure->formatted() ?? $row->expenditure->label() }}</td>
                <td class="num">{{ $row->surplus->formatted() ?? $row->surplus->label() }}</td>
            </tr>
        @endforeach
    </tbody>
</table>
@endif

@if ($unlisted)
    <p class="muted" style="margin: 4px 0;">{{ __('Not listed here, because they sent no income or spending: :count of :total :many. They are named under "Not in the totals".', institution_words_of($counted) + ['count' => $unlisted, 'total' => $counted]) }}</p>
@endif

{{-- Who is missing, once, at the end: on the first page the names of thirty
     schools pushed the figures off it. --}}
@if ($leftOut)
    @foreach ($leftOut as $reason => $names)
        {{-- The heading keeps to the first of them: it was left alone at the foot of a page. --}}
        @if ($loop->first)<div style="page-break-inside: avoid;"><h2>{{ __('Not in the totals') }}</h2>@endif
        <p style="margin: 4px 0;"><strong>{{ \Illuminate\Support\Str::ucfirst($reason) }} ({{ count($names) }}):</strong> {{ implode(', ', $names) }}</p>
        @if ($loop->first)</div>@endif
    @endforeach
@endif
@if ($gaps->isNotEmpty())
    <h2>{{ __('Months that are missing') }}</h2>
    @foreach ($gaps as $row)
        <p style="margin: 4px 0;"><strong>{{ $row->institution->name }}:</strong> {{ implode(', ', array_map('period_text', $row->missing_months)) }}</p>
    @endforeach
@endif

<p class="footnote">
    {{ __('Generated by :platform on :at.', ['platform' => platform_name(), 'at' => local_time($generatedAt)]) }}
    {{ __('Added up by OHADA account class from the monthly reports each :one sent, not read from their books. :Many may book the same kind of money under different classes. For what the money was, see each :one\'s daybook.', institution_words()) }}
    {{ __('A figure :a_one does not send is shown as such, never as zero.', institution_words()) }}
</p>

</body>
</html>
