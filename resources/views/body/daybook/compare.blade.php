@extends('layouts.console')

@section('title', __('Compare :many', ['many' => institution_words()['many']]))
@section('subtitle', $range->span().($filter->isOn() ? ' · '.$filter->label() : ''))

@section('header-actions')
    <x-print-button />
    <a href="{{ route('body.daybook.compare.xlsx', $range->query() + $filter->query() + array_filter(['heading' => $heading?->heading])) }}"
       class="no-print inline-flex items-center gap-1.5 rounded border border-rule-strong px-3 py-1.5 text-sm font-medium hover:bg-surface-sunk">{{ __('Download for Excel') }}</a>
    <x-range-picker :range="$range" :year-start="$yearStart" />
@endsection

@php
    $rows = collect($comparison['rows']);
    $sent = $rows->filter(fn ($row) => $row->has_data)->values();
    $canRead = auth()->user()->can('daybook.view');
    $percent = fn ($value) => $value === null ? '—' : $value.'%';
    $schools = $rows->contains(fn ($row) => \App\Support\InstitutionType::isSchool($row->institution->type));
    $apart = $sent->filter(fn ($row) => $row->apart !== []);
    $partOutside = fn ($row) => ! $row->payroll->isZero() && ! $row->outside_payroll->isZero();
    // A hospital has no fees: its patients pay.
    $isHealth = \App\Support\Sector::isHealth();
    $feesName = $isHealth ? __('Paid by patients') : __('Fees');
    $shareName = $isHealth ? __('Income from patients') : __('Income from fees');
    $short = fn (string $month) => \Illuminate\Support\Carbon::createFromFormat('!Y-m', $month)->translatedFormat('M Y');
@endphp

