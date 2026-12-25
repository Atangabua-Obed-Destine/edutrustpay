@extends('layouts.console')

@section('title', __('Dashboard'))
@section('subtitle', __('The service at a glance, :month', ['month' => period_text($period)]))

{{--
    The director's dashboard: the health service in a few large charts. Each
    <section data-slide> is one slide in presentation mode (desk.js,
    initPresent): the button, or P, shows them full screen one at a time.
    Every chart leads on: a month opens that month, a facility its own month.
--}}

@section('header-actions')
    <button type="button" data-etp-present class="inline-flex items-center gap-1.5 rounded bg-accent px-3 py-1.5 text-sm font-semibold text-white hover:brightness-110">
        {!! \App\Support\Icon::svg('presentation', 'h-4 w-4') !!} {{ __('Present') }}
    </button>
    <x-print-button />
    <x-month-picker :period="$period" />
@endsection

@php
    $label = fn (string $m) => \Illuminate\Support\Carbon::createFromFormat('Y-m-d', $m.'-01')->translatedFormat('M y');
    $monthLabels = array_map($label, $months);
    $here = fn (string $m) => route('body.health.dashboard', ['period' => $m]);
    $monthLinks = array_map($here, $months);
    $from = $health->reported < $health->expected ? __('from :n of :all facilities', ['n' => $health->reported, 'all' => $health->expected]) : __('all facilities');
    $delta = fn (string $key, ?string $good = null) => \App\Support\HealthDelta::of($health->trends[$key], $good);
    $card = 'rounded-2xl border border-rule bg-surface p-5 shadow-[0_1px_2px_rgba(16,24,40,.05)]';
    $h2 = 'flex items-center gap-2 text-[17px] font-bold text-ink';
    $note = 'mt-2 text-xs text-ink-muted';
@endphp

@section('content')
@if ($health->expected === 0)
    <div class="rounded-2xl border border-dashed border-rule-strong bg-surface p-8 text-center text-sm text-ink-muted">
        {{ __('No health facilities are connected yet. Once one is, this page shows how the service is doing.') }}
    </div>
