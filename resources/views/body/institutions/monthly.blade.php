@extends('layouts.console')

@use('EdutrustPay\Contract\Capability')

@php
    $month = period_text($period);
    $classNames = $institution->accountClassNames();
    // The same words for "this school doesn't send that" in every card below.
    $notSent = fn (string $what) => __(':school doesn\'t send :what. It is missing, not zero.', institution_words_for($institution->type ?? null) +  ['school' => $institution->name, 'what' => $what]);
    // A health facility has patients, a pharmacy and insurers, not pupils and fees.
    $isHealth = $institution->type === Capability::HEALTH_TYPE;
    // Neither has a shop: it sends the same accounts, and nothing about students or fees is asked of it.
    $hasPupils = ! in_array($institution->type, Capability::WITHOUT_PUPILS, true);
    $isShop = $institution->type === \App\Support\InstitutionType::BUSINESS;
    // The page that sets two versions side by side is for schools (MonthVersionsController), so only a school's month links to it.
    $comparesVersions = \App\Support\InstitutionType::isSchool($institution->type) && auth()->user()->can('finance.view');
@endphp

@section('title', __('Everything sent for :month', ['month' => $month]))
@section('subtitle', $institution->name . ' · ' . $institution->body->name)

@section('header-actions')
    <x-print-button />
    <x-month-picker :period="$period" :options="$history" :href="fn ($m) => route('body.institutions.monthly', [$institution, $m])" />

    @can('finance.view')
    <a href="{{ route('body.institutions.annual', $institution) }}?period={{ $period }}"
       class="rounded border border-rule-strong px-3 py-1.5 text-sm font-medium hover:bg-surface-sunk">
        {{ __('The year so far') }}
    </a>
    @endcan
@endsection