@section('content')

    <p class="mb-4 max-w-3xl text-sm text-ink-soft">
        {{ __('Built from every line in each daybook. :Many differ in size, so the percentages compare better than the totals. A difference is a reason to ask, not proof that something is wrong.', institution_words()) }}
    </p>

    <x-institution-filter :filter="$filter" />

    @if ($sent->contains(fn ($row) => $row->months_sent < $row->months_total))
        <p class="mb-4 rounded border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
            {{ __('Not every :one has sent every month, so these totals cover different lengths of time. Check "Months sent" before comparing them.', institution_words()) }}
        </p>
    @endif

    <x-part-months :parts="$parts" class="mb-4" />

    <section class="mb-8">
        <h2 class="mb-3 text-sm font-semibold uppercase tracking-wide text-ink-muted">{{ __('Side by side') }}</h2>
        <div class="print-wide overflow-x-auto rounded border border-rule">
            <table class="stack min-w-full divide-y divide-rule text-sm">
                <thead class="bg-surface-sunk text-left text-xs uppercase tracking-wide text-ink-muted">
                    <tr>
                        <th class="px-4 py-2 font-semibold">{{ __(':One', institution_words()) }}</th>
                        <th class="px-4 py-2 font-semibold">{{ __('Months sent') }}</th>
                        <th class="px-4 py-2 text-right font-semibold">{{ __('Money in') }}</th>
                        <th class="px-4 py-2 text-right font-semibold">{{ __('Money out') }}</th>
                        <th class="px-4 py-2 text-right font-semibold">{{ __('In less out') }}</th>
                        <th class="px-4 py-2 text-right font-semibold">{{ $feesName }}</th>
                        <th class="px-4 py-2 text-right font-semibold">{{ __('Staff pay') }}</th>
                        <th class="px-4 py-2 text-right font-semibold">{{ __('Other spending') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-rule bg-surface">
                    @foreach ($rows as $row)
                        <tr>
                            <td class="px-4 py-2 font-medium text-ink">
                                @if ($canRead)
                                    <a href="{{ route('body.institutions.daybook', $row->institution) }}" class="underline-offset-2 hover:underline">{{ $row->institution->name }}</a>
                                @else
                                    {{ $row->institution->name }}
                                @endif
                            </td>
                            @php $settingUp = ! $row->institution->counts($row->has_data); @endphp
                            <td data-label="{{ $settingUp ? '' : __('Months sent') }}" class="{{ $settingUp ? 'stack-skip' : '' }} whitespace-nowrap px-4 py-2 {{ ! $settingUp && $row->months_sent < $row->months_total ? 'font-medium text-amber-700' : 'text-ink-soft' }}">{{ $settingUp ? '–' : __(':sent of :total', ['sent' => $row->months_sent, 'total' => $row->months_total]) }}</td>
                            @if ($row->has_data)
                                <td data-label="{{ __('Money in') }}" class="whitespace-nowrap px-4 py-2 text-right tabular-nums">{{ money_text($row->money_in->value()) }}</td>
                                <td data-label="{{ __('Money out') }}" class="whitespace-nowrap px-4 py-2 text-right tabular-nums">{{ money_text($row->money_out->value()) }}</td>
                                <td data-label="{{ __('In less out') }}" class="whitespace-nowrap px-4 py-2 text-right tabular-nums {{ $row->difference->isNegative() ? 'text-rose-700' : '' }}">{{ money_text($row->difference->value()) }}</td>
                                @if ($row->knows_fees)
                                    <td data-label="{{ $feesName }}" class="whitespace-nowrap px-4 py-2 text-right tabular-nums">{{ money_text($row->fees->value()) }}</td>
                                @else
                                    <td data-label="{{ $feesName }}" class="px-4 py-2 text-right text-xs italic text-ink-muted">{{ __('not shown apart') }}</td>
                                @endif
                                @if (! $row->knows_staff_pay && $row->money_out->isZero())
                                    <td data-label="{{ __('Staff pay') }}" class="px-4 py-2 text-right text-xs italic text-ink-muted">{{ __('none shown') }}</td>
                                    <td data-label="{{ __('Other spending') }}" class="whitespace-nowrap px-4 py-2 text-right tabular-nums">{{ money_text($row->other_spending->value()) }}</td>
                                @elseif ($row->knows_staff_pay)
                                    <td data-label="{{ __('Staff pay') }}" class="px-4 py-2 text-right tabular-nums"><div>
                                        <span class="whitespace-nowrap">{{ money_text($row->staff_pay->value()) }}</span>
                                        @if ($partOutside($row))
                                            <span class="block text-xs font-normal text-ink-muted">{{ __(':payroll through payroll', ['payroll' => money_text($row->payroll->value())]) }}</span>
                                            <span class="block text-xs font-normal text-ink-muted">{{ __(':outside outside payroll', ['outside' => money_text($row->outside_payroll->value())]) }}</span>
                                        @elseif (! $row->outside_payroll->isZero())
                                            <span class="block text-xs font-normal text-ink-muted">{{ __('all recorded outside payroll') }}</span>
                                        @endif
                                    </div></td>
                                    <td data-label="{{ __('Other spending') }}" class="whitespace-nowrap px-4 py-2 text-right tabular-nums">{{ money_text($row->other_spending->value()) }}</td>
                                @else
                                    <td data-label="{{ __('Staff pay') }}" class="px-4 py-2 text-right text-xs italic text-ink-muted">{{ __('not through payroll') }}</td>
                                    <td data-label="{{ __('Other spending') }}" class="px-4 py-2 text-right tabular-nums"><div>{{ money_text($row->money_out->value()) }}<span class="block text-xs font-normal text-ink-muted">{{ __('salaries included') }}</span></div></td>
                                @endif
                            @else
                                <td colspan="6" class="px-4 py-2 text-right text-sm italic text-ink-muted">{{ $settingUp ? __('still being set up') : __('no daybook sent for these months') }}</td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
                @if ($totals = $comparison['totals'])
                    <tfoot class="border-t border-rule-strong bg-surface-sunk font-medium">
                        <tr>
                            <td class="px-4 py-2 text-ink">{{ $totals->complete && $totals->setting_up === 0 ? __('Total, every :one', institution_words()) : __('Total for :covered of :total :many', institution_words_of($totals->of) + ['covered' => $totals->covered, 'total' => $totals->of]) }}</td>
                            <td @if (! $totals->complete) data-label="{{ __('Sent every month') }}" @endif class="{{ $totals->complete ? 'stack-skip' : '' }} px-4 py-2 text-xs font-normal text-amber-700">@unless ($totals->complete){{ __(':n of :total', ['n' => $totals->sent_every_month, 'total' => $totals->of]) }}<span class="max-sm:hidden">{{ ' '.__('sent every month') }}</span>@endunless</td>
                            <td data-label="{{ __('Money in') }}" class="whitespace-nowrap px-4 py-2 text-right tabular-nums">{{ money_text($totals->money_in->value()) }}</td>
                            <td data-label="{{ __('Money out') }}" class="whitespace-nowrap px-4 py-2 text-right tabular-nums">{{ money_text($totals->money_out->value()) }}</td>
                            <td data-label="{{ __('In less out') }}" class="whitespace-nowrap px-4 py-2 text-right tabular-nums {{ $totals->difference->isNegative() ? 'text-rose-700' : '' }}">{{ money_text($totals->difference->value()) }}</td>
                            @if ($totals->knows_fees)
                                <td data-label="{{ $feesName }}" class="whitespace-nowrap px-4 py-2 text-right tabular-nums">{{ money_text($totals->fees->value()) }}</td>
                            @else
                                <td data-label="{{ $feesName }}" class="px-4 py-2 text-right text-xs font-normal text-ink-muted">{{ __('not every :one shows it', institution_words()) }}</td>
                            @endif
                            @if ($totals->knows_staff_pay)
                                <td data-label="{{ __('Staff pay') }}" class="whitespace-nowrap px-4 py-2 text-right tabular-nums">{{ money_text($totals->staff_pay->value()) }}</td>
                                <td data-label="{{ __('Other spending') }}" class="whitespace-nowrap px-4 py-2 text-right tabular-nums">{{ money_text($totals->other_spending->value()) }}</td>
                            @else
                                <td data-label="{{ __('Staff pay') }}" class="px-4 py-2 text-right text-xs font-normal text-ink-muted">{{ __('not every :one uses payroll', institution_words()) }}</td>
                                <td data-label="{{ __('Other spending') }}" class="px-4 py-2 text-right tabular-nums"><div>{{ money_text($totals->other_spending->value()) }}<span class="block text-xs font-normal text-ink-muted">{{ __('some salaries included') }}</span></div></td>
                            @endif
                        </tr>
                    </tfoot>
                @endif
            </table>
        </div>
        <p class="mt-2 max-w-4xl text-xs text-ink-muted">
            {{ __('Amounts are in :currency.', ['currency' => config('platform.currency')]) }}
            @if ($comparison['totals'] && ! $comparison['totals']->complete)
                {{ __('The total adds up what was sent. A month that did not arrive is not in it, so the real total is likely to be higher.') }}
            @endif
            @if ($sent->contains(fn ($row) => ! $row->taken_off->isZero()))
                {{ __('A payment that was reversed, or a receipt that was cancelled, is taken off what it corrected instead of being counted as money the other way. So these totals can be lower than the ones on a daybook page, which lists every line as it was sent.') }}
            @endif
            @if ($sent->contains(fn ($row) => ! $row->outside_payroll->isZero()))
                {{ __('Staff pay recorded outside payroll is found by the name of the heading: Salaries, Wages and the like.') }}
            @endif
        </p>
    </section>

    @if ($apart->isNotEmpty())
        <section class="mb-8">
            <h2 class="mb-1 text-sm font-semibold uppercase tracking-wide text-ink-muted">{{ __('Money that is neither income nor spending') }}</h2>
            <p class="mb-3 max-w-3xl text-sm text-ink-soft">{{ __('Loans received or paid back, money moved between the :one\'s own accounts, things of value bought or sold, and opening balances. The :many send these as "Other". They are left out of money in, money out and every percentage on this page.', institution_words()) }}</p>
            <div class="print-wide overflow-x-auto rounded border border-rule">
                <table class="stack min-w-full divide-y divide-rule text-sm">
                    <thead class="bg-surface-sunk text-left text-xs uppercase tracking-wide text-ink-muted">
                        <tr>
                            <th class="px-4 py-2 font-semibold">{{ __(':One', institution_words()) }}</th>
                            <th class="px-4 py-2 font-semibold">{{ __('Heading') }}</th>
                            <th class="px-4 py-2 text-right font-semibold">{{ __('Came in') }}</th>
                            <th class="px-4 py-2 text-right font-semibold">{{ __('Went out') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-rule bg-surface">
                        @foreach ($apart as $row)
                            @foreach ($row->apart as $item)
                                <tr>
                                    <td class="px-4 py-2 font-medium text-ink">{{ $row->institution->name }}</td>
                                    <td class="px-4 py-2 text-ink-soft">{{ $item->heading !== '' ? $item->heading : __('No heading given') }}</td>
                                    <td data-label="{{ __('Came in') }}" class="whitespace-nowrap px-4 py-2 text-right tabular-nums">{{ money_text($item->in->value()) }}</td>
                                    <td data-label="{{ __('Went out') }}" class="whitespace-nowrap px-4 py-2 text-right tabular-nums">{{ money_text($item->out->value()) }}</td>
                                </tr>
                            @endforeach
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif

    @if ($sent->isNotEmpty())
        <section class="mb-8">
            <h2 class="mb-3 text-sm font-semibold uppercase tracking-wide text-ink-muted">{{ __('How each :one compares', institution_words()) }}</h2>
            <div class="print-wide overflow-x-auto rounded border border-rule">
                <table class="stack min-w-full divide-y divide-rule text-sm">
                    <thead class="bg-surface-sunk text-left text-xs uppercase tracking-wide text-ink-muted">
                        <tr>
                            <th class="px-4 py-2 font-semibold">{{ __(':One', institution_words()) }}</th>
                            <th class="px-4 py-2 text-right font-semibold">{{ $shareName }}</th>
                            <th class="px-4 py-2 text-right font-semibold">{{ __('Spending on staff pay') }}</th>
                            <th class="px-4 py-2 text-right font-semibold">{{ __('Money in taken as cash') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-rule bg-surface">
                        @foreach ($sent as $row)
                            <tr>
                                <td class="px-4 py-2 font-medium text-ink">{{ $row->institution->name }}</td>
                                <td data-label="{{ $shareName }}" class="px-4 py-2 text-right tabular-nums">{{ $percent($row->fee_share) }}</td>
                                <td data-label="{{ __('Spending on staff pay') }}" class="px-4 py-2 text-right tabular-nums"><div>
                                    {{ $percent($row->staff_share) }}
                                    @if ($partOutside($row))
                                        <span class="block text-xs font-normal text-ink-muted">{{ __('part of the salaries is recorded outside payroll') }}</span>
                                    @elseif (! $row->outside_payroll->isZero())
                                        <span class="block text-xs font-normal text-ink-muted">{{ __('recorded outside payroll') }}</span>
                                    @endif
                                </div></td>
                                <td data-label="{{ __('Money in taken as cash') }}" class="px-4 py-2 text-right tabular-nums">{{ $percent($row->cash_share) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <p class="mt-2 max-w-4xl text-xs text-ink-muted">{{ __('A dash means the share cannot be worked out. Where nothing shows what the staff were paid, their pay is counted in other spending. The cash share counts only money whose method of payment was recorded.') }}</p>
        </section>
    @endif

    @if ($comparison['headings']->isNotEmpty())
        <section class="mb-8" id="heading">
            <h2 class="mb-1 text-sm font-semibold uppercase tracking-wide text-ink-muted">{{ __('One heading, :one by :one', institution_words()) }}</h2>
            <form method="GET" action="{{ route('body.daybook.compare') }}#heading" class="no-print mb-3 flex flex-wrap items-center gap-2 text-sm">
                @foreach ($range->query() + $filter->query() as $name => $value)
                    <input type="hidden" name="{{ $name }}" value="{{ $value }}">
                @endforeach
                <label for="heading-choice" class="text-ink-soft">{{ $schools ? __('What came in or went out under one heading, a subvention for example:') : __('What came in or went out under one heading:') }}</label>
                <select id="heading-choice" name="heading" onchange="this.form.submit()" class="w-full rounded border border-rule-strong bg-surface px-2 py-1.5 text-sm text-ink sm:w-auto sm:max-w-md">
                    <option value="">{{ __('Choose a heading') }}</option>
                    @foreach ($comparison['headings'] as $name => $uses)
                        <option value="{{ $name }}" @selected($heading?->heading === (string) $name)>{{ $name }} ({{ $uses }} {{ $uses === 1 ? institution_words()['one'] : institution_words()['many'] }})</option>
                    @endforeach
                </select>
                <noscript><button type="submit" class="rounded border border-rule-strong px-3 py-1.5">{{ __('Show') }}</button></noscript>
            </form>

            @if ($heading)
                @php
                    $oneWay = count($heading->sides) === 1 ? $heading->sides[0] : null;
                    $cell = fn ($c) => $oneWay ? money_text($c->{$oneWay}->value()) : money_text($c->in->value()).' / '.money_text($c->out->value());
                @endphp
                <p class="mb-2 text-sm font-medium text-ink">{{ $heading->heading }}
                    <span class="font-normal text-ink-muted">· {{ match ($oneWay) { 'in' => __('money in'), 'out' => __('money out'), default => __('money in / money out') } }}</span></p>
                @foreach (array_chunk($heading->months, 12) as $part)
                    @php $last = $loop->last; @endphp
                    <div class="print-wide mb-3 overflow-x-auto rounded border border-rule">
                        <table class="stack min-w-full divide-y divide-rule text-sm">
                            <thead class="bg-surface-sunk text-left text-xs uppercase tracking-wide text-ink-muted">
                                <tr>
                                    <th class="px-3 py-2 font-semibold">{{ __(':One', institution_words()) }}</th>
                                    @foreach ($part as $month)
                                        <th class="px-3 py-2 text-right font-semibold">{{ $short($month) }}</th>
                                    @endforeach
                                    @if ($last)
                                        <th class="px-3 py-2 text-right font-semibold">{{ __('Together') }}</th>
                                    @endif
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-rule bg-surface">
                                @foreach ($heading->rows as $row)
                                    <tr>
                                        <td class="px-3 py-2 font-medium text-ink">{{ $row->institution->name }}</td>
                                        @foreach ($part as $month)
                                            <td data-label="{{ period_text($month) }}" class="whitespace-nowrap px-3 py-2 text-right tabular-nums">
                                                @if ($row->cells[$month])
                                                    {{ $cell($row->cells[$month]) }}
                                                @else
                                                    <span class="text-xs italic text-ink-muted">{{ __('not sent') }}</span>
                                                @endif
                                            </td>
                                        @endforeach
                                        @if ($last)
                                            <td data-label="{{ __('Together') }}" class="whitespace-nowrap px-3 py-2 text-right font-medium tabular-nums">{{ $cell($row) }}</td>
                                        @endif
                                    </tr>
                                @endforeach
                            </tbody>
                            @if ($heading->rows->count() > 1)
                                <tfoot class="border-t border-rule-strong bg-surface-sunk font-medium">
                                    <tr>
                                        <td class="px-3 py-2 text-ink">{{ __('Total of what was sent') }}</td>
                                        @foreach ($part as $month)
                                            <td data-label="{{ period_text($month) }}" class="whitespace-nowrap px-3 py-2 text-right tabular-nums">{{ $heading->totals->cells[$month] ? $cell($heading->totals->cells[$month]) : '—' }}</td>
                                        @endforeach
                                        @if ($last)
                                            <td data-label="{{ __('Together') }}" class="whitespace-nowrap px-3 py-2 text-right tabular-nums">{{ $cell($heading->totals) }}</td>
                                        @endif
                                    </tr>
                                </tfoot>
                            @endif
                        </table>
                    </div>
                @endforeach
                <p class="max-w-4xl text-xs text-ink-muted">
                    @if ($heading->incomplete)
                        {{ __('A month that was not sent is not in the totals.') }}
                    @endif
                    @if ($heading->without > 0)
                        {{ trans_choice('{1}One other :one sent a daybook with nothing under this heading.|[2,*]:count other :many sent daybooks with nothing under this heading.', $heading->without, institution_words() + ['count' => $heading->without]) }}
                    @endif
                    {{ __('Each :one names its own headings, so another may use a different name for the same thing.', institution_words()) }}
                </p>
            @endif
        </section>
    @endif

    @php
        $withSheet = $rows->filter(fn ($row) => $budgetSheets->has($row->institution->id));
        // One still being set up is not waited for.
        [$noSheet, $settingUp] = $rows->reject(fn ($row) => $budgetSheets->has($row->institution->id))->partition(fn ($row) => $row->institution->isLive())->map(fn ($set) => $set->map(fn ($row) => $row->institution->name)->values());
    @endphp
    <section class="mb-8">
        <h2 class="mb-3 text-sm font-semibold uppercase tracking-wide text-ink-muted">{{ __('Budgets at the end of :month', ['month' => period_text($to)]) }}</h2>
        @if ($withSheet->isNotEmpty())
            <div class="print-wide overflow-x-auto rounded border border-rule">
                <table class="stack min-w-full divide-y divide-rule text-sm">
                    <thead class="bg-surface-sunk text-left text-xs uppercase tracking-wide text-ink-muted">
                        <tr>
                            <th class="px-4 py-2 font-semibold">{{ __(':One', institution_words()) }}</th>
                            <th class="px-4 py-2 text-right font-semibold">{{ __('Year gone') }}</th>
                            <th class="px-4 py-2 text-right font-semibold">{{ __('Budget used') }}</th>
                            <th class="px-4 py-2 text-right font-semibold">{{ __('Budgeted income received') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-rule bg-surface">
                        @foreach ($withSheet as $row)
                            @php $sheet = $budgetSheets->get($row->institution->id); @endphp
                            <tr>
                                <td class="px-4 py-2 font-medium text-ink">{{ $row->institution->name }}</td>
                                <td data-label="{{ __('Year gone') }}" class="px-4 py-2 text-right tabular-nums text-ink-soft">{{ $sheet->yearGoneShare() }}%</td>
                                <td data-label="{{ __('Budget used') }}" class="px-4 py-2 text-right tabular-nums">{{ $sheet->spentShare() !== null ? $sheet->spentShare().'%' : __('nothing budgeted') }}</td>
                                <td data-label="{{ __('Budgeted income received') }}" class="px-4 py-2 text-right tabular-nums">{{ $sheet->receivedShare() !== null ? $sheet->receivedShare().'%' : __('nothing budgeted') }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        @if ($noSheet->isNotEmpty())
            <p class="mt-2 text-sm text-ink-muted">{{ __('No budget sheet for this month from :count of :total :many.', institution_words_of($rows->count() - $settingUp->count()) + ['count' => $noSheet->count(), 'total' => $rows->count() - $settingUp->count()]) }} {{ \App\Support\FigureAggregate::settingUpText($settingUp->count()) }}</p>
            <x-names-fold :groups="[__('No budget sheet for this month') => $noSheet->all(), __('still being set up') => $settingUp->all()]" />
        @endif
    </section>

    @if ($sent->isNotEmpty())
        <section class="mb-8">
            <h2 class="mb-3 text-sm font-semibold uppercase tracking-wide text-ink-muted">{{ __('What each :one spends most on', institution_words()) }}</h2>
            @php [$spending, $noSpending] = $sent->partition(fn ($row) => count($row->top_spending) > 0); @endphp
            <div class="grid gap-4 lg:grid-cols-2 print:grid-cols-2">
                @foreach ($spending as $row)
                    <div class="min-w-0 rounded border border-rule bg-surface p-4">
                        <p class="mb-2 text-sm font-medium text-ink">{{ $row->institution->name }}</p>
                        @foreach ($row->top_spending as $item)
                            <div class="flex items-baseline justify-between gap-3 border-t border-rule py-1.5 text-sm">
                                <span class="min-w-0 text-ink-soft">{{ $item->heading }}</span>
                                <span class="shrink-0 tabular-nums text-ink">{{ money_text($item->amount) }}
                                    @if ($item->share !== null)<span class="ml-1 text-xs text-ink-muted">{{ $item->share }}%</span>@endif
                                </span>
                            </div>
                        @endforeach
                    </div>
                @endforeach
            </div>
            @if ($noSpending->isNotEmpty())
                <p class="mt-2 text-sm text-ink-muted">{{ __('No spending in the daybooks :count of :total :many sent for these months.', institution_words_of($sent->count()) + ['count' => $noSpending->count(), 'total' => $sent->count()]) }}</p>
                <x-names-fold :groups="[__('No spending in the daybooks sent') => $noSpending->map(fn ($row) => $row->institution->name)->all()]" />
            @endif
            <p class="mt-2 text-xs text-ink-muted">{{ __('Under each :one\'s own headings, so the names can differ between :many.', institution_words()) }}</p>
        </section>

        <section>
            <h2 class="mb-1 text-sm font-semibold uppercase tracking-wide text-ink-muted">{{ __('Month by month') }}</h2>
            <p class="mb-3 text-sm text-ink-soft">{{ __('In each cell: money in on top, money out under it.') }}</p>
            @foreach (array_chunk($comparison['months'], 12) as $part)
                <div class="print-wide mb-3 overflow-x-auto rounded border border-rule">
                    <table class="stack min-w-full divide-y divide-rule text-sm">
                        <thead class="bg-surface-sunk text-left text-xs uppercase tracking-wide text-ink-muted">
                            <tr>
                                <th class="px-3 py-2 font-semibold">{{ __(':One', institution_words()) }}</th>
                                @foreach ($part as $month)
                                    <th class="px-3 py-2 text-right font-semibold">{{ $short($month) }}</th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-rule bg-surface">
                            @foreach ($comparison['monthly'] as $line)
                                @continue(! collect($line->cells)->contains(fn ($cell) => $cell !== null))
                                <tr>
                                    <td class="px-3 py-2 font-medium text-ink">{{ $line->institution->name }}</td>
                                    @foreach ($part as $month)
                                        <td data-label="{{ period_text($month) }}" class="whitespace-nowrap px-3 py-2 text-right tabular-nums">
                                            @if ($cell = $line->cells[$month])
                                                <div>{{ money_text($cell->in->value()) }}<span class="block text-ink-muted">{{ money_text($cell->out->value()) }}</span></div>
                                            @else
                                                <span class="text-xs italic text-ink-muted">{{ __('not sent') }}</span>
                                            @endif
                                        </td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endforeach
            @php $counted = $rows->filter(fn ($row) => $row->institution->counts($row->has_data))->count(); @endphp
            @if ($sent->count() < $counted)
                <p class="text-sm text-ink-muted">{{ __('Not listed here, because no daybook came for any of these months: :count of :total :many.', institution_words_of($counted) + ['count' => $counted - $sent->count(), 'total' => $counted]) }} {{ \App\Support\FigureAggregate::settingUpText($rows->count() - $counted) }}</p>
            @endif
        </section>
    @endif

@endsection