@else
<div data-slides class="space-y-8">

    {{-- 1. THE MONTH AT A GLANCE --}}
    <section data-slide data-slide-title="{{ __('The month at a glance') }}" aria-label="{{ __('The month at a glance') }}">
        <h2 class="{{ $h2 }} mb-3">{!! \App\Support\Icon::svg('layout-dashboard', 'h-5 w-5 text-ink-soft') !!} {{ __('The month at a glance') }} <span class="text-sm font-normal text-ink-muted">· {{ period_text($period) }}</span></h2>
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <a href="{{ route('body.dashboard', ['period' => $period]) }}#reporting" class="flex items-center gap-4 {{ $card }} p-4 transition hover:-translate-y-px">
                <x-ring :value="$health->reported" :max="$health->expected" :size="84" :color="$health->missing->isEmpty() ? '#16a34a' : '#f59e0b'" :label="__(':n of :all reported', ['n' => $health->reported, 'all' => $health->expected])" />
                <div class="min-w-0">
                    <p class="text-[13px] font-medium text-ink-soft">{{ __('Reported for :month', ['month' => period_text($period)]) }}</p>
                    <p class="text-[28px] font-bold leading-tight tabular-nums text-ink">{{ $health->reported }} <span class="text-base font-medium text-ink-muted">{{ __('of :n', ['n' => $health->expected]) }}</span></p>
                    <p class="text-xs {{ $health->missing->isEmpty() ? 'text-emerald-700' : 'font-semibold text-amber-700' }}">{{ $health->missing->isEmpty() ? __('Every facility has reported.') : trans_choice('{1}1 still to call|[2,*]:count still to call', $health->missing->count(), ['count' => $health->missing->count()]) }}</p>
                </div>
            </a>
            <x-kpi :label="__('Outpatient visits')" :value="$health->totals['outpatients'] === null ? null : count_text($health->totals['outpatients'])" icon="stethoscope" tone="blue"
                   :delta="$delta('outpatients')" :series="$health->trends['outpatients']" :sub="$from" href="#twelve" />
            <x-kpi :label="__('Admissions')" :value="$health->totals['admissions'] === null ? null : count_text($health->totals['admissions'])" icon="bed" tone="violet"
                   :delta="$delta('admissions')" :series="$health->trends['admissions']" :sub="$health->occupancy === null ? $from : __(':n% of beds used', ['n' => $health->occupancy])" href="#twelve" />
            <x-kpi :label="__('Deliveries')" :value="$health->totals['deliveries'] === null ? null : count_text($health->totals['deliveries'])" icon="baby-carriage" tone="teal"
                   :delta="$delta('deliveries')" :series="$health->trends['deliveries']" :sub="$from" href="#twelve" />
            <x-kpi :label="__('Deaths')" :value="$health->totals['deaths'] === null ? null : count_text($health->totals['deaths'])" icon="heartbeat" tone="slate"
                   :delta="$delta('deaths', 'down')" :series="$health->trends['deaths']" :sub="$from" href="#twelve" />
            <x-kpi :label="__('Maternal deaths')" :value="$health->totals['maternal_deaths'] === null ? null : count_text($health->totals['maternal_deaths'])" icon="heart-broken" :tone="$health->totals['maternal_deaths'] ? 'red' : 'slate'"
                   :delta="$delta('maternal_deaths', 'down')" :series="$health->trends['maternal_deaths']" :sub="$health->totals['maternal_deaths'] ? __('Each one is reviewed.') : $from" :alert="(bool) $health->totals['maternal_deaths']" />
            <x-kpi :label="__('Disease alerts')" :value="(string) $health->alerts->count()" icon="bug" :tone="$health->alerts->isNotEmpty() ? 'red' : 'green'" :href="route('body.health.diseases', ['period' => $period])"
                   :sub="$health->alerts->isEmpty() ? __('No notifiable disease reported.') : $health->alerts->pluck('disease')->unique()->implode(', ')" :alert="$health->alerts->isNotEmpty()" />
            <x-kpi :label="__('Essential drugs out')" :value="(string) $health->stockouts->count()" icon="pill" :tone="$health->stockouts->isNotEmpty() ? 'red' : 'green'" :href="route('body.health.pharmacy', ['period' => $period])"
                   :sub="$health->stockouts->isEmpty() ? __('Nothing out of stock.') : trans_choice('{1}At 1 facility|[2,*]At :count facilities', $health->stockouts->pluck('institution.id')->unique()->count(), ['count' => $health->stockouts->pluck('institution.id')->unique()->count()])" :alert="$health->stockouts->isNotEmpty()" />
        </div>
    </section>

    {{-- 2. WHO REPORTED, MONTH BY MONTH --}}
    <section data-slide data-slide-title="{{ __('Who reported, month by month') }}" class="{{ $card }}" aria-label="{{ __('Who reported, month by month') }}">
        <h2 class="{{ $h2 }}">{!! \App\Support\Icon::svg('list-check', 'h-5 w-5 text-ink-soft') !!} {{ __('Who reported, month by month') }}</h2>
        <div class="mt-4 grid gap-6 xl:grid-cols-5">
            <div class="xl:col-span-2">
                <x-chart type="column" :height="240" :scale-to="$health->expected" :categories="$monthLabels" :series="[['name' => __('Facilities that reported'), 'values' => $reportedBy]]" :links="$monthLinks" :label="__('Facilities that reported')" />
                <p class="{{ $note }}">{{ __('How many of the :n facilities sent each month. Click a month to open it.', ['n' => $health->expected]) }}</p>
            </div>
            <div class="overflow-x-auto xl:col-span-3">
                <table class="min-w-full text-xs">
                    <thead>
                        <tr class="text-ink-muted">
                            <th class="py-1.5 pr-3 text-left font-semibold">{{ __('Health facility') }}</th>
                            @foreach ($monthLabels as $m)<th class="px-0.5 py-1.5 text-center font-semibold">{{ $m }}</th>@endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($sentGrid as $row)
                            <tr>
                                <th class="max-w-[14rem] truncate py-1 pr-3 text-left font-medium"><a href="{{ route('body.institutions.show', $row->institution) }}" class="text-ink hover:underline">{{ $row->institution->name }}</a></th>
                                @foreach ($row->months as $i => $sent)
                                    <td class="px-0.5 py-1 text-center">
                                        @if ($sent)
                                            <a href="{{ route('body.institutions.monthly', ['institution' => $row->institution, 'period' => $months[$i]]) }}" title="{{ $row->institution->name }} · {{ $monthLabels[$i] }}: {{ __('reported') }}"
                                               class="inline-flex h-6 w-full min-w-6 items-center justify-center rounded bg-emerald-500 text-white hover:bg-emerald-600">{!! \App\Support\Icon::svg('check', 'h-3.5 w-3.5') !!}</a>
                                        @else
                                            <span title="{{ $row->institution->name }} · {{ $monthLabels[$i] }}: {{ __('not sent') }}" class="inline-block h-6 w-full min-w-6 rounded bg-[#f2f4f7] ring-1 ring-inset ring-[#eaecf0]"><span class="sr-only">{{ __('not sent') }}</span></span>
                                        @endif
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                <p class="{{ $note }}"><span class="inline-block h-2.5 w-2.5 rounded-sm bg-emerald-500 align-middle"></span> {{ __('reported') }} · <span class="inline-block h-2.5 w-2.5 rounded-sm bg-[#f2f4f7] ring-1 ring-[#eaecf0] align-middle"></span> {{ __('not sent: missing, never a zero') }}. {{ __('Click a green square for that facility\'s month.') }}</p>
            </div>
        </div>
    </section>

    {{-- 3. THE SERVICE OVER TWELVE MONTHS --}}
    <section id="twelve" data-slide data-slide-title="{{ __('The service over twelve months') }}" class="{{ $card }} scroll-mt-16" aria-label="{{ __('The service over twelve months') }}">
        <h2 class="{{ $h2 }}">{!! \App\Support\Icon::svg('activity', 'h-5 w-5 text-ink-soft') !!} {{ __('The service over twelve months') }}</h2>
        <div class="mt-4 grid gap-x-8 gap-y-6 lg:grid-cols-2">
            @foreach (['outpatients' => __('Outpatient visits'), 'admissions' => __('Admissions'), 'deliveries' => __('Deliveries'), 'deaths' => __('Deaths')] as $key => $name)
                <div>
                    <h3 class="mb-1 text-sm font-semibold text-ink">{{ $name }}</h3>
                    <x-chart type="column" :height="220" :categories="$monthLabels" :series="[['name' => $name, 'values' => array_column($health->trends[$key], 'value')]]" :links="$monthLinks" :label="$name" />
                </div>
            @endforeach
        </div>
        <p class="{{ $note }}">{{ __('Each month adds up the facilities that reported it; a month nobody reported is left empty, never drawn as zero. Click a month to open it.') }}</p>
    </section>

    {{-- 4. THE FACILITIES SIDE BY SIDE --}}
    <section data-slide data-slide-title="{{ __('The facilities side by side, :month', ['month' => period_text($period)]) }}" class="{{ $card }}" aria-label="{{ __('The facilities side by side') }}">
        <h2 class="{{ $h2 }}">{!! \App\Support\Icon::svg('building-hospital', 'h-5 w-5 text-ink-soft') !!} {{ __('The facilities side by side') }} <span class="text-sm font-normal text-ink-muted">· {{ period_text($period) }}</span></h2>
        <div class="mt-4 grid gap-x-8 gap-y-6 lg:grid-cols-2">
            @foreach ([
                'outpatients' => [__('Outpatient visits'), null, 0],
                'deliveries' => [__('Deliveries'), null, 0],
                'occupancy' => [__('Beds used'), '%', 0],
                'caesarean' => [__('Deliveries by caesarean'), '%', 0],
            ] as $key => [$name, $unit, $decimals])
                @php $c = $sideBySide[$key]; @endphp
                <div>
                    <h3 class="mb-1 text-sm font-semibold text-ink">{{ $name }}@if ($unit) <span class="font-normal text-ink-muted">· %</span>@endif</h3>
                    <x-chart type="bar" :width="640" :categories="$c->categories" :series="[['name' => $name, 'values' => $c->values]]" :links="$c->links" :unit="$unit" :decimals="$decimals" :label="$name" />
                </div>
            @endforeach
        </div>
        <p class="{{ $note }}">{{ __('A facility that has not reported shows a dash, never a zero. Beds used: nights spent in beds over the nights available. Click a facility for its month.') }}</p>
    </section>

    {{-- 5. DIAGNOSES AND DISEASES --}}
    <section data-slide data-slide-title="{{ __('Diagnoses and notifiable diseases') }}" class="grid gap-6 xl:grid-cols-2" aria-label="{{ __('Diagnoses and notifiable diseases') }}">
        <div class="{{ $card }}">
            <h2 class="{{ $h2 }}">{!! \App\Support\Icon::svg('report-medical', 'h-5 w-5 text-ink-soft') !!} {{ __('Most common diagnoses') }} <span class="text-sm font-normal text-ink-muted">· {{ period_text($period) }}</span></h2>
            @if ($diagnoses->isEmpty())
                <p class="mt-4 text-sm text-ink-muted">{{ __('No diagnoses reported for :month.', ['month' => period_text($period)]) }}</p>
            @else
                @php $most = max(1, (int) $diagnoses->max('cases')); @endphp
                <ol class="mt-4 space-y-2.5">
                    @foreach ($diagnoses as $d)
                        @php $shown = $d['cases'] > 0 ? count_text($d['cases']) : __('fewer than 5'); @endphp
                        <li title="{{ $d['code'] }} {{ $d['name'] }}: {{ $shown }}">
                            <div class="flex items-baseline justify-between gap-3 text-sm">
                                <span class="min-w-0 truncate text-ink"><span class="mr-1.5 rounded bg-surface-sunk px-1.5 py-0.5 font-mono text-[11px] text-ink-soft ring-1 ring-rule">{{ $d['code'] }}</span>{{ $d['name'] }}</span>
                                <span class="flex-none tabular-nums font-semibold {{ $d['cases'] > 0 ? 'text-ink' : 'text-ink-muted' }}">{{ $shown }}</span>
                            </div>
                            <div class="mt-1 h-2 rounded-full bg-[#f2f4f7]"><div class="h-2 rounded-full bg-[#257de0]" style="width: {{ round($d['cases'] / $most * 100, 1) }}%"></div></div>
                            @if ($d['small'] && $d['cases'] > 0)<p class="mt-0.5 text-[11px] text-ink-muted">{{ trans_choice('{1}and fewer than 5 at 1 more facility|[2,*]and fewer than 5 at :count more facilities', $d['small'], ['count' => $d['small']]) }}</p>@endif
                        </li>
                    @endforeach
                </ol>
                <p class="{{ $note }}">{{ __('Added up from each facility\'s ten most common diagnoses, by ICD-10 code; a diagnosis outside a facility\'s ten is not counted there. :From.', ['from' => $from]) }}</p>
            @endif
        </div>

        <div class="{{ $card }}">
            <div class="flex items-center justify-between gap-3">
                <h2 class="{{ $h2 }}">{!! \App\Support\Icon::svg('bug', 'h-5 w-5 text-ink-soft') !!} {{ __('Notifiable diseases') }}</h2>
                <a href="{{ route('body.health.diseases') }}" class="text-[13px] font-semibold text-accent hover:underline">{{ __('Disease alerts') }} →</a>
            </div>
            @if ($diseases === [])
                <p class="mt-4 flex items-center gap-2 text-sm text-ink-muted">{!! \App\Support\Icon::svg('check', 'h-5 w-5 text-emerald-600') !!} {{ __('No notifiable disease reported in these twelve months.') }}</p>
            @else
                <div class="mt-4 overflow-x-auto">
                    <table class="min-w-full text-xs">
                        <thead><tr class="text-ink-muted"><th class="py-1.5 pr-3 text-left font-semibold">{{ __('Disease') }}</th>@foreach ($monthLabels as $m)<th class="px-0.5 py-1.5 text-center font-semibold">{{ $m }}</th>@endforeach</tr></thead>
                        <tbody>
                            @foreach ($diseases as $disease => $byMonth)
                                <tr>
                                    <th class="py-1 pr-3 text-left font-medium text-ink">{{ $disease }}</th>
                                    @foreach ($months as $i => $m)
                                        @php $n = $byMonth[$m] ?? null; @endphp
                                        <td class="px-0.5 py-1 text-center">
                                            @if ($n)
                                                <a href="{{ route('body.health.diseases', ['range' => 'custom', 'from' => $m, 'to' => $m]) }}" title="{{ $disease }} · {{ $monthLabels[$i] }}: {{ $n }}"
                                                   class="inline-flex h-6 w-full min-w-6 items-center justify-center rounded font-bold {{ $n >= 10 ? 'bg-rose-600 text-white' : 'bg-rose-100 text-rose-800' }} hover:brightness-95">{{ $n }}</a>
                                            @else
                                                <span class="inline-block h-6 w-full min-w-6 rounded bg-[#f9fafb]" title="{{ $disease }} · {{ $monthLabels[$i] }}: {{ $reportedBy[$i] ? __('none reported') : __('nobody reported') }}"></span>
                                            @endif
                                        </td>
                                    @endforeach
                                </tr>
                            @endforeach
                            <tr class="text-ink-muted"><th class="pt-2 pr-3 text-left font-normal">{{ __('Facilities that reported') }}</th>@foreach ($reportedBy as $n)<td class="pt-2 text-center tabular-nums">{{ $n }}/{{ $health->expected }}</td>@endforeach</tr>
                        </tbody>
                    </table>
                </div>
                <p class="{{ $note }}">{{ __('Exact cases, as the facilities sent them. A month a facility did not report is not counted as no cases: the last line says how many reported.') }}</p>
            @endif
        </div>
    </section>

    {{-- 6. ESSENTIAL MEDICINES --}}
    <section data-slide data-slide-title="{{ __('Essential drugs out of stock') }}" class="{{ $card }}" aria-label="{{ __('Essential drugs out of stock') }}">
        <div class="flex items-center justify-between gap-3">
            <h2 class="{{ $h2 }}">{!! \App\Support\Icon::svg('pill', 'h-5 w-5 text-ink-soft') !!} {{ __('Essential drugs out of stock, month by month') }}</h2>
            <a href="{{ route('body.health.pharmacy', ['period' => $period]) }}" class="text-[13px] font-semibold text-accent hover:underline">{{ __('Pharmacy and stock') }} →</a>
        </div>
        <div class="mt-4 overflow-x-auto">
            <table class="min-w-full text-xs">
                <thead><tr class="text-ink-muted"><th class="py-1.5 pr-3 text-left font-semibold">{{ __('Health facility') }}</th>@foreach ($monthLabels as $m)<th class="px-0.5 py-1.5 text-center font-semibold">{{ $m }}</th>@endforeach</tr></thead>
                <tbody>
                    @foreach ($stockGrid as $row)
                        <tr>
                            <th class="max-w-[14rem] truncate py-1 pr-3 text-left font-medium"><a href="{{ route('body.institutions.show', $row->institution) }}" class="text-ink hover:underline">{{ $row->institution->name }}</a></th>
                            @foreach ($row->months as $i => $n)
                                <td class="px-0.5 py-1 text-center">
                                    @if ($n === null)
                                        <span class="inline-flex h-6 w-full min-w-6 items-center justify-center rounded bg-[#f9fafb] text-ink-muted" title="{{ $row->institution->name }} · {{ $monthLabels[$i] }}: {{ __('not sent') }}">·</span>
                                    @else
                                        <a href="{{ route('body.health.pharmacy', ['period' => $months[$i]]) }}" title="{{ $row->institution->name }} · {{ $monthLabels[$i] }}: {{ $n ? trans_choice('{1}1 essential drug out|[2,*]:count essential drugs out', $n, ['count' => $n]) : __('nothing out of stock') }}"
                                           class="inline-flex h-6 w-full min-w-6 items-center justify-center rounded font-bold hover:brightness-95 {{ $n === 0 ? 'bg-emerald-100 text-emerald-800' : ($n >= 3 ? 'bg-rose-600 text-white' : 'bg-amber-200 text-amber-900') }}">{{ $n === 0 ? '✓' : $n }}</a>
                                    @endif
                                </td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <p class="{{ $note }}">{{ __('✓ nothing out · a number: how many essential drugs were out at the end of the month · a grey dot: the pharmacy part did not arrive. Click a month for the pharmacy page.') }}</p>
    </section>
</div>
@endif
@endsection
