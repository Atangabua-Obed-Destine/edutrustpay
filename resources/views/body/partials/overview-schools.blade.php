{{--
    The Overview's list of schools: did the report arrive (and whom to call if
    it did not), are the rules followed, is there something to ask, and the
    fees. $rows come from OverviewService; the rest from the Overview itself.
--}}
@php
    $healthOnly = $institutions->isNotEmpty() && $institutions->every(fn ($i) => $i->type === \EdutrustPay\Contract\Capability::HEALTH_TYPE);
    $seesMoney = auth()->user()->can('finance.view');
@endphp
<div class="overflow-x-auto rounded border border-rule">
    <table class="stack min-w-full divide-y divide-rule text-sm">
        <thead class="bg-surface-sunk text-left text-xs uppercase tracking-wide text-ink-muted">
            <tr>
                <th class="px-4 py-2 font-semibold">{{ ucfirst($overview->one) }}</th>
                <th class="px-4 py-2 font-semibold">{{ __('Report for :month', ['month' => period_text($period)]) }}</th>
                @if ($compliance)
                    <th class="px-4 py-2 font-semibold">{{ $overview->oneSchool ? __('Rules') : __('Your rules') }}</th>
                @endif
                <th class="px-4 py-2 font-semibold">{{ __('To look into') }}</th>
                @if ($healthOnly)
                    <th class="px-4 py-2 text-right font-semibold">{{ __('Outpatient visits') }}</th>
                    <th class="px-4 py-2 text-right font-semibold">{{ __('Owed by insurers') }}</th>
                @elseif ($seesMoney)
                    <th class="px-4 py-2 text-right font-semibold">{{ __('Fees collected so far') }}</th>
                    <th class="px-4 py-2 text-right font-semibold">{{ __('Fees owed') }}</th>
                @endif
            </tr>
        </thead>
        <tbody class="divide-y divide-rule bg-surface">
            @foreach ($rows as $row)
                <tr>
                    <td class="px-4 py-2.5">
                        <a href="{{ route('body.institutions.show', ['institution' => $row->institution, 'period' => $period]) }}"
                           class="font-medium text-ink underline-offset-2 hover:underline">{{ $row->institution->name }}</a>
                    </td>
                    <td data-label="{{ __('Report') }}" class="px-4 py-2.5 {{ $toneText[$row->report->tone] }}">
                        <span class="block">
                            {{ $row->report->text }}
                            @if ($row->report->note)
                                <span class="block text-xs font-normal text-ink-muted">{{ $row->report->note }}</span>
                            @endif
                            {{-- No report: the next step is a call, so the number stands here. --}}
                            @if (in_array($row->report->key, ['missing', 'waiting'], true) && ! $overview->oneSchool)
                                <x-who-to-call :institution="$row->institution" />
                            @endif
                        </span>
                    </td>
                    @if ($compliance)
                        <td data-label="{{ $overview->oneSchool ? __('Rules') : __('Your rules') }}" class="px-4 py-2.5 {{ $toneText[$row->rules->tone] }}">
                            <a href="{{ route('body.compliance.index', $filter->query()) }}" class="underline-offset-2 hover:underline">{{ $row->rules->text }}</a>
                        </td>
                    @endif
                    <td data-label="{{ __('To look into') }}" class="px-4 py-2.5 text-ink-soft">
                        <span class="block">
                            @if ($row->issues->count > 0)
                                <a href="{{ auth()->user()->can('finding.view') ? route('body.findings.index', ['institution' => $row->institution->uuid]) : '#look-into' }}" class="underline-offset-2 hover:underline">
                                    {{ $row->issues->count }}
                                    @if ($row->issues->urgent > 0)
                                        <span class="text-xs text-amber-700">({{ __(':count needing action', ['count' => $row->issues->urgent]) }})</span>
                                    @elseif ($row->issues->overdue > 0)
                                        <span class="text-xs text-rose-700">({{ trans_choice('{1}1 reply overdue|[2,*]:count replies overdue', $row->issues->overdue, ['count' => $row->issues->overdue]) }})</span>
                                    @elseif ($row->issues->waiting > 0)
                                        <span class="text-xs text-ink-muted">({{ __(':count asked, waiting', ['count' => $row->issues->waiting]) }})</span>
                                    @endif
                                </a>
                            @elseif ($row->issues->hidden === 0)
                                <span class="text-ink-muted">{{ __('nothing') }}</span>
                            @endif
                            @if ($row->issues->hidden > 0)
                                <span class="block text-xs text-ink-muted">{{ trans_choice('{1}1 about money, not shown to you|[2,*]:count about money, not shown to you', $row->issues->hidden, ['count' => $row->issues->hidden]) }}</span>
                            @endif
                        </span>
                    </td>
                    @if ($healthOnly)
                        @php $hm = \App\Support\HealthPosition::fromReport($position['reports']->get($row->institution->id)); $hi = $hm?->insuranceTotals(); @endphp
                        <td data-label="{{ __('Outpatient visits') }}" class="px-4 py-2.5 text-right tabular-nums">{!! $hm?->activity ? e(count_text($hm->outpatients())) : '<span class="text-xs italic text-ink-muted">'.e(__('not sent')).'</span>' !!}</td>
                        <td data-label="{{ __('Owed by insurers') }}" class="px-4 py-2.5 text-right tabular-nums">{!! $hi ? e(money_text($hi['outstanding']->value())) : '<span class="text-xs italic text-ink-muted">'.e(__('not sent')).'</span>' !!}</td>
                    @elseif ($seesMoney)
                        <td data-label="{{ __('Fees collected so far') }}" class="px-4 py-2.5 text-right"><x-figure :figure="$row->collected" /></td>
                        <td data-label="{{ __('Fees owed') }}" class="px-4 py-2.5 text-right"><x-figure :figure="$row->owed" /></td>
                    @endif
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
