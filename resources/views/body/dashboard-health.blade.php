@extends('layouts.console')

@section('title', __('Overview'))
@section('subtitle', period_text($period))

@php
    $user = auth()->user();
    $body = \App\Support\BodyContext::currentBody();
    $short = fn (string $m) => \Illuminate\Support\Carbon::createFromFormat('Y-m-d', $m.'-01')->translatedFormat('M');
    $mayStats = auth()->user()?->can('indicator.view');
    $analyse = $mayStats ? ($health->statistics->first(fn ($row) => str_starts_with($row->dataset->code, 'RMA')) ?? $health->statistics->first()) : null;

    // Whom to call: the same facilities, in the same words, as on the list of them and in the bubble.
    $toCall = $health->reporting->toCall;

    // Change since last month, only when both months come from the same facilities.
    $delta = fn (string $key, ?string $good = null) => \App\Support\HealthDelta::of($health->trends[$key], $good);
    $from = fn () => $health->reported < $health->expected ? trans_choice('{1}from :n of :all facility|[2,*]from :n of :all facilities', $health->expected, ['n' => $health->reported, 'all' => $health->expected]) : __('all facilities');
    $chartMonths = array_map(fn ($m) => \Illuminate\Support\Carbon::createFromFormat('Y-m-d', $m.'-01')->translatedFormat('M y'), $health->months);
    $charts = [
        'outpatients' => [__('Outpatient visits'), '#257de0'],
        'admissions' => [__('Admissions'), '#257de0'],
        'deliveries' => [__('Deliveries'), '#257de0'],
        'deaths' => [__('Deaths'), '#257de0'],
    ];
    $tones = ['amber' => 'bg-amber-50 text-amber-800 ring-amber-200', 'red' => 'bg-rose-50 text-rose-800 ring-rose-200', 'green' => 'bg-emerald-50 text-emerald-800 ring-emerald-200', 'violet' => 'bg-violet-50 text-violet-800 ring-violet-200'];
@endphp

@section('hero')
    @include('body.partials.hero', [
        'line' => ($body?->name).' · '.trans_choice('{1}1 health facility|[2,*]:count health facilities', $health->facilities->count(), ['count' => $health->facilities->count()]),
        'actions' => array_values(array_filter([
            $user->can('institution.view') ? ['label' => __('Dashboard'), 'url' => route('body.health.dashboard', ['period' => $period]), 'icon' => 'chart-pie', 'primary' => true] : null,
            $analyse ? ['label' => __('Analyse the statistics'), 'url' => route('body.indicators.analyse', ['dataset' => $analyse->dataset, 'period' => $period]), 'icon' => 'chart-bar'] : null,
            $toCall->isNotEmpty() ? ['label' => __('Who to call'), 'url' => '#reporting', 'icon' => 'phone', 'badge' => $toCall->count()] : null,
            $recent->senders->isNotEmpty() ? ['label' => __('Day by day'), 'url' => route('body.health.days'), 'icon' => 'calendar-event'] : null,
            ['label' => __('Disease alerts'), 'url' => route('body.health.diseases', ['period' => $period]), 'icon' => 'bug'],
            ['label' => __('Pharmacy and stock'), 'url' => route('body.health.pharmacy', ['period' => $period]), 'icon' => 'pill'],
            ['label' => __('Print'), 'url' => null, 'icon' => 'printer', 'print' => true],
        ])),
    ])
@endsection

