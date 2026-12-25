{{--
    The health facilities side by side for a month: patients, beds, deaths,
    births, drugs out, and, for those given "See the money", what insurers owe
    and cash short. Expects $rows (objects with institution and month, a
    HealthPosition or null) and $period.
--}}
@php
    $sent = $rows->filter(fn ($r) => $r->month?->activity);
    // One still being set up is not left out of the total: nobody waits for it yet.
    $counted = $rows->filter(fn ($r) => $r->institution->counts($r->month !== null))->count();
    // A total of nobody is not zero.
    $sum = fn (string ...$keys) => $sent->isEmpty() ? null : (int) $sent->sum(fn ($r) => array_sum(array_map(fn ($key) => $r->month->count($key) ?? 0, $keys)));
    $dash = '<span class="text-xs italic text-ink-muted">'.e(__('not sent')).'</span>';
    $money = auth()->user()->can('finance.view');
@endphp
<section id="health" class="mb-8 scroll-mt-4">
    <h2 class="mb-1 text-sm font-semibold uppercase tracking-wide text-ink-muted">{{ __('Health facilities in :month', ['month' => period_text($period)]) }}</h2>
    <p class="mb-3 text-xs text-ink-muted">{{ $money ? __('Patients, maternity, pharmacy, insurers and cash, facility by facility. Click a name for its full month.') : __('Patients, maternity and pharmacy, facility by facility. Click a name for its full month.') }}</p>

    <div class="overflow-x-auto rounded border border-rule">
        <table class="min-w-full divide-y divide-rule text-sm">
            <thead class="bg-surface-sunk text-left text-xs uppercase tracking-wide text-ink-muted">
                <tr>
                    <th class="px-4 py-2 font-semibold">{{ __('Facility') }}</th>
                    <th class="px-4 py-2 text-right font-semibold">{{ __('Outpatients') }}</th>
                    <th class="px-4 py-2 text-right font-semibold">{{ __('Admitted') }}</th>
                    <th class="px-4 py-2 text-right font-semibold">{{ __('Beds used') }}</th>
                    <th class="px-4 py-2 text-right font-semibold">{{ __('Deaths') }}</th>
                    <th class="px-4 py-2 text-right font-semibold">{{ __('Deliveries') }}</th>
                    <th class="px-4 py-2 text-right font-semibold">{{ __('Drugs out') }}</th>
                    @if ($money)
                        <th class="px-4 py-2 text-right font-semibold">{{ __('Insurers owe') }}</th>
                        <th class="px-4 py-2 text-right font-semibold">{{ __('Cash short') }}</th>
                    @endif
                </tr>
            </thead>
            <tbody class="divide-y divide-rule bg-surface">
                @foreach ($rows as $row)
                    @php $h = $row->month; $ins = $h?->insuranceTotals(); $short = $h?->control('cash_shortfalls'); @endphp
                    <tr>
                        <td class="px-4 py-2">
                            <a href="{{ route('body.institutions.monthly', ['institution' => $row->institution, 'period' => $period]) }}#patients" class="font-medium text-ink underline-offset-2 hover:underline">{{ $row->institution->name }}</a>
                            @foreach ($h?->notifiable() ?? [] as $disease)
                                <span class="ml-1 rounded bg-rose-100 px-1.5 py-0.5 text-xs font-semibold text-rose-800">{{ $disease['disease'] }}</span>
                            @endforeach
                        </td>
                        @if ($h?->activity)
                            <td class="px-4 py-2 text-right tabular-nums">{{ count_text($h->outpatients()) }}</td>
                            <td class="px-4 py-2 text-right tabular-nums">{{ count_text($h->count('admissions')) }}</td>
                            <td class="px-4 py-2 text-right tabular-nums {{ $h->occupancy() !== null && ($h->occupancy() > 100 || $h->occupancy() < 30) ? 'text-amber-800' : '' }}">{{ $h->occupancy() !== null ? $h->occupancy().'%' : '—' }}</td>
                            <td class="px-4 py-2 text-right tabular-nums">
                                {{ count_text($h->count('deaths')) }}
                                @if ($h->count('maternal_deaths') > 0)
                                    <span class="block text-xs font-semibold text-rose-700">{{ trans_choice('{1}1 maternal|[2,*]:count maternal', $h->count('maternal_deaths'), ['count' => $h->count('maternal_deaths')]) }}</span>
                                @endif
                            </td>
                            <td class="px-4 py-2 text-right tabular-nums">
                                {{ count_text($h->deliveries()) }}
                                @if ($h->caesareanShare() !== null)
                                    <span class="block text-xs text-ink-muted">{{ __(':share% caesarean', ['share' => $h->caesareanShare()]) }}</span>
                                @endif
                            </td>
                        @else
                            {{-- Under each heading, or the first four look empty. --}}
                            @for ($n = 0; $n < 5; $n++)
                                <td class="px-4 py-2 text-right">{!! $dash !!}</td>
                            @endfor
                        @endif
                        <td class="px-4 py-2 text-right tabular-nums {{ $h?->pharmacy && $h->outOfStock() !== [] ? 'font-medium text-rose-700' : '' }}">{!! $h?->pharmacy ? e(count_text(count($h->outOfStock()))) : $dash !!}</td>
                        @if ($money)
                            <td class="px-4 py-2 text-right tabular-nums">
                                {!! $ins ? e(money_text($ins['outstanding']->value())) : $dash !!}
                                @if ($ins && ! $ins['over_90']->isZero())
                                    <span class="block text-xs text-rose-700">{{ __(':amount over 90 days', ['amount' => money_text($ins['over_90']->value())]) }}</span>
                                @endif
                            </td>
                            <td class="px-4 py-2 text-right tabular-nums {{ $short && $short['count'] > 0 ? 'font-medium text-rose-700' : '' }}">{!! $short ? e(money_text($short['value']->value())) : $dash !!}</td>
                        @endif
                    </tr>
                @endforeach
            </tbody>
            @if ($rows->count() > 1)
                <tfoot class="border-t-2 border-rule-strong bg-surface-sunk font-medium">
                    <tr>
                        <td class="px-4 py-2 text-ink">
                            {{ __('All facilities') }}
                            @if ($sent->count() < $counted)
                                <span class="block text-xs font-normal text-ink-muted">{{ __('From :sent of :all only', ['sent' => $sent->count(), 'all' => $counted]) }}</span>
                            @endif
                        </td>
                        <td class="px-4 py-2 text-right tabular-nums">{{ count_text($sum('outpatients_new', 'outpatients_returning')) }}</td>
                        <td class="px-4 py-2 text-right tabular-nums">{{ count_text($sum('admissions')) }}</td>
                        <td></td>
                        <td class="px-4 py-2 text-right tabular-nums">{{ count_text($sum('deaths')) }}</td>
                        <td class="px-4 py-2 text-right tabular-nums">{{ count_text($sum('deliveries_normal', 'deliveries_caesarean')) }}</td>
                        <td colspan="{{ $money ? 3 : 1 }}"></td>
                    </tr>
                </tfoot>
            @endif
        </table>
    </div>
</section>
