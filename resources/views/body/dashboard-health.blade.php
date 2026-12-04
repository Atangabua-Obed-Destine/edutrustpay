@extends('layouts.console')

@section('title', __('Overview'))
@section('subtitle', period_text($period))

@section('header-actions')
    <x-print-button />
    <form method="GET" class="flex items-center gap-2">
        <label for="period" class="text-sm text-ink-muted">{{ __('Month') }}</label>
        <select name="period" id="period" onchange="this.form.submit()" class="rounded border-rule-strong bg-surface py-1.5 text-sm">
            @foreach ($periodOptions as $option)
                <option value="{{ $option }}" @selected($option === $period)>{{ period_text($option) }}</option>
            @endforeach
        </select>
    </form>
@endsection

@section('content')
    @php
        $user = auth()->user();
        $roleName = $user->roles->first()?->display_name;
        $words = ['outpatients' => __('Outpatient visits'), 'admissions' => __('Admissions'), 'deliveries' => __('Deliveries'), 'deaths' => __('Deaths'), 'maternal_deaths' => __('Maternal deaths')];
        $tile = 'flex min-w-0 flex-col rounded border border-rule bg-surface px-4 py-3';
    @endphp

    {{-- 0. WHO THIS IS FOR. --}}
    <section class="mb-6 flex flex-wrap items-end justify-between gap-x-6 gap-y-2">
        <div class="min-w-0">
            <p class="font-serif text-xl leading-snug text-ink">{{ __('Welcome, :name', ['name' => $user->name]) }}</p>
            <p class="mt-1 max-w-3xl text-sm text-ink-soft">
                @if ($health->expected === 0)
                    {{ __('This console will show how each of your health facilities is doing, its patients, births, deaths, diseases and medicines, once the first one is connected.') }}
                @else
                    {{ __('How your :count health facilities stand for :month: who has reported, the service\'s patients, births and deaths, the diseases to report, and the medicines that ran out.', ['count' => $health->expected, 'month' => period_text($period)]) }}
                @endif
            </p>
        </div>
        <div class="flex flex-wrap items-center gap-x-4 gap-y-1 text-sm">
            @if ($roleName)<span class="text-ink-muted">{{ __('Signed in as :role', ['role' => $roleName]) }}</span>@endif
            <a href="{{ route('body.guide') }}" class="font-medium text-ink underline underline-offset-2 hover:text-ink-soft">{{ __('How this console works') }}</a>
        </div>
    </section>

    @if ($health->expected === 0)
        <div class="mb-8 rounded border border-dashed border-rule-strong bg-surface p-8 text-center text-sm text-ink-muted">
            {{ __('No health facilities are connected yet. Once one is, this page shows how it is doing.') }}
        </div>
    @else
        {{-- 1. KEY FIGURES: who reported first, then what needs acting on. --}}
        <section aria-label="{{ __('Key figures') }}" class="mb-6 grid grid-cols-2 gap-3 xl:grid-cols-4">
            <a href="#reporting" class="{{ $tile }} hover:border-rule-strong">
                <span class="text-xs font-medium text-ink-muted">{{ __('Reported for :month', ['month' => period_text($period)]) }}</span>
                <span class="mt-1 text-2xl font-semibold tabular-nums text-ink">{{ $health->reported }} <span class="text-sm font-normal text-ink-muted">{{ __('of :n', ['n' => $health->expected]) }}</span></span>
                <span class="mt-1 text-xs {{ $health->missing->isEmpty() ? 'text-emerald-700' : 'text-amber-800' }}">{{ $health->missing->isEmpty() ? __('Every facility has reported.') : trans_choice('{1}1 still to call|[2,*]:count still to call', $health->missing->count(), ['count' => $health->missing->count()]) }}</span>
            </a>
            <a href="#alerts" class="{{ $tile }} hover:border-rule-strong">
                <span class="text-xs font-medium text-ink-muted">{{ __('Disease alerts') }}</span>
                <span class="mt-1 text-2xl font-semibold tabular-nums {{ $health->alerts->isNotEmpty() ? 'text-rose-700' : 'text-ink' }}">{{ $health->alerts->count() }}</span>
                <span class="mt-1 text-xs text-ink-soft">{{ $health->alerts->isEmpty() ? __('No notifiable disease reported.') : $health->alerts->pluck('disease')->unique()->implode(', ') }}</span>
            </a>
            <a href="#stock" class="{{ $tile }} hover:border-rule-strong">
                <span class="text-xs font-medium text-ink-muted">{{ __('Essential drugs out') }}</span>
                <span class="mt-1 text-2xl font-semibold tabular-nums {{ $health->stockouts->isNotEmpty() ? 'text-rose-700' : 'text-ink' }}">{{ $health->stockouts->count() }}</span>
                <span class="mt-1 text-xs text-ink-soft">{{ $health->stockouts->isEmpty() ? __('Nothing out of stock.') : trans_choice('{1}At 1 facility|[2,*]At :count facilities', $health->stockouts->pluck('institution.id')->unique()->count(), ['count' => $health->stockouts->pluck('institution.id')->unique()->count()]) }}</span>
            </a>
            <a href="{{ route('body.findings.index') }}" class="{{ $tile }} hover:border-rule-strong">
                <span class="text-xs font-medium text-ink-muted">{{ __('To look into') }}</span>
                <span class="mt-1 text-2xl font-semibold tabular-nums text-ink">{{ $findingGroups->count() }}</span>
                <span class="mt-1 text-xs text-ink-soft">{{ __('Questions to ask, not proof of anything.') }}</span>
            </a>
        </section>

        {{-- 2. WHO HAS REPORTED, AND WHO TO CALL. --}}
        <section id="reporting" class="mb-8 scroll-mt-4">
            <h2 class="mb-2 text-sm font-semibold uppercase tracking-wide text-ink-muted">{{ __('Reporting for :month', ['month' => period_text($period)]) }}</h2>
            <div class="grid gap-4 lg:grid-cols-2">
                <div class="rounded border border-rule bg-surface p-4">
                    <p class="text-sm font-medium text-ink">{{ __('Monthly report') }}</p>
                    @if ($health->missing->isEmpty())
                        <p class="mt-1 text-sm text-emerald-700">{{ __('All :n facilities have sent :month.', ['n' => $health->expected, 'month' => period_text($period)]) }}</p>
                    @else
                        <p class="mt-1 text-sm text-ink-soft">{{ __('Not yet sent, with who to call:') }}</p>
                        <ul class="mt-1 divide-y divide-rule text-sm">
                            @foreach ($health->missing as $institution)
                                <li class="flex flex-wrap items-baseline justify-between gap-2 py-1.5">
                                    <a href="{{ route('body.institutions.show', $institution) }}" class="font-medium text-ink hover:underline">{{ $institution->name }}</a>
                                    <span class="text-xs text-ink-muted">{{ collect([$institution->contact_name, $institution->contact_phone])->filter()->implode(' · ') ?: __('no contact recorded') }}</span>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </div>
                <div class="rounded border border-rule bg-surface p-4">
                    <p class="text-sm font-medium text-ink">{{ __('Statistics (RMA, CHS)') }}</p>
                    @forelse ($health->statistics as $row)
                        @php $c = $row->completeness; $done = $c['complete'] + $c['partial']; $all = $c['institutions']->count(); @endphp
                        <a href="{{ route('body.indicators.show', ['dataset' => $row->dataset, 'period' => $period]) }}" class="mt-2 flex items-baseline justify-between gap-3 text-sm hover:underline">
                            <span class="text-ink-soft">{{ $row->dataset->name() }}</span>
                            <span class="tabular-nums {{ $done < $all ? 'text-amber-800' : 'text-emerald-700' }}">{{ __(':done of :all', ['done' => $done, 'all' => $all]) }}</span>
                        </a>
                    @empty
                        <p class="mt-1 text-sm text-ink-muted">{{ __('No statistics assigned yet.') }} @can('indicator.manage')<a href="{{ route('body.indicators.index') }}" class="text-accent hover:underline">{{ __('Set them up') }}</a>@endcan</p>
                    @endforelse
                </div>
            </div>
        </section>

        {{-- 3. THE SERVICE OVER A YEAR. Each total says how many facilities it comes from. --}}
        <section class="mb-8">
            <h2 class="mb-2 text-sm font-semibold uppercase tracking-wide text-ink-muted">{{ __('Across the service') }}</h2>
            <div class="grid grid-cols-2 gap-3 lg:grid-cols-3 xl:grid-cols-6">
                @foreach ($words as $key => $label)
                    <div class="{{ $tile }}">
                        <span class="text-xs font-medium text-ink-muted">{{ $label }}</span>
                        <span class="mt-1 text-xl font-semibold tabular-nums {{ $key === 'maternal_deaths' && $health->totals[$key] ? 'text-rose-700' : 'text-ink' }}">{{ $health->totals[$key] === null ? '—' : count_text($health->totals[$key]) }}</span>
                        <x-sparkline :series="$health->trends[$key]" :label="$label" />
                        @if ($health->reported < $health->expected && $health->totals[$key] !== null)
                            <span class="text-[11px] text-ink-muted">{{ __('from :n of :all', ['n' => $health->reported, 'all' => $health->expected]) }}</span>
                        @endif
                    </div>
                @endforeach
                <div class="{{ $tile }}">
                    <span class="text-xs font-medium text-ink-muted">{{ __('Beds used') }}</span>
                    <span class="mt-1 text-xl font-semibold tabular-nums text-ink">{{ $health->occupancy === null ? '—' : $health->occupancy.'%' }}</span>
                    <span class="text-[11px] text-ink-muted">{{ __('nights in beds over nights available') }}</span>
                </div>
            </div>
        </section>

        {{-- 4. DISEASES THE AUTHORITIES MUST BE TOLD ABOUT. --}}
        <section id="alerts" class="mb-8 scroll-mt-4">
            <div class="mb-2 flex items-center justify-between">
                <h2 class="text-sm font-semibold uppercase tracking-wide text-ink-muted">{{ __('Disease alerts') }}</h2>
                <a href="{{ route('body.health.diseases', ['period' => $period]) }}" class="text-sm text-ink-muted hover:underline">{{ __('Twelve months') }}</a>
            </div>
            @if ($health->alerts->isEmpty())
                <p class="rounded border border-rule bg-surface px-4 py-3 text-sm text-ink-muted">{{ __('No notifiable disease reported for :month.', ['month' => period_text($period)]) }}</p>
            @else
                <ul class="divide-y divide-rule rounded border border-rose-200 bg-surface text-sm">
                    @foreach ($health->alerts as $alert)
                        <li class="flex flex-wrap items-baseline justify-between gap-2 px-4 py-2">
                            <span><span class="font-semibold text-rose-800">{{ $alert->disease }}</span> · <a href="{{ route('body.institutions.monthly', ['institution' => $alert->institution, 'period' => $period]) }}#patients" class="text-ink hover:underline">{{ $alert->institution->name }}</a></span>
                            <span class="tabular-nums text-ink-soft">{{ trans_choice('{1}1 case|[2,*]:count cases', $alert->cases, ['count' => $alert->cases]) }} <span class="text-xs text-ink-muted">· {{ __(':n the month before', ['n' => $alert->last_month]) }}</span></span>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>

        {{-- 5. ESSENTIAL DRUGS THAT RAN OUT. --}}
        <section id="stock" class="mb-8 scroll-mt-4">
            <div class="mb-2 flex items-center justify-between">
                <h2 class="text-sm font-semibold uppercase tracking-wide text-ink-muted">{{ __('Essential drugs out of stock') }}</h2>
                <a href="{{ route('body.health.pharmacy', ['period' => $period]) }}" class="text-sm text-ink-muted hover:underline">{{ __('Pharmacy and stock') }}</a>
            </div>
            @if ($health->stockouts->isEmpty())
                <p class="rounded border border-rule bg-surface px-4 py-3 text-sm text-ink-muted">{{ __('No essential drug reported out of stock for :month.', ['month' => period_text($period)]) }}</p>
            @else
                <ul class="divide-y divide-rule rounded border border-rule bg-surface text-sm">
                    @foreach ($health->stockouts as $out)
                        <li class="flex flex-wrap items-baseline justify-between gap-2 px-4 py-2">
                            <span><span class="font-medium text-ink">{{ $out->drug }}</span> · {{ $out->institution->name }}</span>
                            <span class="text-xs {{ $out->months > 1 ? 'font-semibold text-rose-700' : 'text-ink-muted' }}">{{ trans_choice('{1}this month|[2,*]:count months running', $out->months, ['count' => $out->months]) }}</span>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>

        {{-- 6. THE FACILITIES SIDE BY SIDE. --}}
        @include('body.partials.health-facilities', ['rows' => $health->rows, 'period' => $period])

        {{-- 7. WHAT TO ASK ABOUT. --}}
        <section id="look-into" class="mb-8 scroll-mt-4">
            <div class="mb-3 flex items-center justify-between">
                <h2 class="text-sm font-semibold uppercase tracking-wide text-ink-muted">{{ __('To look into') }}</h2>
                @can('finding.view')<a href="{{ route('body.findings.index') }}" class="text-sm text-ink-muted hover:underline">{{ __('See all') }}</a>@endcan
            </div>
            @if ($findingGroups->isEmpty())
                <p class="rounded border border-rule bg-surface px-4 py-3 text-sm text-ink-muted">{{ __('Nothing at the moment.') }}</p>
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
