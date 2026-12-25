{{--
    A health facility's month: patients and activity, diagnoses and notifiable
    diseases, pharmacy, insurance claims, and cash and billing controls.
    Counts and amounts only; no patient is named, and a diagnosis seen fewer
    than five times shows as "fewer than 5", never as its number.

    Expects $report, $institution, $month and $notSent from the month page.
--}}
@php
    $health = \App\Support\HealthPosition::fromReport($report);
    $n = fn (?int $v) => count_text($v);
@endphp

{{-- ── Patients and activity ── --}}
<section id="patients" class="mb-8 scroll-mt-4">
    <h2 class="mb-1 font-serif text-lg text-ink">{{ __('Patients in :month', ['month' => $month]) }}</h2>

    @if (! $health?->activity)
        <p class="text-sm italic text-ink-muted">{{ $notSent(__('its patient figures for the month')) }}</p>
    @else
        <p class="mb-4 text-sm text-ink-muted">{{ __('Counted by the facility\'s own system for the month. No patient is named.') }}</p>

        @php
            $occupancy = $health->occupancy();
            $caesarean = $health->caesareanShare();
            // In a month still under way the bed-days are only the nights so far.
            $underWay = $report->period >= local_today()->format('Y-m');
            $tiles = [
                [__('Outpatient visits'), $n($health->outpatients()), __(':new new, :returning returning', ['new' => $n($health->count('outpatients_new')), 'returning' => $n($health->count('outpatients_returning'))]), null],
                [__('Admissions'), $n($health->count('admissions')), __(':discharges discharged', ['discharges' => $n($health->count('discharges'))]), null],
                [__('Beds used'), $occupancy !== null ? $occupancy.'%' : '—', $underWay
                        ? trans_choice('{1}Month still under way: 1 bed-day so far on :beds beds|[0,*]Month still under way: :days bed-days so far on :beds beds', (int) $health->count('bed_days'), ['beds' => $n($health->count('beds')), 'days' => $n($health->count('bed_days'))])
                        : trans_choice('{1}:beds beds, 1 bed-day used|[0,*]:beds beds, :days bed-days used', (int) $health->count('bed_days'), ['beds' => $n($health->count('beds')), 'days' => $n($health->count('bed_days'))]),
                    ! $underWay && $occupancy !== null && ($occupancy > 100 || $occupancy < 30) ? 'text-amber-800' : null],
                [__('Deaths'), $n($health->count('deaths')), trans_choice('{0}No maternal death|{1}One maternal death|[2,*]:count maternal deaths', (int) $health->count('maternal_deaths'), ['count' => $health->count('maternal_deaths')]),
                    $health->count('maternal_deaths') > 0 ? 'text-rose-700' : null],
                [__('Deliveries'), $n($health->deliveries()), $caesarean !== null ? __(':share% by caesarean', ['share' => $caesarean]) : __('none this month'), null],
                [__('Emergencies'), $n($health->count('emergencies')), __(':count referred elsewhere', ['count' => $n($health->count('referrals_out'))]), null],
                [__('Consultations'), $n($health->count('consultations')), null, null],
                [__('Laboratory tests'), $n($health->count('lab_tests')), __(':count imaging', ['count' => $n($health->count('imaging'))]), null],
            ];
        @endphp
        <div class="mb-6 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
            @foreach ($tiles as [$label, $value, $note, $tone])
                <div class="rounded border border-rule bg-surface p-4">
                    <p class="text-xs uppercase tracking-wide text-ink-muted">{{ $label }}</p>
                    <p class="mt-1 text-xl font-semibold tabular-nums {{ $tone }}">{{ $value }}</p>
                    @if ($note)
                        <p class="mt-1 text-xs {{ $tone ?? 'text-ink-muted' }}">{{ $note }}</p>
                    @endif
                </div>
            @endforeach
        </div>

        <div class="grid gap-6 lg:grid-cols-2">
            <x-card :title="__('Most common diagnoses')" :subtitle="__('By ICD-10 code. Under 5 cases shows as “fewer than 5”, so nobody can be picked out.')">
                @if ($health->diagnoses() === [])
                    <p class="text-sm italic text-ink-muted">{{ __('None listed this month.') }}</p>
                @else
                    <div class="-mx-4 overflow-x-auto">
                        <table class="min-w-full divide-y divide-rule text-sm">
                            <thead class="text-left text-xs uppercase tracking-wide text-ink-muted">
                                <tr>
                                    <th class="px-4 py-2 font-semibold">{{ __('Code') }}</th>
                                    <th class="px-4 py-2 font-semibold">{{ __('Diagnosis') }}</th>
                                    <th class="px-4 py-2 text-right font-semibold">{{ __('Cases') }}</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-rule">
                                @foreach ($health->diagnoses() as $row)
                                    <tr>
                                        <td class="px-4 py-2 font-mono text-xs text-ink-muted">{{ $row['code'] }}</td>
                                        <td class="px-4 py-2 text-ink-soft">{{ $row['name'] }}</td>
                                        <td class="whitespace-nowrap px-4 py-2 text-right tabular-nums">{{ $row['fewer_than_5'] ? __('fewer than 5') : count_text((int) $row['cases']) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </x-card>

            <x-card :title="__('Notifiable diseases')" :subtitle="__('Diseases the health authorities must be told about. Exact counts.')">
                @if ($health->notifiable() === [])
                    <p class="text-sm text-ink-soft">{{ __('None reported this month.') }}</p>
                @else
                    <ul class="divide-y divide-rule text-sm">
                        @foreach ($health->notifiable() as $row)
                            <li class="flex items-baseline justify-between gap-3 py-2">
                                <span class="font-medium text-rose-800">{{ $row['disease'] }}</span>
                                <span class="tabular-nums font-semibold text-rose-800">{{ trans_choice('{1}1 case|[2,*]:count cases', (int) $row['cases'], ['count' => count_text((int) $row['cases'])]) }}</span>
                            </li>
                        @endforeach
                    </ul>
                    <p class="mt-3 text-xs text-ink-muted">{{ __('Check that the facility has notified the district health service.') }}</p>
                @endif
            </x-card>
        </div>
    @endif
</section>

{{-- ── Pharmacy and insurance ── --}}
<section class="mb-8 grid gap-6 lg:grid-cols-2">
    <x-card :title="__('Pharmacy')" :subtitle="__('Stock at the end of :month.', ['month' => $month])">
        @if (! $health?->pharmacy)
            <p class="text-sm italic text-ink-muted">{{ $notSent(__('its pharmacy stock')) }}</p>
        @else
            @php
                $stock = $health->pharmacyMoney('stock_value');
                $expired = $health->pharmacyMoney('expired');
                $expiredShare = $stock && (float) $stock->value() > 0 ? share_number((float) $expired->value() / (float) $stock->value(), 1) : null;
            @endphp
            @can('finance.view')
            <dl class="divide-y divide-rule text-sm">
                <div class="flex items-baseline justify-between gap-4 py-2">
                    <dt class="text-ink-soft">{{ __('Stock value at month end') }}</dt>
                    <dd class="tabular-nums font-medium">{{ money_text($stock->value()) }}</dd>
                </div>
                <div class="flex items-baseline justify-between gap-4 py-2">
                    <dt class="text-ink-soft">{{ __('Expired or written off this month') }}</dt>
                    <dd class="tabular-nums font-medium {{ $expiredShare !== null && $expiredShare >= 2 ? 'text-amber-800' : '' }}">
                        {{ money_text($expired->value()) }}
                        @if ($expiredShare !== null && ! $expired->isZero())
                            <span class="block text-xs font-normal text-ink-muted">{{ __(':share% of the stock', ['share' => $expiredShare]) }}</span>
                        @endif
                    </dd>
                </div>
                <div class="flex items-baseline justify-between gap-4 py-2">
                    <dt class="text-ink-soft">{{ __('Expiring within 90 days') }}<span class="block text-xs text-ink-muted">{{ __('Still on the shelf: use it or move it before it is lost.') }}</span></dt>
                    <dd class="tabular-nums font-medium">{{ money_text($health->pharmacyMoney('expiring_90_days')->value()) }}</dd>
                </div>
                <div class="flex items-baseline justify-between gap-4 py-2">
                    <dt class="text-ink-soft">{{ __('Lost on stock counts') }}<span class="block text-xs text-ink-muted">{{ __('Counted on the shelf for less than the records say.') }}</span></dt>
                    <dd class="tabular-nums font-medium {{ ! $health->pharmacyMoney('adjustment_losses')->isZero() ? 'text-amber-800' : '' }}">{{ money_text($health->pharmacyMoney('adjustment_losses')->value()) }}</dd>
                </div>
            </dl>
            @endcan
            <p class="mt-4 text-xs font-semibold uppercase tracking-wide text-ink-muted">{{ __('Essential drugs out of stock') }}</p>
            @if ($health->outOfStock() === [])
                <p class="mt-1 text-sm text-ink-soft">{{ __('None.') }}</p>
            @else
                <ul class="mt-1 list-inside list-disc text-sm text-rose-800">
                    @foreach ($health->outOfStock() as $drug)
                        <li>{{ $drug }}</li>
                    @endforeach
                </ul>
            @endif
        @endif
    </x-card>

    @can('finance.view')
    <x-card :title="__('Insurance claims')" :subtitle="__('What insurers were billed and paid this month, and what they still owe.')">
        @if ($health?->insurers === null)
            <p class="text-sm italic text-ink-muted">{{ $notSent(__('its insurance claims')) }}</p>
        @elseif ($health->insurers === [])
            <p class="text-sm text-ink-soft">{{ __('No insurer is billed by this facility.') }}</p>
        @else
            @php $ins = $health->insuranceTotals(); @endphp
            <div class="-mx-4 overflow-x-auto">
                <table class="min-w-full divide-y divide-rule text-sm">
                    <thead class="text-left text-xs uppercase tracking-wide text-ink-muted">
                        <tr>
                            <th class="px-4 py-2 font-semibold">{{ __('Insurer') }}</th>
                            <th class="px-4 py-2 text-right font-semibold">{{ __('Billed') }}</th>
                            <th class="px-4 py-2 text-right font-semibold">{{ __('Paid') }}</th>
                            <th class="px-4 py-2 text-right font-semibold">{{ __('Refused') }}</th>
                            <th class="px-4 py-2 text-right font-semibold">{{ __('Still owed') }}</th>
                            <th class="px-4 py-2 text-right font-semibold">{{ __('Over 90 days') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-rule">
                        @foreach ($health->insurers as $insurer)
                            <tr>
                                <td class="px-4 py-2 text-ink-soft">{{ $insurer['name'] }}</td>
                                <td class="whitespace-nowrap px-4 py-2 text-right tabular-nums">{{ money_text($insurer['billed']) }}</td>
                                <td class="whitespace-nowrap px-4 py-2 text-right tabular-nums">{{ money_text($insurer['paid']) }}</td>
                                <td class="whitespace-nowrap px-4 py-2 text-right tabular-nums {{ (float) $insurer['refused'] > 0 ? 'text-amber-800' : 'text-ink-muted' }}">{{ money_text($insurer['refused']) }}</td>
                                <td class="whitespace-nowrap px-4 py-2 text-right tabular-nums font-medium">{{ money_text($insurer['outstanding']) }}</td>
                                <td class="whitespace-nowrap px-4 py-2 text-right tabular-nums {{ (float) ($insurer['ageing']['90_plus'] ?? 0) > 0 ? 'font-medium text-rose-700' : 'text-ink-muted' }}">{{ money_text($insurer['ageing']['90_plus'] ?? '0.00') }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                    @if (count($health->insurers) > 1)
                        <tfoot class="border-t-2 border-rule-strong font-medium">
                            <tr>
                                <td class="px-4 py-2 text-ink">{{ __('All insurers') }}</td>
                                @foreach (['billed', 'paid', 'refused', 'outstanding', 'over_90'] as $key)
                                    <td class="whitespace-nowrap px-4 py-2 text-right tabular-nums">{{ money_text($ins[$key]->value()) }}</td>
                                @endforeach
                            </tr>
                        </tfoot>
                    @endif
                </table>
            </div>
            <p class="mt-3 text-xs text-ink-muted">{{ __('Submitted this month: :amount. Refused claims are worth asking about: usually missing papers or care the insurer does not cover.', ['amount' => money_text($ins['submitted']->value())]) }}</p>
        @endif
    </x-card>
    @endcan
</section>

@can('finance.view')
{{-- ── Cash and billing controls ── --}}
<section class="mb-8">
    <x-card :title="__('Cash and billing controls')" :subtitle="__('Where money can leak in a facility: at the till, on receipts, in discounts and unpaid bills.')">
        @if (! $health?->controls)
            <p class="text-sm italic text-ink-muted">{{ $notSent(__('its cash and billing controls')) }}</p>
        @else
            @php
                $rows = [
                    ['cash_shortfalls', __('Cash counts that came up short'), __('A blind count at the till found less cash than the receipts say.'), 'text-rose-700'],
                    ['voided_receipts', __('Receipts voided or cancelled'), __('Each one is a bill that was raised and then taken away.'), 'text-amber-800'],
                    ['discounts', __('Discounts given'), __('Reductions on patients\' bills.'), null],
                    ['unpaid_emergencies', __('Emergency bills left unpaid'), __('Patients treated in an emergency who have not paid yet.'), null],
                ];
            @endphp
            <dl class="divide-y divide-rule text-sm">
                @foreach ($rows as [$key, $label, $help, $tone])
                    @php $pair = $health->control($key); @endphp
                    <div class="flex items-baseline justify-between gap-4 py-2">
                        <dt class="text-ink-soft">{{ $label }}<span class="block text-xs text-ink-muted">{{ $help }}</span></dt>
                        <dd class="whitespace-nowrap text-right tabular-nums font-medium {{ $pair['count'] > 0 ? $tone : '' }}">
                            {{ money_text($pair['value']->value()) }}
                            <span class="block text-xs font-normal text-ink-muted">{{ trans_choice('{0}none|{1}once|[2,*]:count times', $pair['count'], ['count' => count_text($pair['count'])]) }}</span>
                        </dd>
                    </div>
                @endforeach
                <div class="flex items-baseline justify-between gap-4 py-2">
                    <dt class="text-ink-soft">{{ __('Patient files opened outside working hours') }}<span class="block text-xs text-ink-muted">{{ __('Night and weekend work is normal in a hospital; a sudden rise is worth a question.') }}</span></dt>
                    <dd class="tabular-nums font-medium">{{ count_text((int) $health->afterHoursFiles()) }}</dd>
                </div>
            </dl>
        @endif
    </x-card>
</section>
@endcan
