@extends('layouts.console')

@section('title', __('Day by day'))
@section('subtitle', $range->span())

@section('header-actions')
    <x-print-button />
    <div class="no-print flex items-center gap-1 rounded-xl border border-rule-strong bg-surface p-1 shadow-sm" role="group" aria-label="{{ __('Show by') }}">
        @foreach (['day' => __('By day'), 'week' => __('By week'), 'month' => __('By month')] as $value => $name)
            <a href="{{ request()->fullUrlWithQuery(['by' => $value]) }}" @class(['rounded-lg px-3 py-1.5 text-sm font-semibold', 'bg-accent text-white' => $by === $value, 'text-ink-soft hover:bg-surface-sunk' => $by !== $value]) @if ($by === $value) aria-current="true" @endif>{{ $name }}</a>
        @endforeach
    </div>
    <x-range-picker :range="$range" />
@endsection

@section('content')
    @php
        $d = $daily;
        $all = $facilities->count();
        $patients = $d->sendsPatients !== [];
        $showMoney = $money && $d->sendsMoney !== [];
        $short = fn (string $day) => \App\Support\DayRange::short($day);
        $series = fn (string $key) => array_map(fn ($row) => ['period' => $row['key'], 'value' => $row[$key]], $groups);
        $labels = array_column($groups, 'label');
        $each = ['day' => __('Each day'), 'week' => __('Each week'), 'month' => __('Each month')];
        $from = fn () => trans_choice('{0}no facility sent these days|{1}from 1 facility|[2,*]from :count facilities', count(array_filter($d->byInstitution, fn ($r) => $r->outpatients !== null)), ['count' => count(array_filter($d->byInstitution, fn ($r) => $r->outpatients !== null))]);
        $charts = ['outpatients' => __('Outpatient visits'), 'admissions' => __('Admissions'), 'deliveries' => __('Deliveries'), 'deaths' => __('Deaths')];
        $card = 'rounded-2xl border border-rule bg-surface shadow-[0_1px_2px_rgba(16,24,40,.05)]';
        $head = 'flex flex-wrap items-center justify-between gap-3 border-b px-5 py-3.5';
        $endsToday = $range->to >= local_today()->format('Y-m-d');
        // No day of these arrived: nothing is known, and nothing is "none".
        $anyDay = ($d->sum)('outpatients') !== null;
        $anyMoney = ($d->sum)('money_in') !== null;
    @endphp

    <p class="mb-5 max-w-3xl text-sm text-ink-soft">
        {{ __('What each facility sends for every day once the day has ended, inside its monthly report: today appears tomorrow morning. A day a facility did not send is left empty, never counted as zero. The monthly return stays the official figure.') }}
    </p>

    @if ($endsToday)
        <p class="mb-4 rounded-lg border border-amber-200 bg-amber-50 px-4 py-2.5 text-sm text-amber-800">{{ __('These days include today, which has not ended: nothing is sent for it until tomorrow.') }}</p>
    @endif

    @if ($d->senders->isEmpty())
        <div class="{{ $card }} max-w-3xl p-6">
            <h2 class="flex items-center gap-2 text-[15px] font-bold text-ink">{!! \App\Support\Icon::svg('calendar-event', 'h-5 w-5 text-ink-soft') !!} {{ __('No facility sends its days yet') }}</h2>
            <p class="mt-2 text-sm text-ink-soft">{{ __('A facility sends its days once its system has been updated to report format 1.10. Until then its figures arrive by the month, on the other pages. A facility whose figures are typed in here reports by the month only.') }}</p>
            <p class="mt-3 text-sm"><a href="{{ route('body.capabilities') }}" class="font-semibold text-accent hover:underline">{{ __('See what each facility sends') }} →</a></p>
        </div>
    @else
        {{-- Who sends. --}}
        <section class="mb-5 flex flex-wrap items-center gap-2 text-sm">
            <span class="font-semibold text-ink">{{ trans_choice('{1}:n of :all facility sends its days|[2,*]:n of :all facilities send their days', $all, ['n' => $d->senders->count(), 'all' => $all]) }}</span>
            @foreach ($d->senders as $institution)
                @php $row = $d->byInstitution[$institution->id]; @endphp
                <a href="{{ route('body.institutions.show', $institution) }}" class="rounded-full border border-rule bg-surface px-3 py-1 text-xs text-ink-soft hover:bg-surface-sunk" title="{{ __('Last day sent: :day', ['day' => $row->last ? \App\Support\DayRange::text($row->last) : '—']) }}">
                    {{ $institution->name }} · <span class="tabular-nums">{{ __(':n of :all days', ['n' => $row->days, 'all' => count($d->days)]) }}</span>
                </a>
            @endforeach
        </section>

        @if ($patients)
            {{-- The figures over the days picked. --}}
            <section aria-label="{{ __('Key figures') }}" class="mb-6 grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-3">
                <x-kpi :label="__('Outpatient visits')" :value="count_text(($d->sum)('outpatients'))" icon="stethoscope" tone="blue" :series="$series('outpatients')" :sub="$from()" />
                <x-kpi :label="__('Admissions')" :value="count_text(($d->sum)('admissions'))" icon="bed" tone="violet" :series="$series('admissions')" :sub="$from()" />
                <x-kpi :label="__('Deliveries')" :value="count_text(($d->sum)('deliveries'))" icon="baby-carriage" tone="teal" :series="$series('deliveries')" :sub="$from()" />
                <x-kpi :label="__('Deaths')" :value="count_text(($d->sum)('deaths'))" icon="heartbeat" :tone="($d->sum)('maternal_deaths') ? 'red' : 'slate'" :series="$series('deaths')"
                       :sub="($d->sum)('maternal_deaths') ? trans_choice('{1}1 maternal death: each one is reviewed.|[2,*]:count maternal deaths: each one is reviewed.', ($d->sum)('maternal_deaths'), ['count' => ($d->sum)('maternal_deaths')]) : ($anyDay ? __('No maternal death.') : $from())" :alert="(bool) ($d->sum)('maternal_deaths')" />
                <x-kpi :label="__('Emergencies')" :value="count_text(($d->sum)('emergencies'))" icon="first-aid-kit" tone="amber" :series="$series('emergencies')" :sub="$from()" />
                <x-kpi :label="__('Disease alerts')" :value="$anyDay ? (string) $d->diseases->count() : null" icon="bug" :tone="$d->diseases->isNotEmpty() ? 'red' : ($anyDay ? 'green' : 'slate')" href="#alerts"
                       :sub="$d->diseases->isEmpty() ? ($anyDay ? __('No notifiable disease in these days.') : $from()) : $d->diseases->pluck('disease')->implode(', ')" :alert="$d->diseases->isNotEmpty()" />
            </section>

            {{-- Notifiable diseases, week by week. --}}
            <section id="alerts" class="{{ $card }} mb-6 scroll-mt-16">
                <div class="{{ $head }}" style="border-color: #f2f4f7">
                    <h2 class="flex items-center gap-2 text-[15px] font-bold text-ink">{!! \App\Support\Icon::svg('bug', 'h-5 w-5 text-ink-soft') !!} {{ __('Notifiable diseases') }}</h2>
                    <span class="text-xs text-ink-muted">{{ __('Exact counts, from the days sent. Weeks run Monday to Sunday.') }}</span>
                </div>
                @if ($d->diseases->isEmpty() && ! $anyDay)
                    <p class="px-5 py-4 text-sm text-ink-muted">{{ __('No facility has sent these days, so it is not known whether there was a notifiable disease.') }}</p>
                @elseif ($d->diseases->isEmpty())
                    <p class="px-5 py-4 text-sm text-emerald-700">{{ __('No notifiable disease reported in these days.') }}</p>
                @else
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead class="bg-surface-sunk text-left text-xs text-ink-muted">
                                <tr>
                                    <th class="px-5 py-2 font-semibold">{{ __('Disease') }}</th>
                                    @foreach ($diseaseGroups as $group)<th class="whitespace-nowrap px-3 py-2 text-right font-semibold">{{ $group['label'] }}</th>@endforeach
                                    <th class="px-3 py-2 text-right font-semibold">{{ __('Cases') }}</th>
                                    <th class="px-5 py-2 font-semibold">{{ __('Where') }}</th>
                                    <th class="px-5 py-2 font-semibold">{{ __('Last seen') }}</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-rule">
                                @foreach ($d->diseases as $disease)
                                    <tr class="bg-rose-50/40">
                                        <td class="px-5 py-2 font-semibold text-rose-800">{{ $disease->disease }}</td>
                                        @foreach ($diseaseGroups as $group)@php $n = $group['diseases'][$disease->disease] ?? null; @endphp<td class="px-3 py-2 text-right tabular-nums {{ $n ? 'font-semibold text-rose-800' : 'text-ink-muted' }}">{{ $n ?? '·' }}</td>@endforeach
                                        <td class="px-3 py-2 text-right font-bold tabular-nums text-ink">{{ $disease->total }}</td>
                                        <td class="px-5 py-2 text-ink-soft">{{ collect($disease->at)->map(fn ($n, $where) => $where.' ('.$n.')')->implode(', ') }}</td>
                                        <td class="whitespace-nowrap px-5 py-2 text-ink-soft">{{ $short($disease->last) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <ul class="border-t border-rule px-5 py-3 text-xs text-ink-muted">
                        @foreach ($d->cases->sortByDesc('date')->take(12) as $case)
                            <li>{{ $short($case->date) }} · <span class="font-semibold text-ink">{{ $case->disease }}</span> · {{ trans_choice('{1}1 case|[2,*]:count cases', $case->cases, ['count' => $case->cases]) }} · {{ $case->institution }}</li>
                        @endforeach
                    </ul>
                @endif
            </section>

            {{-- Day by day, to explore. --}}
            <section class="{{ $card }} mb-6" data-etp-tabs>
                <div class="{{ $head }}" style="border-color: #f2f4f7">
                    <h2 class="flex items-center gap-2 text-[15px] font-bold text-ink">{!! \App\Support\Icon::svg('activity', 'h-5 w-5 text-ink-soft') !!} {{ $each[$by] }}</h2>
                    <div class="flex flex-wrap gap-1 rounded-lg bg-surface-sunk p-1 ring-1 ring-rule" role="tablist">
                        @foreach ($charts as $key => $name)
                            <button type="button" role="tab" data-tab="{{ $key }}" aria-selected="{{ $loop->first ? 'true' : 'false' }}" class="rounded-md px-3 py-1 text-[13px] font-semibold text-ink-soft aria-selected:bg-white aria-selected:text-ink aria-selected:shadow-sm">{{ $name }}</button>
                        @endforeach
                    </div>
                </div>
                <div class="px-5 py-4">
                    @foreach ($charts as $key => $name)
                        <div data-panel="{{ $key }}" @unless ($loop->first) hidden @endunless>
                            <x-chart type="column" :width="1100" :categories="$labels" :series="[['name' => $name, 'values' => array_column($groups, $key)]]" :label="$name" />
                        </div>
                    @endforeach
                    <p class="mt-2 text-xs text-ink-muted">{{ $by === 'day' ? __('Each day adds up the facilities that sent it; a day nobody sent is left empty, never drawn as zero.') : __('Each bar adds up the days the facilities sent in it; one nobody sent is left empty, never drawn as zero. The table below says how many days each holds.') }}</p>
                </div>
            </section>
        @endif

        @if ($showMoney)
            <section class="{{ $card }} mb-6">
                <div class="{{ $head }}" style="border-color: #f2f4f7">
                    <h2 class="flex items-center gap-2 text-[15px] font-bold text-ink">{!! \App\Support\Icon::svg('cash', 'h-5 w-5 text-ink-soft') !!} {{ $by === 'day' ? __('Money in and out, each day') : ($by === 'week' ? __('Money in and out, each week') : __('Money in and out, each month')) }}</h2>
                    <span class="text-sm text-ink-soft">@if ($anyMoney){{ __('In :in · out :out', ['in' => money_text(($d->sum)('money_in')), 'out' => money_text(($d->sum)('money_out'))]) }} {{ config('platform.currency') }}@else{{ __('Not sent for these days.') }}@endif</span>
                </div>
                <div class="px-5 py-4">
                    <x-chart type="column" :width="1100" :categories="$labels" :unit="config('platform.currency')"
                             :series="[['name' => __('Money in'), 'values' => array_map(fn ($v) => $v === null ? null : (float) $v, array_column($groups, 'money_in'))], ['name' => __('Money out'), 'values' => array_map(fn ($v) => $v === null ? null : (float) $v, array_column($groups, 'money_out'))]]"
                             :label="__('Money in and out, each day')" />
                    <p class="mt-2 text-xs text-ink-muted">{{ __('Received and paid out that day, all tills and accounts together, as each facility sent it.') }}</p>
                </div>
            </section>
        @endif

        @if ($d->stock !== [])
            <section id="stock" class="{{ $card }} mb-6 scroll-mt-16">
                <div class="{{ $head }}" style="border-color: #f2f4f7">
                    <h2 class="flex items-center gap-2 text-[15px] font-bold text-ink">{!! \App\Support\Icon::svg('pill', 'h-5 w-5 text-ink-soft') !!} {{ __('Essential drugs out of stock') }}</h2>
                    <span class="text-xs text-ink-muted">{{ __('At the close of each facility\'s last day sent') }}</span>
                </div>
                <ul class="divide-y divide-rule">
                    @foreach ($d->stock as $row)
                        <li class="px-5 py-3 text-sm">
                            <p class="font-semibold text-ink">{{ $row->institution->name }} <span class="font-normal text-ink-muted">· {{ $short($row->on) }}</span></p>
                            @if ($row->out === [])
                                <p class="text-emerald-700">{{ __('Nothing out of stock.') }}</p>
                            @else
                                <ul class="mt-1 flex flex-wrap gap-2">
                                    @foreach ($row->out as $drug => $since)
                                        <li class="rounded-full bg-rose-50 px-2.5 py-0.5 text-xs font-semibold text-rose-800 ring-1 ring-rose-200">{{ $drug }} · {{ $since === $range->from ? __('out since before :day', ['day' => $short($since)]) : __('out since :day', ['day' => $short($since)]) }}</li>
                                    @endforeach
                                </ul>
                            @endif
                            @if ($row->restocked)
                                <p class="mt-1 text-xs text-ink-muted">{{ __('Out during these days, back since: :drugs', ['drugs' => implode(', ', $row->restocked)]) }}</p>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif

        {{-- Facility by facility. --}}
        <section class="{{ $card }} mb-6 overflow-hidden">
            <div class="{{ $head }}" style="border-color: #f2f4f7">
                <h2 class="flex items-center gap-2 text-[15px] font-bold text-ink">{!! \App\Support\Icon::svg('building-hospital', 'h-5 w-5 text-ink-soft') !!} {{ __('Facility by facility, :length', ['length' => $range->length()]) }}</h2>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="bg-surface-sunk text-left text-xs text-ink-muted">
                        <tr>
                            <th class="px-5 py-2 font-semibold">{{ __('Facility') }}</th>
                            <th class="px-3 py-2 font-semibold">{{ __('Days sent') }}</th>
                            <th class="px-3 py-2 font-semibold">{{ __('Last day sent') }}</th>
                            @if ($patients)@foreach ($charts as $name)<th class="px-3 py-2 text-right font-semibold">{{ $name }}</th>@endforeach @endif
                            @if ($showMoney)<th class="px-3 py-2 text-right font-semibold">{{ __('Money in') }}</th><th class="px-5 py-2 text-right font-semibold">{{ __('Money out') }}</th>@endif
                            @if (array_filter($ownLinks))<th class="px-5 py-2 font-semibold">{{ __('In its own system') }}</th>@endif
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-rule">
                        @foreach (collect($d->byInstitution)->sortBy(fn ($r) => [$r->parts === [] ? 1 : 0, $r->institution->name]) as $row)
                            <tr>
                                <td class="px-5 py-2"><a href="{{ route('body.institutions.show', $row->institution) }}" class="font-medium text-ink hover:underline">{{ $row->institution->name }}</a></td>
                                @if ($row->parts === [])
                                    <td colspan="{{ 2 + ($patients ? count($charts) : 0) + ($showMoney ? 2 : 0) }}" class="px-3 py-2 text-xs italic text-ink-muted">{{ __('reports by the month only') }}</td>
                                @else
                                    <td class="px-3 py-2 tabular-nums {{ $row->days < count($d->days) ? 'font-semibold text-amber-700' : 'text-ink-soft' }}">{{ __(':n of :all', ['n' => $row->days, 'all' => count($d->days)]) }}</td>
                                    <td class="whitespace-nowrap px-3 py-2 text-ink-soft">{{ $row->last ? $short($row->last) : '—' }}</td>
                                    @if ($patients)@foreach ($charts as $key => $name)<td class="px-3 py-2 text-right tabular-nums">{{ count_text($row->{$key}) }}</td>@endforeach @endif
                                    @if ($showMoney)<td class="px-3 py-2 text-right tabular-nums">{{ $row->money_in === null ? '—' : money_text($row->money_in) }}</td><td class="px-5 py-2 text-right tabular-nums">{{ $row->money_out === null ? '—' : money_text($row->money_out) }}</td>@endif
                                @endif
                                @if (array_filter($ownLinks))
                                    <td class="whitespace-nowrap px-5 py-2 text-xs">
                                        @foreach ($ownLinks[$row->institution->id] ?? [] as $link)
                                            <a href="{{ $link->url }}" target="_blank" rel="noopener noreferrer" class="mr-2 font-semibold text-accent hover:underline" title="{{ $link->blurb }}">{{ $link->label }} ↗</a>
                                        @endforeach
                                    </td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>

        {{-- Day by day, as a table to read or print. --}}
        <section class="{{ $card }} mb-6 overflow-hidden">
            <div class="{{ $head }}" style="border-color: #f2f4f7">
                <h2 class="flex items-center gap-2 text-[15px] font-bold text-ink">{!! \App\Support\Icon::svg('list-numbers', 'h-5 w-5 text-ink-soft') !!} {{ $by === 'day' ? __('The days in a table') : ($by === 'week' ? __('The weeks in a table') : __('The months in a table')) }}</h2>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="bg-surface-sunk text-left text-xs text-ink-muted">
                        <tr>
                            <th class="px-5 py-2 font-semibold">{{ $by === 'day' ? __('Day') : ($by === 'week' ? __('Week') : __('Month')) }}</th>
                            @unless ($by === 'day')<th class="px-3 py-2 font-semibold">{{ __('Days sent') }}</th>@endunless
                            <th class="px-3 py-2 font-semibold">{{ __('Facilities that sent') }}</th>
                            @if ($patients)@foreach (['outpatients' => __('Outpatient visits'), 'admissions' => __('Admissions'), 'deliveries' => __('Deliveries'), 'deaths' => __('Deaths'), 'maternal_deaths' => __('Maternal deaths'), 'emergencies' => __('Emergencies'), 'referrals_out' => __('Referred out')] as $name)<th class="px-3 py-2 text-right font-semibold">{{ $name }}</th>@endforeach @endif
                            @if ($showMoney)<th class="px-3 py-2 text-right font-semibold">{{ __('Money in') }}</th><th class="px-5 py-2 text-right font-semibold">{{ __('Money out') }}</th>@endif
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-rule">
                        @foreach (array_reverse($groups) as $row)
                            @php $weekend = $by === 'day' && in_array(\Illuminate\Support\Carbon::createFromFormat('!Y-m-d', $row['key'])->dayOfWeekIso, [6, 7], true); @endphp
                            <tr @class(['bg-surface-sunk/60' => $weekend])>
                                <td class="whitespace-nowrap px-5 py-1.5 font-medium text-ink">{{ $row['label'] }}</td>
                                @unless ($by === 'day')<td class="px-3 py-1.5 tabular-nums {{ $row['days_sent'] < count($row['days']) ? 'text-amber-700' : 'text-ink-soft' }}">{{ __(':n of :all', ['n' => $row['days_sent'], 'all' => count($row['days'])]) }}</td>@endunless
                                <td class="px-3 py-1.5 tabular-nums {{ $row['from'] < $d->senders->count() ? 'text-amber-700' : 'text-ink-soft' }}">{{ __(':n of :all', ['n' => $row['from'], 'all' => $d->senders->count()]) }}</td>
                                @if ($patients)@foreach (\App\Services\DailyService::COUNTS as $key)<td class="px-3 py-1.5 text-right tabular-nums {{ $row[$key] === null ? 'text-ink-muted' : '' }} {{ $key === 'maternal_deaths' && $row[$key] ? 'font-bold text-rose-700' : '' }}">{{ count_text($row[$key]) }}</td>@endforeach @endif
                                @if ($showMoney)<td class="px-3 py-1.5 text-right tabular-nums">{{ $row['money_in'] === null ? '—' : money_text($row['money_in']) }}</td><td class="px-5 py-1.5 text-right tabular-nums">{{ $row['money_out'] === null ? '—' : money_text($row['money_out']) }}</td>@endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif
@endsection