@section('content')

    <x-breadcrumb :items="[
        __('All :many', ['many' => institution_words()['many']]) => route('body.institutions.index'),
        $institution->name => route('body.institutions.show', ['institution' => $institution, 'period' => $period]),
        $month => null,
    ]" />

    @if (! $report)
        <div class="rounded border-l-4 border-amber-400 bg-amber-50 px-4 py-3 text-sm text-amber-900">
            @if ($period >= local_today()->format('Y-m'))
                {{ __(':month has not finished, so no report is due yet.', ['month' => $month]) }}
            @else
                {{ __('No report has arrived for :month. That is missing information, not a month of zeroes.', ['month' => $month]) }}
            @endif
        </div>
    @else

        @if ($inUse)
            <div class="mb-6 rounded border-l-4 border-amber-400 bg-amber-50 px-4 py-3 text-sm text-amber-900">
                <p class="font-semibold">{{ __('This is version :n of :month, not the one in use.', ['n' => $report->sequence, 'month' => $month]) }}</p>
                <p class="mt-0.5">{{ __('It came on :date and was replaced by version :current. No total in this console counts it.', ['date' => local_time($report->received_at), 'current' => $inUse->sequence]) }}</p>
                <p class="no-print mt-1 flex flex-wrap gap-x-4">
                    <a href="{{ route('body.institutions.monthly', [$institution, $period]) }}" class="font-medium underline underline-offset-2">{{ __('Open the version in use') }}</a>
                    @if ($comparesVersions)
                        <a href="{{ route('body.institutions.versions', ['institution' => $institution, 'period' => $period, 'from' => $report->sequence, 'to' => $inUse->sequence]) }}" class="font-medium underline underline-offset-2">{{ __('See what changed since') }}</a>
                    @endif
                </p>
            </div>
        @endif

        {{-- ══════════════════════════════════════════════════════════
             What arrived, and whether it is still exactly what arrived.

             The console is not the authority on the school's books, but it is
             the authority on what it was sent. The technical proof (contract,
             key, hash) is kept, folded away for whoever needs it.
             ══════════════════════════════════════════════════════════ --}}
        <section class="mb-6 rounded border border-rule bg-surface px-5 py-4 text-[15px] leading-snug text-ink">
            <p>
                {{ __('Sent on :date.', ['date' => local_time($report->generated_at)]) }}
                @if ($report->isFinal())
                    {{ __('The month is closed, so these figures should not change.') }}
                @else
                    {{ __('The month is still open, so these figures may still change.') }}
                @endif
                @if ($versions->count() > 1 && ! $inUse)
                    {{ __('This is version :n; the earlier ones are kept at the foot of the page.', ['n' => $report->sequence]) }}
                @endif
            </p>
            <p class="mt-1.5 text-sm {{ $report->payloadIsIntact() ? 'text-ink-muted' : 'font-semibold text-rose-700' }}">
                {{ $report->payloadIsIntact()
                    ? ($isHealth ? __('It was signed by the facility\'s system and has not changed since it arrived.') : __('It was signed by the :one\'s system and has not changed since it arrived.', institution_words_for($institution->type ?? null)))
                    : __('Warning: what is stored no longer matches what arrived. Do not rely on these figures until this is explained.') }}
            </p>
            <details class="mt-2 text-xs text-ink-muted">
                <summary class="cursor-pointer select-none">{{ __('Technical details') }}</summary>
                <dl class="mt-2 grid gap-x-6 gap-y-1 sm:grid-cols-2">
                    <div><dt class="inline">{{ __('Received') }}:</dt> <dd class="inline">{{ local_time($report->received_at) }}</dd></div>
                    <div><dt class="inline">{{ __('Version') }}:</dt> <dd class="inline">{{ $report->sequence }}</dd></div>
                    <div><dt class="inline">{{ __('Report format') }}:</dt> <dd class="inline">{{ $report->contract_version }}</dd></div>
                    <div><dt class="inline">{{ __('Signing key') }}:</dt> <dd class="inline font-mono">{{ $report->key_id }}</dd></div>
                    <div class="sm:col-span-2 break-all"><dt class="inline">{{ __('Fingerprint of the :one\'s books', institution_words_for($institution->type ?? null)) }}:</dt> <dd class="inline font-mono">{{ $report->ledger_hash ?: '—' }}</dd></div>
                </dl>
            </details>
        </section>

        {{-- Warnings raised when the report arrived. Accepted and stored, never a reason to refuse. --}}
        @if ($report->warningList() || $cashGap)
            <div class="mb-6 rounded border-l-4 border-rose-400 bg-rose-50 px-4 py-3">
                <p class="text-sm font-semibold text-rose-900">{{ __('Points to check in this report') }}</p>
                <ul class="mt-1 space-y-1 text-sm text-rose-800">
                    @if ($cashGap)
                        <li>· {{ $cashGap }}</li>
                    @endif
                    @foreach ($report->warningList() as $warning)
                        <li>· {{ $warning['message'] }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        @if ($isHealth)
            @include('body.institutions.partials.health')
        @endif

        @can('finance.view')
        {{-- ══════════════════════════════════════════════════════════
             Money in and out, by account class.
             ══════════════════════════════════════════════════════════ --}}
        <section class="mb-8">
            <h2 class="mb-1 font-serif text-lg text-ink">{{ __('Money in and out') }}</h2>

            @if (! $report->declares(Capability::LEDGER))
                <p class="rounded border border-dashed border-rule-strong bg-surface px-4 py-6 text-center text-sm italic text-ink-muted">
                    {{ $notSent(__('its income and spending')) }}
                </p>
            @else
                <p class="mb-3 text-xs text-ink-muted">{{ $isHealth ? __('By OHADA account class, as this facility\'s books group them: 70 to 79 are income, 60 to 69 spending. The names are the facility\'s own, from its chart of accounts. For what the money actually was, open the daybook.') : __('By OHADA account class, as this :one\'s books group them: 70 to 79 are income, 60 to 69 spending. The names are the :one\'s own, from its chart of accounts. For what the money actually was, open the daybook.', institution_words_for($institution->type ?? null)) }}</p>

                <div class="grid gap-6 lg:grid-cols-2">
                    @foreach ([['income', __('Income')], ['expenditure', __('Spending')]] as [$section, $heading])
                        @php $sectionTotal = collect($$section)->sum(fn ($m) => (float) $m->value()); @endphp
                        <div class="overflow-hidden rounded border border-rule bg-surface">
                            <table class="min-w-full text-sm">
                                <thead>
                                    <tr class="border-b border-rule bg-surface-sunk text-left text-xs uppercase tracking-wide text-ink-muted">
                                        <th class="px-4 py-2 font-semibold" colspan="2">{{ $heading }}</th>
                                        <th class="px-4 py-2 text-right font-semibold">{{ $report->currency }}</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-rule">
                                    @forelse ($$section as $group => $money)
                                        <tr>
                                            <td class="px-4 py-2 text-ink-soft">{{ class_label($group, $classNames[$group] ?? null) }}</td>
                                            <td class="w-16 px-2 py-2 text-right text-xs tabular-nums text-ink-muted">{{ $sectionTotal > 0 ? share_number((float) $money->value() / $sectionTotal).'%' : '' }}</td>
                                            <td class="px-4 py-2 text-right tabular-nums">{{ money_text($money->value()) }}</td>
                                        </tr>
                                    @empty
                                        <tr><td colspan="3" class="px-4 py-3 text-sm italic text-ink-muted">{{ __('None recorded in :month.', ['month' => $month]) }}</td></tr>
                                    @endforelse
                                </tbody>
                                @if (count($$section))
                                    <tfoot>
                                        <tr class="border-t-2 border-rule-strong font-semibold">
                                            <td class="px-4 py-2" colspan="2">{{ __('Total') }}</td>
                                            <td class="px-4 py-2 text-right tabular-nums">{{ money_text($sectionTotal) }}</td>
                                        </tr>
                                    </tfoot>
                                @endif
                            </table>
                        </div>
                    @endforeach
                </div>

                @if ($hasPupils)
                    <p class="mt-3 text-sm text-ink-muted">{{ __(':A_one\'s books usually count a fee as income when it is billed. The daybook counts it when it is paid. So the income here and the money in the daybook need not agree for one month.', institution_words_for($institution->type)) }}</p>
                @endif

                <div class="mt-4 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                    <x-stat :label="__('Income less spending')" :figure="$report->figure('surplus_deficit', Capability::LEDGER)" />
                    <x-stat :label="__('Cash at the start of the month')" :figure="$report->figure('cash_opening', Capability::LEDGER)" />
                    <x-stat :label="__('Change in cash')" :figure="$report->figure('cash_movement', Capability::LEDGER)" />
                    <x-stat :label="__('Cash at month end')" :figure="$report->figure('cash_closing', Capability::LEDGER)" />
                </div>
            @endif
        </section>

        {{-- ══════════════════════════════════════════════════════════
             Who owes whom, by how long. The bar says at a glance whether
             most of the debt is old, which is what anyone wants to know.
             ══════════════════════════════════════════════════════════ --}}
        <section class="mb-8 grid gap-6 lg:grid-cols-2">
            @foreach ([
                ['receivables', $isHealth ? __('Owed to the facility') : __('Owed to the :one', institution_words_for($institution->type ?? null)), Capability::RECEIVABLES, $isHealth ? __('Mostly unpaid patient bills, by how long they have been owed.') : ($isShop ? __('Mostly what customers have not paid yet, by how long it has been owed.') : __('Mostly unpaid fees, by how long they have been owed.')), __('what it is owed')],
                ['payables', $isHealth ? __('Owed by the facility') : __('Owed by the :one', institution_words_for($institution->type ?? null)), Capability::PAYABLES, __('To suppliers and staff, by how long it has been owing.'), __('what it owes')],
            ] as [$prefix, $heading, $capability, $blurb, $what])
                <x-card :title="$heading" :subtitle="$blurb">
                    @if (! $report->declares($capability))
                        <p class="text-sm italic text-ink-muted">{{ $notSent($what) }}</p>
                    @else
                        <p class="mb-3 font-serif text-2xl text-ink">
                            <x-figure :figure="$report->figure($prefix.'_total', $capability)" />
                            <span class="ml-1 text-xs text-ink-muted">{{ $report->currency }}</span>
                        </p>

                        @php $yearOwed = $prefix === 'receivables' && $hasPupils ? $report->figure('fees_owed', Capability::FEES) : null; @endphp
                        @if ($yearOwed?->hasValue() && $report->receivables_total !== null)
                            <p class="mb-3 text-sm text-ink-soft">
                                {{ __('Of which fees for this school year:') }} <span class="whitespace-nowrap font-medium tabular-nums text-ink">{{ $yearOwed->formatted() }}</span>
                                <span class="mt-1 block text-xs text-ink-muted">
                                    {{ __('What is owed in all comes from the books of :a_one, and can hold fees of earlier years and other debts. The fees for this school year come from its fee records, so the two can differ. When the difference is large, ask the :one what makes it up.', institution_words_for($institution->type ?? null)) }}
                                    @if ((float) $yearOwed->money()->value() - (float) $report->receivables_total >= 1)
                                        {{ __('Here the fees for this school year are more than all that is owed in the books, which cannot both be right.') }}
                                    @endif
                                </span>
                            </p>
                        @endif

                        <x-bucket-bar :buckets="[
                            ['label' => __('up to 30 days'), 'value' => $report->{$prefix.'_0_30'}],
                            ['label' => __('31 to 60'), 'value' => $report->{$prefix.'_31_60'}],
                            ['label' => __('61 to 90'), 'value' => $report->{$prefix.'_61_90'}],
                            ['label' => __('over 90 days'), 'value' => $report->{$prefix.'_90_plus'}],
                        ]" />
                    @endif
                </x-card>
            @endforeach
        </section>


        @if ($hasPupils)
        {{-- ══════════════════════════════════════════════════════════
             Fees for the school year, as at the end of the month: what is
             expected, collected and still owed, by class and by fee, and
             how many students have paid. No student is named.
             ══════════════════════════════════════════════════════════ --}}
        @php $fees = \App\Support\FeePosition::fromReport($report); @endphp
        <section id="fees" class="mb-8 scroll-mt-4">
            <h2 class="mb-1 font-serif text-lg text-ink">
                {{ $fees ? __('Fees for the :session year', ['session' => $fees->session]) : __('Fees for the year') }}
            </h2>

            @if (! $fees)
                <p class="text-sm italic text-ink-muted">{{ $notSent(__('its fees for the school year: what is expected, collected and still owed')) }}</p>
            @else
                <p class="mb-4 text-sm text-ink-muted">
                    {{ __('As at the end of :month, from the :one\'s own fee records. Owed and overpaid are worked out fee by fee, so one student paying too much never hides another\'s debt.', institution_words_for($institution->type ?? null) +  ['month' => $month]) }}
                </p>

                @php $share = $fees->paidShare(); @endphp
                <div class="mb-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                    <x-stat :label="__('Expected for the year')" :figure="$report->figure('fees_expected', Capability::FEES)" />
                    <div>
                        <x-stat :label="__('Collected')" :figure="$report->figure('fees_collected', Capability::FEES)" />
                        @if ($share !== null)
                            <p class="mt-1 text-xs text-ink-muted">{{ __(':share% of what is expected is paid', ['share' => $share]) }}</p>
                        @endif
                    </div>
                    <x-stat :label="__('Still owed')" :figure="$report->figure('fees_owed', Capability::FEES)" />
                    <div>
                        <x-stat :label="__('Paid beyond what was charged')" :figure="$report->figure('fees_overpaid', Capability::FEES)" />
                        @unless ($fees->overpaid->isZero())
                            <p class="mt-1 text-xs text-ink-muted">{{ __('Usually a credit the student will use later.') }}</p>
                        @endunless
                    </div>
                </div>

                {{-- Students, not fees: a student with three fees counts once. --}}
                @php $s = $fees->students; @endphp
                <p class="mb-1 break-after-avoid text-xs font-semibold uppercase tracking-wide text-ink-muted">{{ __('Students') }}</p>
                <dl class="mb-2 grid break-inside-avoid grid-cols-2 gap-px overflow-hidden rounded border border-rule bg-rule text-sm sm:grid-cols-4">
                    @foreach ([
                        ['paid', __('Paid everything'), 'text-ink'],
                        ['part_paid', __('Paid part'), 'text-ink'],
                        ['not_paid', __('Paid nothing yet'), $s['not_paid'] > 0 ? 'text-rose-700' : 'text-ink'],
                        ['not_charged', __('Enrolled, never charged'), $s['not_charged'] > 0 ? 'text-amber-800' : 'text-ink'],
                    ] as [$key, $label, $tone])
                        <div class="bg-surface px-4 py-3">
                            <dt class="text-xs text-ink-muted">{{ $label }}</dt>
                            <dd class="mt-0.5 text-lg font-semibold tabular-nums {{ $tone }}">{{ number_format($s[$key]) }}</dd>
                        </div>
                    @endforeach
                </dl>
                <p class="mb-6 text-xs {{ $s['not_charged'] > 0 ? 'text-amber-800' : 'text-ink-muted' }}">
                    @if ($s['not_charged'] > 0)
                        {{ trans_choice('{1}One student is enrolled for the year but has not been charged any fee. Worth asking the school why.|[2,*]:count students are enrolled for the year but have not been charged any fee. Worth asking the school why.', $s['not_charged'], ['count' => number_format($s['not_charged'])]) }}
                    @else
                        {{ __('Every student enrolled for the year has been charged.') }}
                    @endif
                </p>

                @if ($fees->rows === [])
                    <p class="text-sm italic text-ink-muted">{{ __('Nothing has been billed for this year yet.') }}</p>
                @else
                    <div class="grid gap-6 xl:grid-cols-2">
                        @foreach ([[__('By class'), __('Class'), $fees->byClass()], [__('By fee'), __('Fee'), $fees->byFee()]] as [$heading, $column, $groups])
                            <div>
                                <p class="mb-1 text-xs font-semibold uppercase tracking-wide text-ink-muted">{{ $heading }}</p>
                                <div class="overflow-x-auto rounded border border-rule">
                                    <table class="stack min-w-full divide-y divide-rule text-sm">
                                        <thead class="bg-surface-sunk text-left text-xs uppercase tracking-wide text-ink-muted">
                                            <tr>
                                                <th class="px-3 py-2 font-semibold">{{ $column }}</th>
                                                <th class="px-3 py-2 text-right font-semibold">{{ __('Expected') }}</th>
                                                <th class="px-3 py-2 text-right font-semibold">{{ __('Collected') }}</th>
                                                <th class="px-3 py-2 text-right font-semibold">{{ __('Owed') }}</th>
                                                <th class="whitespace-nowrap px-3 py-2 text-right font-semibold">{{ __('% paid') }}</th>
                                            </tr>
                                        </thead>
                                        <tbody class="divide-y divide-rule bg-surface">
                                            @foreach ($groups as $name => $amounts)
                                                @php $rowShare = \App\Support\FeePosition::share($amounts['expected'], $amounts['owed']); @endphp
                                                <tr>
                                                    <td class="px-3 py-2 text-ink-soft">{{ $name }}</td>
                                                    <td data-label="{{ __('Expected') }}" class="whitespace-nowrap px-3 py-2 text-right tabular-nums">{{ money_text($amounts['expected']->value()) }}</td>
                                                    <td data-label="{{ __('Collected') }}" class="whitespace-nowrap px-3 py-2 text-right tabular-nums">{{ money_text($amounts['collected']->value()) }}</td>
                                                    <td data-label="{{ __('Owed') }}" class="whitespace-nowrap px-3 py-2 text-right tabular-nums {{ $amounts['owed']->isZero() ? 'text-ink-muted' : 'font-medium text-ink' }}">{{ money_text($amounts['owed']->value()) }}</td>
                                                    <td data-label="{{ __('Paid, of what is expected') }}" class="px-3 py-2 text-right tabular-nums text-ink-muted">{{ $rowShare !== null ? $rowShare.'%' : '—' }}</td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                        <tfoot class="border-t-2 border-rule-strong font-medium">
                                            <tr>
                                                <td class="px-3 py-2 text-ink">{{ __('Total') }}</td>
                                                <td data-label="{{ __('Expected') }}" class="whitespace-nowrap px-3 py-2 text-right tabular-nums">{{ money_text($fees->expected->value()) }}</td>
                                                <td data-label="{{ __('Collected') }}" class="whitespace-nowrap px-3 py-2 text-right tabular-nums">{{ money_text($fees->collected->value()) }}</td>
                                                <td data-label="{{ __('Owed') }}" class="whitespace-nowrap px-3 py-2 text-right tabular-nums">{{ money_text($fees->owed->value()) }}</td>
                                                <td data-label="{{ __('Paid, of what is expected') }}" class="px-3 py-2 text-right tabular-nums text-ink-muted">{{ $share !== null ? $share.'%' : '—' }}</td>
                                            </tr>
                                        </tfoot>
                                    </table>
                                </div>
                            </div>
                        @endforeach
                    </div>
                @endif
            @endif
        </section>
        @endif

        {{-- ══════════════════════════════════════════════════════════
             Fees, budget, staff pay, bank
             ══════════════════════════════════════════════════════════ --}}
        <section class="mb-8 grid gap-6 lg:grid-cols-2">

            @if ($hasPupils)
            <x-card :title="__('Students and fees collected')" :subtitle="__('The :one\'s own figures, since it started using its system.', institution_words_for($institution->type ?? null))">
                @if (! $report->declares(Capability::ENROLMENT) && $fees)
                    <p class="text-sm text-ink-muted">{{ __('This :one sends its fees for the year instead; they are above, under Fees for the :session year.', institution_words_for($institution->type ?? null) +  ['session' => $fees->session]) }}</p>
                @elseif (! $report->declares(Capability::ENROLMENT))
                    <p class="text-sm italic text-ink-muted">{{ $notSent($report->declares(Capability::STUDENTS) ? __('its fees billed against fees collected. Its student numbers are below, under Students per class') : __('its student numbers or fees billed against fees collected')) }}</p>
                @else
                    {{-- With the fees for the year above, a second set of totals beside them only contradicts. Where both count the same fees, the one thing left to say is what was received and set against none: all that was received, less what is no longer owed. Under one franc is rounding. --}}
                    @php
                        $sameFees = $fees && $report->expected_fees !== null && $report->collected !== null && $fees->expected->equals(\EdutrustPay\Contract\Money::of($report->expected_fees));
                        $unmatched = $sameFees ? (float) \EdutrustPay\Contract\Money::of($report->collected)->subtract($fees->paid())->value() : 0.0;
                        $onlyAhead = $sameFees && abs($unmatched - (float) $fees->overpaid->value()) < 1;
                    @endphp
                    <dl class="divide-y divide-rule text-sm">
                        <div class="flex items-baseline justify-between gap-4 py-2">
                            <dt class="text-ink-soft">{{ __('Students') }}</dt>
                            <dd class="tabular-nums font-medium">{{ $report->enrolment !== null ? number_format((int) $report->enrolment) : '—' }}</dd>
                        </div>
                        @if ($sameFees && abs($unmatched) < 1)
                        <div class="py-2 text-ink-soft">{{ __('The fees billed and collected are above, under Fees for the :session year. Everything received is set against a fee.', ['session' => $fees->session]) }}</div>
                        @elseif ($onlyAhead)
                        <div class="py-2 text-ink-soft">{{ __('The fees billed and collected are above, under Fees for the :session year. :amount of what was received is set against no fee: it is what was paid beyond what was charged.', ['session' => $fees->session, 'amount' => money_text($unmatched)]) }}</div>
                        @elseif ($sameFees && $unmatched > 0)
                        <div class="flex items-baseline justify-between gap-4 py-2">
                            <dt class="text-ink-soft">
                                {{ __('Received, but not set against any fee') }}
                                <span class="block text-xs text-ink-muted">{{ __('The :one received :all in all, and :matched of it is set against the fees above. Ask what the rest is for: it may be paid ahead, held as a credit, or not yet given to a student\'s fee.', institution_words_for($institution->type) + ['all' => money_text($report->collected), 'matched' => money_text($fees->paid()->value())]) }}</span>
                            </dt>
                            <dd class="whitespace-nowrap font-medium tabular-nums text-amber-800">{{ money_text($unmatched) }}</dd>
                        </div>
                        @elseif ($sameFees)
                        <div class="flex items-baseline justify-between gap-4 py-2">
                            <dt class="text-ink-soft">
                                {{ __('Set against fees, but not among the payments received') }}
                                <span class="block text-xs text-ink-muted">{{ __('The fees above count :matched as paid, and the payments received come to :all. Ask what makes the difference: it may be a bursary written down as a payment.', ['all' => money_text($report->collected), 'matched' => money_text($fees->paid()->value())]) }}</span>
                            </dt>
                            <dd class="whitespace-nowrap font-medium tabular-nums text-amber-800">{{ money_text(-$unmatched) }}</dd>
                        </div>
                        @else
                        @if ($fees)
                        <div class="py-2 text-xs text-ink-muted">{{ __('These amounts count every year since the :one started using its system. The fees above count the :session year alone, so the two are not meant to agree.', institution_words_for($institution->type) + ['session' => $fees->session]) }}</div>
                        @endif
                        <div class="flex items-baseline justify-between gap-4 py-2">
                            <dt class="text-ink-soft">{{ __('Fees billed so far') }}</dt>
                            <dd><x-figure :figure="$report->figure('expected_fees', Capability::ENROLMENT)" /></dd>
                        </div>
                        <div class="flex items-baseline justify-between gap-4 py-2">
                            <dt class="text-ink-soft">{{ __('Collected so far') }}</dt>
                            <dd><x-figure :figure="$report->figure('collected', Capability::ENROLMENT)" /></dd>
                        </div>
                        <div class="flex items-baseline justify-between gap-4 py-2">
                            <dt class="text-ink-soft">
                                {{ __('Paid, of the fees billed') }}
                                @if ((float) $report->expected_fees > 0 && (float) $report->collected > (float) $report->expected_fees)
                                    <span class="block text-xs text-ink-muted">{{ __('More was received than was billed: some of it may be paid ahead or held as a credit.') }}</span>
                                @endif
                            </dt>
                            {{-- The school's own figure: it alone knows what is still owed of all it ever billed. Collected holds money paid ahead too, so the two amounts above do not give it. --}}
                            <dd class="tabular-nums font-medium">{{ $report->collection_rate !== null ? share_number($report->collection_rate).'%' : '—' }}</dd>
                        </div>
                        @endif
                        <div class="flex items-baseline justify-between gap-4 py-2">
                            <dt class="text-ink-soft">
                                {{ __('Taken as physical cash') }}
                                <span class="block text-xs text-ink-muted">{{ __('Of the fees collected up to the end of :month whose way of paying is known. Cash that never reaches a bank account is the hardest money to trace.', ['month' => $month]) }}</span>
                            </dt>
                            <dd class="tabular-nums font-medium {{ (float) $report->cash_share >= 0.8 ? 'text-rose-700' : '' }}">
                                {{ $report->cash_share !== null ? share_number($report->cash_share, 1).'%' : '—' }}
                            </dd>
                        </div>
                    </dl>
                @endif
            </x-card>
            @endif

            <x-card :title="__('Budget')">
                @if ($report->declares(Capability::BUDGET))
                    <dl class="mb-3 divide-y divide-rule text-sm">
                        <div class="flex items-baseline justify-between gap-4 py-2">
                            <dt class="text-ink-soft">{{ __('Budgeted') }}</dt>
                            <dd><x-figure :figure="$report->figure('budgeted', Capability::BUDGET)" /></dd>
                        </div>
                        <div class="flex items-baseline justify-between gap-4 py-2">
                            <dt class="text-ink-soft">{{ __('Spent') }}</dt>
                            <dd><x-figure :figure="$report->figure('budget_actual', Capability::BUDGET)" /></dd>
                        </div>
                    </dl>
                @endif
                <p class="text-sm text-ink-soft">
                    {{ $isHealth ? __('Each facility sends its budget lines separately, as a budget sheet: every line\'s budget against what has been spent so far.') : __('Each :one sends its budget lines separately, as a budget sheet: every line\'s budget against what has been spent so far.', institution_words_for($institution->type ?? null)) }}
                </p>
                <a href="{{ route('body.institutions.budget', ['institution' => $institution, 'period' => $period]) }}"
                   class="mt-2 inline-block text-sm font-medium text-accent hover:underline">{{ __('Open the budget sheet for :month', ['month' => $month]) }} →</a>
            </x-card>

            <x-card :title="__('Staff pay')">
                @if (! $report->declares(Capability::PAYROLL))
                    <p class="text-sm italic text-ink-muted">{{ $notSent(__('its payroll')) }}</p>
                @else
                    <dl class="divide-y divide-rule text-sm">
                        <div class="flex items-baseline justify-between gap-4 py-2">
                            <dt class="text-ink-soft">{{ __('Paid through payroll') }}</dt>
                            <dd><x-figure :figure="$report->figure('staff_cost', Capability::PAYROLL)" /></dd>
                        </div>
                        <div class="flex items-baseline justify-between gap-4 py-2">
                            <dt class="text-ink-soft">{{ __('Owed for tax and social insurance') }}</dt>
                            <dd><x-figure :figure="$report->figure('statutory_liabilities', Capability::PAYROLL)" /></dd>
                        </div>
                    </dl>
                    @if ($report->staff_cost !== null && (float) $report->staff_cost == 0.0)
                        <p class="mt-2 text-xs text-ink-muted">{{ __('Nothing went through payroll this month. Salaries may have been recorded as ordinary spending instead; the daybook will show.') }}</p>
                    @endif
                @endif
            </x-card>

            <x-card :title="__('Bank statement check')"
                    :subtitle="$isShop ? __('The one check against a record the branch does not write itself.') : __('The one check against a record the bursar does not write.')">
                @if (! $report->declares(Capability::BANK_RECON))
                    <p class="text-sm italic text-ink-muted">{{ $notSent(__('a check of its books against the bank statement')) }}</p>
                @else
                    <dl class="divide-y divide-rule text-sm">
                        <div class="flex items-baseline justify-between gap-4 py-2">
                            <dt class="text-ink-soft">{{ __('The bank statement says') }}</dt>
                            <dd><x-figure :figure="$report->figure('bank_statement_closing', Capability::BANK_RECON)" /></dd>
                        </div>
                        <div class="flex items-baseline justify-between gap-4 py-2">
                            <dt class="text-ink-soft">{{ __('The :one\'s books say', institution_words_for($institution->type ?? null)) }}</dt>
                            <dd><x-figure :figure="$report->figure('bank_ledger_closing', Capability::BANK_RECON)" /></dd>
                        </div>
                        <div class="flex items-baseline justify-between gap-4 py-2">
                            <dt class="font-medium text-ink">{{ __('Difference') }}</dt>
                            <dd class="font-semibold {{ (float) $report->bank_divergence != 0.0 ? 'text-rose-700' : 'text-emerald-800' }}">
                                <x-figure :figure="$report->figure('bank_divergence', Capability::BANK_RECON)" />
                            </dd>
                        </div>
                    </dl>
                @endif
            </x-card>
        </section>

        @endcan

        {{-- ══════════════════════════════════════════════════════════
             Who is there: students per class, and the staff by department
             and post. The names are on their own page, behind staff.view.
             ══════════════════════════════════════════════════════════ --}}
        @php
            // Decoded only when one of the two is declared, as the fees charged are.
            $operational = $report->declares(Capability::STUDENTS) || $report->declares(Capability::STAFF) ? ($report->decodedPayload()['operational'] ?? []) : [];
            $students = $report->declares(Capability::STUDENTS) ? ($operational['students'] ?? null) : null;
            $staff = $report->declares(Capability::STAFF) ? ($operational['staff'] ?? null) : null;
        @endphp
        <section class="mb-8 grid gap-6 lg:grid-cols-2">
            @if ($hasPupils)
            <x-card :title="__('Students per class')"
                    :subtitle="$students ? __('The :session session, at the end of :month.', ['session' => $students['session'], 'month' => $month]) : __('The :one\'s own count.', institution_words_for($institution->type ?? null))">
                @if (! $students)
                    <p class="text-sm italic text-ink-muted">{{ $notSent(__('how many students each class has')) }}</p>
                @else
                    <div class="-mx-4 overflow-x-auto">
                        <table class="min-w-full divide-y divide-rule text-sm">
                            <thead class="text-left text-xs uppercase tracking-wide text-ink-muted">
                                <tr>
                                    <th class="px-4 py-2 font-semibold">{{ __('Class') }}</th>
                                    <th class="px-4 py-2 text-right font-semibold">{{ __('Students') }}</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-rule">
                                @forelse ($students['by_class'] as $row)
                                    <tr>
                                        <td class="px-4 py-2 text-ink-soft">{{ $row['level'] }}</td>
                                        <td class="px-4 py-2 text-right tabular-nums">{{ number_format((int) $row['students']) }}</td>
                                    </tr>
                                @empty
                                    <tr><td colspan="2" class="px-4 py-3 text-sm italic text-ink-muted">{{ __('No student is enrolled in this session yet.') }}</td></tr>
                                @endforelse
                            </tbody>
                            <tfoot class="border-t-2 border-rule-strong font-medium">
                                <tr>
                                    <td class="px-4 py-2 text-ink">{{ __('All classes') }}</td>
                                    <td class="px-4 py-2 text-right tabular-nums text-ink">{{ number_format((int) $students['total']) }}</td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                    @if ($report->enrolment !== null && (int) $report->enrolment !== (int) $students['total'])
                        <p class="mt-3 text-xs text-amber-800">
                            {{ __('The classes add up to :total, but the student count beside the fees says :enrolment. Worth asking the :one which is right.', institution_words_for($institution->type ?? null) +  ['total' => number_format((int) $students['total']), 'enrolment' => number_format((int) $report->enrolment)]) }}
                        </p>
                    @endif
                @endif
            </x-card>
            @endif

            <x-card :title="__('Staff')"
                    :subtitle="$staff ? trans_choice('{0}Nobody on the books at the end of :month.|{1}One person on the books at the end of :month.|[2,*]:count people on the books at the end of :month.', $staff['total'], ['count' => number_format((int) $staff['total']), 'month' => $month]) : ($isHealth ? __('The facility\'s own records.') : __('The :one\'s own records.', institution_words_for($institution->type ?? null)))">
                @if (! $staff)
                    <p class="text-sm italic text-ink-muted">{{ $notSent(__('who is on its staff')) }}</p>
                @else
                    <div class="grid gap-5 sm:grid-cols-2">
                        @foreach (['by_department' => __('By department'), 'by_designation' => __('By post')] as $key => $heading)
                            <div>
                                <p class="mb-1 text-xs font-semibold uppercase tracking-wide text-ink-muted">{{ $heading }}</p>
                                <ul class="divide-y divide-rule text-sm">
                                    @forelse ($staff[$key] as $row)
                                        <li class="flex items-baseline justify-between gap-3 py-1.5">
                                            <span class="{{ $row['name'] === null ? 'italic text-ink-muted' : 'text-ink-soft' }}">{{ $row['name'] ?? __('Not recorded') }}</span>
                                            <span class="tabular-nums">{{ number_format((int) $row['staff']) }}</span>
                                        </li>
                                    @empty
                                        <li class="py-1.5 text-sm italic text-ink-muted">{{ __('Nobody') }}</li>
                                    @endforelse
                                </ul>
                            </div>
                        @endforeach
                    </div>
                    @can('staff.view')
                        <a href="{{ route('body.institutions.staff', ['institution' => $institution, 'period' => $period]) }}"
                           class="mt-4 inline-block text-sm font-medium text-accent hover:underline">{{ __('See the staff list for :month, with names', ['month' => $month]) }} →</a>
                    @else
                        <p class="mt-4 text-xs text-ink-muted">{{ __('The list of names is shown only to people allowed to see it.') }}</p>
                    @endcan
                @endif
            </x-card>
        </section>

        @can('finance.view')
        {{-- ══════════════════════════════════════════════════════════
             What is actually being charged, class by class. No student
             is named; this is the schedule as the school applies it.
             ══════════════════════════════════════════════════════════ --}}
        @php $feesCharged = $report->declares(Capability::FEES_CHARGED) ? ($report->decodedPayload()['operational']['fees_charged'] ?? null) : null; @endphp
        @if ($hasPupils)
        <section class="mb-8">
            <h2 class="mb-1 font-serif text-lg text-ink">{{ __('Fees charged') }}</h2>
            @if (! $feesCharged)
                <p class="rounded border border-dashed border-rule-strong bg-surface px-4 py-6 text-center text-sm italic text-ink-muted">
                    {{ $notSent(__('the fees it charges')) }}
                </p>
            @else
                <p class="mb-3 break-after-avoid text-xs text-ink-muted">
                    {{ __('What the :one is charging for the :session year, per student, and how many students each fee was charged to. These are what your fee rules are checked against.', institution_words_for($institution->type ?? null) +  ['session' => $feesCharged['session']]) }}
                </p>
                <div class="overflow-x-auto rounded border border-rule bg-surface">
                    <table class="stack min-w-full divide-y divide-rule text-sm">
                        <thead class="bg-surface-sunk text-left text-xs uppercase tracking-wide text-ink-muted">
                            <tr>
                                <th class="px-4 py-2 font-semibold">{{ __('Class') }}</th>
                                <th class="px-4 py-2 font-semibold">{{ __('Fee') }}</th>
                                <th class="px-4 py-2 text-right font-semibold">{{ __('Per student') }}</th>
                                <th class="px-4 py-2 text-right font-semibold">{{ __('Students') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-rule">
                            @foreach (collect($feesCharged['rows'])->sortBy(['level', 'category']) as $fee)
                                <tr>
                                    <td class="px-4 py-2 text-ink-soft">{{ $fee['level'] }}</td>
                                    <td data-label="{{ __('Fee') }}" class="px-4 py-2">{{ $fee['category'] }}</td>
                                    <td data-label="{{ __('Per student') }}" class="px-4 py-2 text-right tabular-nums">{{ money_text($fee['amount']) }}</td>
                                    <td data-label="{{ __('Students') }}" class="px-4 py-2 text-right tabular-nums text-ink-muted">{{ number_format((int) $fee['students']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>
        @endif

        {{-- ══════════════════════════════════════════════════════════
             How the books were kept. The school's own account of its
             bookkeeping this month: counts, not amounts.
             ══════════════════════════════════════════════════════════ --}}
        <section class="mb-8">
            <x-card :title="__('How the books were kept')"
                    :subtitle="$isHealth ? __('Counts from the facility\'s own system for :month. None of these is wrong in itself; a sudden change is worth asking about.', ['month' => $month]) : __('Counts from the :one\'s own system for :month. None of these is wrong in itself; a sudden change is worth asking about.', institution_words_for($institution->type ?? null) +  ['month' => $month])">
                @if (! $report->declares(Capability::INTEGRITY))
                    <p class="text-sm italic text-ink-muted">{{ $notSent(__('these counts')) }}</p>
                @else
                    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                        @foreach ([
                            ['journal_entry_count', __('Entries made'), __('Entries recorded in the month.')],
                            ['unposted_count', __('Entered but never posted'), __('Started and left unfinished. A pile of these can hide a month that does not add up.')],
                            ['reversals', __('Entries reversed'), __('Normal for correcting mistakes; a rising number is worth asking about.')],
                            ['backdated_entries', __('Entered late'), __('Dated in this month but typed in after it ended.')],
                            ['audit_events', __('Actions in the audit trail'), $isHealth ? __('Everything the facility\'s own system logged.') : __('Everything the :one\'s own system logged.', institution_words_for($institution->type ?? null))],
                        ] as [$column, $label, $hint])
                            <div class="rounded border border-rule px-3 py-2">
                                <p class="text-xs text-ink-muted">{{ $label }}</p>
                                <p class="mt-0.5 font-serif text-xl text-ink tabular-nums">
                                    {{ $report->{$column} !== null ? number_format((int) $report->{$column}) : '—' }}
                                </p>
                                <p class="mt-1 text-[11px] leading-snug text-ink-muted">{{ $hint }}</p>
                            </div>
                        @endforeach
                    </div>
                @endif

                @if ($report->declares(Capability::LEDGER) && $report->total_debits !== null)
                    @php $offBy = round((float) $report->total_debits - (float) $report->total_credits, 2); @endphp
                    <div class="mt-4 border-t border-rule pt-3 text-sm">
                        <p class="text-ink-soft">
                            {{ __('Every entry has two sides, and the two sides should add up to the same. This month: :debits on one side, :credits on the other.', [
                                'debits' => money_text($report->total_debits),
                                'credits' => money_text($report->total_credits),
                            ]) }}
                            @if ($offBy == 0.0)
                                <span class="font-medium text-emerald-800">{{ __('They balance.') }}</span>
                            @else
                                <span class="font-semibold text-rose-700">{{ __('They are out by :amount.', ['amount' => money_text(abs($offBy))]) }}</span>
                            @endif
                        </p>
                    </div>
                @endif
            </x-card>
        </section>
        @endcan

        @if ($findings->isNotEmpty() || $hiddenFindings > 0)
            <section class="mb-8">
                <h2 class="mb-3 font-serif text-lg text-ink">{{ __('To look into for :month', ['month' => $month]) }}</h2>
                @if ($hiddenFindings > 0)
                    @include('body.partials.finding-hidden', ['hidden' => $hiddenFindings])
                @endif
                <div class="space-y-2">
                    @foreach ($findings as $finding)
                        @include('body.partials.finding-row', ['finding' => $finding])
                    @endforeach
                </div>
            </section>
        @endif

        <section class="mb-8">
            <x-drill-through :links="$drillThrough" :institution="$institution" :period="$period" />
        </section>

        {{-- Corrections are kept, never overwritten. --}}
        @if ($versions->count() > 1)
            <section>
                <h2 class="mb-1 text-sm font-semibold uppercase tracking-wide text-ink-muted">{{ __(':month was sent :count times', ['month' => $month, 'count' => $versions->count()]) }}</h2>
                <p class="mb-3 text-xs text-ink-muted">{{ __('Each time the :one\'s figures for a month change, it sends the month again. Every version is kept, so a change can always be seen.', institution_words_for($institution->type ?? null)) }}
                    @if ($comparesVersions)
                        <a href="{{ route('body.institutions.versions', ['institution' => $institution, 'period' => $period]) }}" class="no-print font-medium text-accent underline-offset-2 hover:underline">{{ __('See what changed') }}</a>
                    @endif
                </p>
                <div class="overflow-x-auto rounded border border-rule">
                    <table class="stack min-w-full divide-y divide-rule text-sm">
                        <thead class="bg-surface-sunk text-left text-xs uppercase tracking-wide text-ink-muted">
                            <tr>
                                <th class="px-4 py-2 font-semibold">{{ __('Version') }}</th>
                                <th class="px-4 py-2 font-semibold">{{ __('Sent') }}</th>
                                <th class="px-4 py-2 font-semibold">{{ __('The month was') }}</th>
                                @can('finance.view')<th class="px-4 py-2 text-right font-semibold">{{ __('Income less spending') }}</th>@endcan
                                <th class="px-4 py-2 font-semibold"></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-rule bg-surface">
                            @foreach ($versions as $version)
                                <tr>
                                    <td class="px-4 py-2 tabular-nums"><span class="sm:hidden">{{ __('Version') }}</span> {{ $version->sequence }}</td>
                                    <td data-label="{{ __('Sent') }}" class="px-4 py-2 text-ink-muted">{{ local_time($version->generated_at) }}</td>
                                    <td data-label="{{ __('The month was') }}" class="px-4 py-2 text-ink-soft">{{ $version->status === 'final' ? __('closed') : __('still open') }}</td>
                                    @can('finance.view')<td data-label="{{ __('Income less spending') }}" class="px-4 py-2 text-right tabular-nums">{{ $version->surplus_deficit !== null ? money_text($version->surplus_deficit) : '—' }}</td>@endcan
                                    <td class="px-4 py-2 text-xs">
                                        @if ($version->is_current)
                                            <span class="font-medium text-emerald-700">{{ __('in use') }}</span>
                                        @else
                                            <span class="text-ink-muted">{{ __('replaced, kept') }}</span>
                                        @endif
                                        @if ($version->is($report))
                                            <span class="ml-2 text-ink-muted">{{ __('on this page') }}</span>
                                        @else
                                            <a href="{{ route('body.institutions.monthly', array_filter(['institution' => $institution, 'period' => $period, 'version' => $version->is_current ? null : $version->sequence])) }}" class="no-print ml-2 text-accent underline-offset-2 hover:underline">{{ __('Open') }}</a>
                                        @endif
                                        @if ($comparesVersions && ! $loop->last)
                                            <a href="{{ route('body.institutions.versions', ['institution' => $institution, 'period' => $period, 'from' => $versions[$loop->index + 1]->sequence, 'to' => $version->sequence]) }}" class="no-print ml-2 text-accent underline-offset-2 hover:underline">{{ __('What changed') }}</a>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>
        @endif
    @endif

@endsection