@section('content')
    @if ($health->facilities->isEmpty())
        <div class="mb-8 rounded-2xl border border-dashed border-rule-strong bg-surface p-8 text-center text-sm text-ink-muted">
            {{ __('No health facilities are connected yet. Once one is, this page shows how it is doing.') }}
        </div>
    @else
        {{-- 1. WHAT NEEDS YOU, in one line of coloured pills. --}}
        @php
            $needs = [];
            if ($toCall->isNotEmpty()) {
                // This month and nothing of it: said plainly. Else the list below says which month, or which part.
                $plain = $toCall->every(fn ($row) => in_array($row->report->key, [\App\Support\ReportingState::MISSING, \App\Support\ReportingState::NEVER], true) && ! $row->report->other);
                $needs[] = ['amber', 'phone', $plain
                    ? trans_choice('{1}1 facility has not reported :month|[2,*]:count facilities have not reported :month', $toCall->count(), ['count' => $toCall->count(), 'month' => period_text($period)])
                    // One that never sent anything has not missed a month that is still running, or one from before its start.
                    : ($toCall->contains(fn ($row) => in_array($row->report->key, [\App\Support\ReportingState::RUNNING, \App\Support\ReportingState::BEFORE], true) && ! $row->report->other)
                        ? trans_choice('{1}1 facility to call about its reports|[2,*]:count facilities to call about their reports', $toCall->count(), ['count' => $toCall->count()])
                        : trans_choice('{1}1 facility has a month missing|[2,*]:count facilities have a month missing', $toCall->count(), ['count' => $toCall->count()])), '#reporting'];
            }
            foreach ($health->alerts->take(3) as $alert) {
                $needs[] = ['red', 'bug', __(':disease at :place: :n', ['disease' => $alert->disease, 'place' => $alert->institution->name, 'n' => trans_choice('{1}1 case|[2,*]:count cases', $alert->cases, ['count' => $alert->cases])]), '#alerts'];
            }
            // Notifiable diseases sent day by day in the last week: known before the month closes.
            foreach ($recent->diseases->take(3) as $disease) {
                $needs[] = ['red', 'bug', __(':disease in the last 7 days: :n at :places, last on :day', ['disease' => $disease->disease, 'n' => trans_choice('{1}1 case|[2,*]:count cases', $disease->total, ['count' => $disease->total]), 'places' => implode(', ', array_keys($disease->at)), 'day' => \App\Support\DayRange::short($disease->last)]), route('body.health.days').'#alerts'];
            }
            if ($health->stockouts->isNotEmpty()) {
                $needs[] = ['red', 'pill', trans_choice('{1}1 essential drug out of stock|[2,*]:count essential drugs out of stock', $health->stockouts->count(), ['count' => $health->stockouts->count()]), '#stock'];
            }
            if ($findingGroups->isNotEmpty()) {
                $needs[] = ['violet', 'zoom-question', trans_choice('{1}1 thing to look into|[2,*]:count things to look into', $findingGroups->count(), ['count' => $findingGroups->count()]), '#look-into'];
            }
        @endphp
        <section class="mb-6 flex flex-wrap items-center gap-2" aria-label="{{ __('What needs you') }}">
            <span class="mr-1 text-sm font-semibold text-ink">{{ __('What needs you') }}</span>
            @forelse ($needs as [$tone, $icon, $text, $href])
                <a href="{{ $href }}" class="inline-flex items-center gap-1.5 rounded-full px-3 py-1.5 text-[13px] font-semibold ring-1 ring-inset hover:brightness-95 {{ $tones[$tone] }}">{!! \App\Support\Icon::svg($icon, 'h-4 w-4') !!} {{ $text }}</a>
            @empty
                <span class="inline-flex items-center gap-1.5 rounded-full px-3 py-1.5 text-[13px] font-semibold ring-1 ring-inset {{ $tones['green'] }}">{!! \App\Support\Icon::svg('check', 'h-4 w-4') !!} {{ __('Nothing waiting on you for :month.', ['month' => period_text($period)]) }}</span>
            @endforelse
        </section>

        {{-- YESTERDAY, from the facilities that send their days. --}}
        @if ($recent->senders->isNotEmpty())
            @php
                $yesterday = end($recent->totals);
                $bits = $yesterday['from'] ? [
                    trans_choice('{1}1 outpatient visit|[2,*]:count outpatient visits', $yesterday['outpatients'], ['count' => count_text($yesterday['outpatients'])]),
                    trans_choice('{1}1 admission|[2,*]:count admissions', $yesterday['admissions'], ['count' => $yesterday['admissions']]),
                    trans_choice('{0}no delivery|{1}1 delivery|[2,*]:count deliveries', $yesterday['deliveries'], ['count' => $yesterday['deliveries']]),
                    trans_choice('{0}no death|{1}1 death|[2,*]:count deaths', $yesterday['deaths'], ['count' => $yesterday['deaths']]),
                ] : [];
            @endphp
            <a href="{{ route('body.health.days') }}" class="mb-6 flex flex-wrap items-center gap-x-4 gap-y-1 rounded-2xl border border-rule bg-surface px-5 py-3.5 shadow-[0_1px_2px_rgba(16,24,40,.05)] transition hover:-translate-y-px hover:shadow-[0_6px_16px_rgba(16,24,40,.10)]">
                <span class="flex items-center gap-2 text-sm font-bold text-ink">{!! \App\Support\Icon::svg('calendar-event', 'h-5 w-5 text-ink-soft') !!} {{ __('Yesterday') }} <span class="font-normal text-ink-muted">· {{ \App\Support\DayRange::short($yesterday['date']) }}</span></span>
                <span class="text-sm text-ink">{{ $bits ? implode(' · ', $bits) : __('Not sent yet.') }}</span>
                @if ($yesterday['maternal_deaths'])<span class="rounded-full bg-rose-50 px-2.5 py-0.5 text-xs font-bold text-rose-800 ring-1 ring-rose-200">{{ trans_choice('{1}1 maternal death|[2,*]:count maternal deaths', $yesterday['maternal_deaths'], ['count' => $yesterday['maternal_deaths']]) }}</span>@endif
                <span class="ml-auto text-xs text-ink-muted">{{ trans_choice('{1}from :n of :all facility that sends its days|[2,*]from :n of :all facilities that send their days', $recent->senders->count(), ['n' => $yesterday['from'], 'all' => $recent->senders->count()]) }} · <span class="font-semibold text-accent">{{ __('Day by day') }} →</span></span>
            </a>
        @endif

        {{-- 2. THE KEY FIGURES, each with its change and its year. --}}
        <section aria-label="{{ __('Key figures') }}" class="mb-6 grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
            @include('body.partials.health-reported-tile', ['reporting' => $health->reporting, 'href' => '#reporting', 'size' => 76, 'big' => 'text-[26px]'])
            <x-kpi :label="__('Outpatient visits')" :value="$health->totals['outpatients'] === null ? null : count_text($health->totals['outpatients'])" icon="stethoscope" tone="blue"
                   :delta="$delta('outpatients')" :series="$health->trends['outpatients']" :sub="$from()" />
            <x-kpi :label="__('Admissions')" :value="$health->totals['admissions'] === null ? null : count_text($health->totals['admissions'])" icon="bed" tone="violet"
                   :delta="$delta('admissions')" :series="$health->trends['admissions']" :sub="$health->occupancy === null ? $from() : __(':n% of beds used', ['n' => $health->occupancy])" />
            <x-kpi :label="__('Deliveries')" :value="$health->totals['deliveries'] === null ? null : count_text($health->totals['deliveries'])" icon="baby-carriage" tone="teal"
                   :delta="$delta('deliveries')" :series="$health->trends['deliveries']" :sub="$from()" />
            <x-kpi :label="__('Deaths')" :value="$health->totals['deaths'] === null ? null : count_text($health->totals['deaths'])" icon="heartbeat" tone="slate"
                   :delta="$delta('deaths', 'down')" :series="$health->trends['deaths']" :sub="$from()" />
            <x-kpi :label="__('Maternal deaths')" :value="$health->totals['maternal_deaths'] === null ? null : count_text($health->totals['maternal_deaths'])" icon="heart-broken" :tone="$health->totals['maternal_deaths'] ? 'red' : 'slate'"
                   :delta="$delta('maternal_deaths', 'down')" :series="$health->trends['maternal_deaths']" :sub="$health->totals['maternal_deaths'] ? __('Each one is reviewed.') : $from()" :alert="(bool) $health->totals['maternal_deaths']" />
            @include('body.partials.health-alert-tiles', ['alertsUrl' => '#alerts', 'stockUrl' => '#stock'])
        </section>

        {{-- 3. THE YEAR, to explore; and where reporting stands. --}}
        <section class="mb-6 grid gap-4 xl:grid-cols-3">
            <div class="rounded-2xl border border-rule bg-surface shadow-[0_1px_2px_rgba(16,24,40,.05)] xl:col-span-2" data-etp-tabs>
                <div class="flex flex-wrap items-center justify-between gap-3 border-b px-5 py-3.5" style="border-color: #f2f4f7">
                    <h2 class="flex items-center gap-2 text-[15px] font-bold text-ink">{!! \App\Support\Icon::svg('activity', 'h-5 w-5 text-ink-soft') !!} {{ __('The service over twelve months') }}</h2>
                    <div class="flex flex-wrap gap-1 rounded-lg bg-surface-sunk p-1 ring-1 ring-rule" role="tablist">
                        @foreach ($charts as $key => [$name])
                            <button type="button" role="tab" data-tab="{{ $key }}" aria-selected="{{ $loop->first ? 'true' : 'false' }}"
                                    class="rounded-md px-3 py-1 text-[13px] font-semibold text-ink-soft aria-selected:bg-white aria-selected:text-ink aria-selected:shadow-sm">{{ $name }}</button>
                        @endforeach
                    </div>
                </div>
                <div class="px-5 py-4">
                    @foreach ($charts as $key => [$name])
                        <div data-panel="{{ $key }}" @unless ($loop->first) hidden @endunless>
                            <x-chart type="column" :categories="$chartMonths" :series="[['name' => $name, 'values' => array_column($health->trends[$key], 'value')]]" :label="$name"
                                     :links="array_map(fn ($m) => route('body.dashboard', ['period' => $m]), $health->months)" />
                            <p class="mt-2 text-xs text-ink-muted">{{ __('Each month adds up the facilities that reported it; a month nobody reported is left empty, never drawn as zero. Click a month to open it.') }}</p>
                        </div>
                    @endforeach
                </div>
            </div>

            <div id="reporting" class="scroll-mt-16 rounded-2xl border border-rule bg-surface shadow-[0_1px_2px_rgba(16,24,40,.05)]">
                <div class="flex items-center justify-between border-b px-5 py-3.5" style="border-color: #f2f4f7">
                    <h2 class="flex items-center gap-2 text-[15px] font-bold text-ink">{!! \App\Support\Icon::svg('list-check', 'h-5 w-5 text-ink-soft') !!} {{ __('Reporting for :month', ['month' => period_text($period)]) }}</h2>
                </div>
                <div class="space-y-4 px-5 py-4">
                    @foreach ($health->statistics as $row)
                        @php $c = $row->completeness; $done = $c['complete'] + $c['partial']; $all = $c['expected']; @endphp
                        <{{ $mayStats ? 'a' : 'div' }} @if ($mayStats) href="{{ route('body.indicators.show', ['dataset' => $row->dataset, 'period' => $period]) }}" @endif class="block rounded-lg p-1 -m-1 {{ $mayStats ? 'hover:bg-surface-sunk' : '' }}">
                            <div class="flex items-baseline justify-between gap-3 text-sm">
                                <span class="truncate font-medium text-ink" title="{{ $row->dataset->name() }}">{{ $row->dataset->code }}</span>
                                <span class="tabular-nums font-semibold {{ $done >= $all ? 'text-emerald-700' : ($health->reporting->due > 0 || $health->reporting->expected === 0 ? 'text-ink-soft' : 'text-amber-700') }}">{{ __(':done of :all', ['done' => $done, 'all' => $all]) }}</span>
                            </div>
                            <div class="mt-1.5 flex h-2 overflow-hidden rounded-full bg-[#eaecf0]">
                                <div class="bg-emerald-500" style="width: {{ $all ? round($c['complete'] / $all * 100) : 0 }}%"></div>
                                <div class="bg-amber-400" style="width: {{ $all ? round($c['partial'] / $all * 100) : 0 }}%"></div>
                            </div>
                            <p class="mt-1 truncate text-xs text-ink-muted">{{ $row->dataset->name() }}</p>
                        </{{ $mayStats ? 'a' : 'div' }}>
                    @endforeach

                    <div>
                        @if ($toCall->isEmpty())
                            {{-- All of it in, or nobody late with it yet: the sentence of the schools' Overview, in facility words. --}}
                            <p class="text-sm {{ $health->reporting->tone === 'good' ? 'text-emerald-700' : 'text-ink-soft' }}">{{ $health->reporting->headline?->text }}</p>
                        @else
                            <p class="text-sm font-semibold text-ink">{{ __('Who to call') }}</p>
                            <ul class="mt-2 space-y-1">
                                @foreach ($toCall as $row)
                                    @php $institution = $row->institution; $bad = $row->report->tone === 'bad'; @endphp
                                    <li class="flex items-start gap-3 rounded-lg px-2 py-1.5 hover:bg-surface-sunk">
                                        <span class="flex h-8 w-8 flex-none items-center justify-center rounded-lg text-xs font-bold {{ $bad ? 'bg-rose-50 text-rose-800' : 'bg-amber-50 text-amber-800' }}">{{ collect(preg_split('/\s+/', $institution->name))->filter(fn ($w) => preg_match('/^\p{Lu}/u', $w))->take(2)->map(fn ($w) => mb_substr($w, 0, 1))->implode('') }}</span>
                                        <span class="min-w-0 flex-1">
                                            <a href="{{ route('body.institutions.show', $institution) }}" class="block truncate text-sm font-medium text-ink hover:underline">{{ $institution->name }}</a>
                                            <span class="block text-xs font-semibold {{ $bad ? 'text-rose-800' : 'text-amber-800' }}">{{ $row->report->text }}</span>
                                            @if ($row->report->note)<span class="block text-xs text-ink-muted">{{ $row->report->note }}</span>@endif
                                            <x-who-to-call :institution="$institution" />
                                        </span>
                                    </li>
                                @endforeach
                            </ul>
                            @if ($health->reporting->due > 0)
                                <p class="mt-2 text-xs text-ink-muted">{{ trans_choice('{1}1 facility has until :date to send :month.|[2,*]:count facilities have until :date to send :month.', $health->reporting->due, ['count' => $health->reporting->due, 'date' => \App\Support\ReportingState::dueBy(), 'month' => period_text($period)]) }}</p>
                            @endif
                        @endif
                    </div>
                </div>
            </div>
        </section>

        {{-- 4. DISEASES TO REPORT, AND MEDICINES THAT RAN OUT, side by side. --}}
        <section class="mb-6 grid gap-4 lg:grid-cols-2">
            <div id="alerts" class="scroll-mt-16 rounded-2xl border bg-surface shadow-[0_1px_2px_rgba(16,24,40,.05)] {{ $health->alerts->isNotEmpty() ? 'border-rose-200' : 'border-rule' }}">
                <div class="flex items-center justify-between border-b px-5 py-3.5" style="border-color: #f2f4f7">
                    <h2 class="flex items-center gap-2 text-[15px] font-bold text-ink">{!! \App\Support\Icon::svg('bug', 'h-5 w-5 text-ink-soft') !!} {{ __('Disease alerts') }}</h2>
                    <a href="{{ route('body.health.diseases', ['period' => $period]) }}" class="text-[13px] font-semibold text-accent hover:underline">{{ __('Twelve months') }} →</a>
                </div>
                @forelse ($health->alerts as $alert)
                    <a href="{{ route('body.institutions.monthly', ['institution' => $alert->institution, 'period' => $period]) }}#patients" class="flex items-center gap-3 border-b px-5 py-3 last:border-b-0 hover:bg-surface-sunk" style="border-color: #f2f4f7">
                        <span class="flex h-9 w-9 flex-none items-center justify-center rounded-xl bg-rose-50 text-rose-700">{!! \App\Support\Icon::svg('alert-triangle', 'h-5 w-5') !!}</span>
                        <span class="min-w-0 flex-1">
                            <span class="block font-semibold text-ink">{{ $alert->disease }}</span>
                            <span class="block truncate text-xs text-ink-muted">{{ $alert->institution->name }} · {{ $alert->last_month === null ? __('the month before was not sent') : __(':n the month before', ['n' => $alert->last_month]) }}</span>
                        </span>
                        <span class="flex-none rounded-full bg-rose-50 px-2.5 py-0.5 text-xs font-bold text-rose-700">{{ trans_choice('{1}1 case|[2,*]:count cases', $alert->cases, ['count' => $alert->cases]) }}</span>
                    </a>
                @empty
                    @include('body.partials.health-nothing', ['sent' => $health->reported, 'expected' => $health->expected,
                        'clear' => __('No notifiable disease reported for :month.', ['month' => period_text($period)]),
                        'unknown' => __('No facility has reported :month, so it is not known whether there was a notifiable disease.', ['month' => period_text($period)])])
                @endforelse
            </div>

            <div id="stock" class="scroll-mt-16 rounded-2xl border border-rule bg-surface shadow-[0_1px_2px_rgba(16,24,40,.05)]">
                <div class="flex items-center justify-between border-b px-5 py-3.5" style="border-color: #f2f4f7">
                    <h2 class="flex items-center gap-2 text-[15px] font-bold text-ink">{!! \App\Support\Icon::svg('pill', 'h-5 w-5 text-ink-soft') !!} {{ __('Essential drugs out of stock') }}</h2>
                    <a href="{{ route('body.health.pharmacy', ['period' => $period]) }}" class="text-[13px] font-semibold text-accent hover:underline">{{ __('Pharmacy and stock') }} →</a>
                </div>
                @forelse ($health->stockouts as $out)
                    <div class="flex items-center gap-3 border-b px-5 py-3 last:border-b-0" style="border-color: #f2f4f7">
                        <span class="flex h-9 w-9 flex-none items-center justify-center rounded-xl bg-amber-50 text-amber-700">{!! \App\Support\Icon::svg('pill', 'h-5 w-5') !!}</span>
                        <span class="min-w-0 flex-1">
                            <span class="block font-semibold text-ink">{{ $out->drug }}</span>
                            <span class="block truncate text-xs text-ink-muted">{{ $out->institution->name }}</span>
                        </span>
                        <span class="flex-none rounded-full px-2.5 py-0.5 text-xs font-bold {{ $out->months > 1 ? 'bg-rose-50 text-rose-700' : 'bg-amber-50 text-amber-800' }}">{{ trans_choice('{1}this month|[2,*]:count months running', $out->months, ['count' => $out->months]) }}</span>
                    </div>
                @empty
                    @include('body.partials.health-nothing', ['sent' => $health->stock_reported, 'expected' => $health->expected,
                        'clear' => __('No essential drug reported out of stock for :month.', ['month' => period_text($period)]),
                        'unknown' => __('No facility has sent its pharmacy figures for :month, so it is not known whether a drug ran out.', ['month' => period_text($period)])])
                @endforelse
            </div>
        </section>

        {{-- 5. THE FACILITIES SIDE BY SIDE. --}}
        @include('body.partials.health-facilities', ['rows' => $health->rows, 'period' => $period])

        {{-- 6. WHAT TO ASK ABOUT. --}}
        <section id="look-into" class="mb-8 scroll-mt-16">
            <div class="mb-3 flex items-center justify-between">
                <h2 class="flex items-center gap-2 text-[15px] font-bold text-ink">{!! \App\Support\Icon::svg('zoom-question', 'h-5 w-5 text-ink-soft') !!} {{ __('To look into') }} <span class="text-sm font-normal text-ink-muted">{{ __('Questions to ask, not proof of anything.') }}</span></h2>
                @can('finding.view')<a href="{{ route('body.findings.index') }}" class="text-[13px] font-semibold text-accent hover:underline">{{ __('See all') }} →</a>@endcan
            </div>
            @if ($hiddenFindings > 0)
                @include('body.partials.finding-hidden', ['hidden' => $hiddenFindings])
            @endif
            @if ($findingGroups->isEmpty())
                @if ($hiddenFindings === 0)<p class="rounded-2xl border border-rule bg-surface px-5 py-4 text-sm text-ink-muted">{{ __('Nothing at the moment.') }}</p>@endif
            @else
                <div class="space-y-2">
                    @foreach ($findingGroups->take(8) as $group)
                        @include('body.partials.finding-compact', ['group' => $group])
                    @endforeach
                </div>
            @endif
        </section>
    @endif
@endsection
