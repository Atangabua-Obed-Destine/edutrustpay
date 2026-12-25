@extends('layouts.console')

@php
    $health = \App\Support\Sector::isHealth();
    $w = statistics_words();
    $when = $dataset->periodName($period);
    $open = $dataset->isOpen($period);
@endphp
@section('title', $dataset->name())
@section('subtitle', $dataset->code.' · '.__('reported for :month', ['month' => $when]))

@section('header-actions')
    @if ($dataset->frequency() === 'monthly')
        <x-month-picker :period="$period" />
    @else
        <x-form-period :dataset="$dataset" :chosen="$period" />
    @endif
    <a href="{{ route('body.indicators.analyse', ['dataset' => $dataset] + ($dataset->frequency() === 'monthly' ? ['period' => $period] : [])) }}" class="rounded border border-rule-strong px-3 py-1.5 text-sm text-ink-soft hover:bg-surface-sunk">{{ __('Analyse') }}</a>
    <a href="{{ route('body.indicators.results', ['dataset' => $dataset, 'period' => $period]) }}" class="rounded bg-accent px-3 py-1.5 text-sm font-semibold text-white hover:opacity-90">{{ __('Figures') }}</a>
@endsection

@section('content')
    @php
        $c = $completeness;
        $expected = $c['expected'];
        $canEnter = auth()->user()->can('indicator.enter');
    @endphp
    <x-breadcrumb :items="[__('Statistics') => route('body.indicators.index'), $dataset->code => null]" />

    @if ($dataset->starter === 'schools-example' && str_starts_with($dataset->name_en, 'Example'))
        <div class="mb-6 max-w-3xl rounded border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
            <p class="font-semibold">{{ __('This is an example to change, not an official form.') }}</p>
            <p class="mt-1">{{ __('Nobody has approved it. Give it your own name and code, change the class levels to the ones your schools use, add or remove lines, and set how often it is filled. Then choose at the foot of this page which schools fill it.') }}</p>
        </div>
    @endif

    {{-- Who has reported, and who to call. --}}
    <section class="mb-8">
        @if ($expected > 0 || $health)
        <h2 class="mb-1 font-serif text-lg text-ink">{{ __(':reported of :expected have reported for :month', ['reported' => $c['complete'] + $c['partial'], 'expected' => $expected, 'month' => $when]) }}</h2>
        @php
            $rate = $expected ? share_number(($c['complete'] + $c['partial']) / $expected) : 0;
            $onTimeRate = $expected && $c['deadline'] ? share_number($c['on_time'] / $expected) : 0;
        @endphp
        <p class="mb-3 text-sm text-ink-muted">
            @if ($c['deadline'])
                {{ __('Reporting rate :rate%, on time :ontime% (due by :due).', ['rate' => $rate, 'ontime' => $onTimeRate, 'due' => $c['deadline']->translatedFormat('j F Y')]) }}
            @else
                {{ __('Reporting rate :rate%. Set a due day on the :form to see which came on time.', ['rate' => $rate] + $w) }}
            @endif
            {{ \App\Support\FigureAggregate::settingUpText($c['setting_up']->count()) }}
            {{ __('"With gaps" means some figures were sent as not recorded. Nothing missing is ever counted as zero.') }}
        </p>
        @elseif ($c['setting_up']->isNotEmpty())
            <p class="mb-3 text-sm text-ink-muted">{{ \App\Support\FigureAggregate::settingUpText($c['setting_up']->count()) }}</p>
        @endif
        @if ($dataset->frequency() !== 'monthly')
            <p class="mb-3 text-sm text-ink-muted">{{ $dataset->frequency() === 'yearly' ? __('This :form is filled once a school year.', $w) : __('This :form is filled once every :one.', ['one' => \App\Support\FormCalendar::one($dataset->frequency())] + $w) }} {{ \App\Support\FormCalendar::rule($dataset->frequency()) }}@if ($open) {{ __(':When is not over yet: figures can be typed in now, and nobody is late.', ['when' => $when]) }}@endif</p>
        @endif

        @if ($c['institutions']->isEmpty())
            <p class="text-sm text-amber-800">{{ __('Nobody reports this :form yet. Choose who does below.', $w) }}</p>
        @else
            <div class="overflow-x-auto rounded border border-rule">
                <table class="stack min-w-full divide-y divide-rule text-sm">
                    <thead class="bg-surface-sunk text-left text-xs uppercase tracking-wide text-ink-muted">
                        <tr>
                            <th class="px-4 py-2 font-semibold">{{ __(':One', $w) }}</th>
                            <th class="px-4 py-2 font-semibold">{{ __('For :month', ['month' => $when]) }}</th>
                            <th class="px-4 py-2 font-semibold">{{ __('Who to call') }}</th>
                            <th class="px-4 py-2"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-rule bg-surface">
                        @foreach ($c['institutions']->sortBy(fn ($i) => [$c['submissions']->has($i->id) ? 1 : 0, $i->name]) as $institution)
                            @php $s = $c['submissions']->get($institution->id); @endphp
                            <tr>
                                <td class="px-4 py-2 font-medium text-ink">{{ $institution->name }}</td>
                                <td class="px-4 py-2">
                                    @if (! $s && ! $institution->isLive())
                                        <span class="text-xs italic text-ink-muted">{{ __('still being set up') }}</span>
                                    @elseif (! $s && $open)
                                        <span class="rounded bg-surface-sunk px-1.5 py-0.5 text-xs font-semibold text-ink-soft">{{ __('not yet') }}</span>
                                    @elseif (! $s)
                                        <span class="rounded bg-rose-100 px-1.5 py-0.5 text-xs font-semibold text-rose-800">{{ __('not yet') }}</span>
                                    @elseif ($s->status === 'complete')
                                        <span class="rounded bg-emerald-100 px-1.5 py-0.5 text-xs font-semibold text-emerald-800">{{ __('complete') }}</span>
                                    @else
                                        <span class="rounded bg-amber-100 px-1.5 py-0.5 text-xs font-semibold text-amber-800">{{ __('with gaps') }}</span>
                                    @endif
                                    @if ($s)
                                        <span class="ml-1 text-xs text-ink-muted">{{ $s->channel === 'console' ? __('typed in here') : __('sent by its system') }}, {{ $s->submitted_at?->diffForHumans() }}</span>
                                        @if ($c['deadline'] && isset($c['first'][$institution->id]) && $c['first'][$institution->id]->gt($c['deadline']))
                                            <span class="ml-1 rounded bg-surface-sunk px-1.5 py-0.5 text-xs text-ink-muted">{{ __('late') }}</span>
                                        @endif
                                        @if (($breaches[$institution->id] ?? 0) > 0)
                                            <span class="ml-1 rounded bg-amber-100 px-1.5 py-0.5 text-xs font-semibold text-amber-800" title="{{ __('Figures that break a check below') }}">{{ trans_choice('{1}1 check broken|[2,*]:count checks broken', $breaches[$institution->id], ['count' => $breaches[$institution->id]]) }}</span>
                                        @endif
                                    @endif
                                </td>
                                <td class="px-4 py-2 text-ink-soft"><x-who-to-call :institution="$institution" /></td>
                                <td class="px-4 py-2 sm:text-right">
                                    @if ($canEnter)
                                        <a href="{{ route('body.indicators.entry', ['dataset' => $dataset, 'institution' => $institution, 'period' => $period]) }}" class="text-xs text-accent hover:underline">{{ $s ? __('View or correct') : __('Type in its figures') }}</a>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    {{-- The indicators. --}}
    <section class="mb-8">
        <div class="mb-2 flex items-center justify-between">
            <h2 class="font-serif text-lg text-ink">{{ $dataset->indicators->count() }} {{ $dataset->indicators->count() === 1 ? $w['line'] : $w['lines'] }}</h2>
            @if ($owned && auth()->user()->can('indicator.manage'))
                <div class="flex gap-3 text-sm">
                    <a href="{{ route('body.indicators.edit', $dataset) }}" class="text-ink-soft hover:underline">{{ __('Edit :form', $w) }}</a>
                    <a href="{{ route('body.indicators.indicators.create', $dataset) }}" class="font-medium text-accent hover:underline">{{ $health ? __('Add an indicator') : __('Add a line') }}</a>
                </div>
            @endif
        </div>
        <div class="overflow-x-auto rounded border border-rule">
            <table class="min-w-full divide-y divide-rule text-sm">
                <thead class="bg-surface-sunk text-left text-xs uppercase tracking-wide text-ink-muted">
                    <tr>
                        <th class="px-4 py-2 font-semibold">{{ __('Code') }}</th>
                        <th class="px-4 py-2 font-semibold">{{ __(':Line', $w) }}</th>
                        <th class="px-4 py-2 font-semibold">{{ __('Broken down by') }}</th>
                        <th class="px-4 py-2 font-semibold">{{ $health ? __('Counted') : __('Over several :ofs', ['of' => \App\Support\FormCalendar::one($dataset->frequency())]) }}</th>
                        <th class="px-4 py-2"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-rule bg-surface">
                    @foreach ($dataset->indicators->groupBy(fn ($i) => $i->section() ?? '') as $section => $group)
                        @if ($section !== '')
                            <tr class="bg-surface-sunk/50"><td colspan="5" class="px-4 py-1.5 text-xs font-semibold uppercase tracking-wide text-ink-muted">{{ $section }}</td></tr>
                        @endif
                        @foreach ($group as $ind)
                            <tr class="{{ $ind->is_active ? '' : 'opacity-50' }}">
                                <td class="px-4 py-2 font-mono text-xs text-ink-muted">{{ $ind->code }}</td>
                                <td class="px-4 py-2 text-ink-soft">{{ $ind->name() }}@if ($ind->value_type === 'number') <span class="text-xs text-ink-muted">({{ __(':n decimals', ['n' => $ind->scale]) }})</span>@endif</td>
                                <td class="px-4 py-2 text-ink-muted">{{ $ind->breakdownText() }}@if ($often = \App\Support\FormCalendar::word($ind->frequency ?? 'monthly')) <span class="text-xs">· {{ $often }}</span>@endif</td>
                                <td class="px-4 py-2 text-xs text-ink-muted">{{ $health ? (($ind->rule['kind'] ?? 'none') === 'none' ? __('typed in') : __('from the records')) : (['sum' => __('added up'), 'last' => __('the last one')][$ind->overTime()] ?? __('not added up')) }}</td>
                                <td class="px-4 py-2 text-right">
                                    @if ($owned && auth()->user()->can('indicator.manage'))
                                        <a href="{{ route('body.indicators.indicators.edit', [$dataset, $ind]) }}" class="text-xs text-accent hover:underline">{{ __('Edit') }}</a>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>

    {{-- Validation rules, DHIS2-style. --}}
    <section class="mb-8">
        <h2 class="mb-1 font-serif text-lg text-ink">{{ __('Checks') }}</h2>
        <p class="mb-3 text-sm text-ink-muted">{{ __('Each month\'s figures are checked against these. A broken check is a figure to ask the :one about, not proof of a mistake.', $w) }}</p>
        @if ($rules->isEmpty())
            <p class="text-sm italic text-ink-muted">{{ __('No checks yet.') }}</p>
        @else
            <ul class="divide-y divide-rule rounded border border-rule bg-surface text-sm">
                @foreach ($rules as $rule)
                    <li class="flex items-center justify-between gap-3 px-4 py-2">
                        <span class="text-ink-soft">{{ $rule->sentence() }}</span>
                        @if ($owned && auth()->user()->can('indicator.manage'))
                            <form method="POST" action="{{ route('body.indicators.rules.destroy', [$dataset, $rule]) }}" data-confirm="{{ __('“:rule” will no longer be checked, on the months already in or on those to come.', ['rule' => $rule->sentence()]) }}" data-confirm-title="{{ __('Remove this check?') }}" data-confirm-ok="{{ __('Remove') }}" data-confirm-danger>
                                @csrf @method('DELETE')
                                <button class="text-xs text-ink-muted hover:text-rose-700 hover:underline">{{ __('Remove') }}</button>
                            </form>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
        @if ($owned && auth()->user()->can('indicator.manage') && $dataset->indicators->count() > 1)
            @php $options = $dataset->indicators->where('value_type', '!=', 'option')->mapWithKeys(fn ($i) => [$i->id => $i->code.' · '.$i->name()])->all(); @endphp
            <form method="POST" action="{{ route('body.indicators.rules.store', $dataset) }}" class="mt-3 flex flex-wrap items-end gap-2 text-sm">
                @csrf
                <x-select name="left_indicator_id" :options="$options" class="max-w-xs" />
                <x-select name="operator" :options="collect(\App\Models\IndicatorValidationRule::OPERATORS)->map(fn ($w) => __($w))->all()" class="max-w-36" />
                <x-select name="right_indicator_id" :options="$options" class="max-w-xs" />
                <button class="rounded border border-rule-strong px-3 py-2 text-sm text-ink-soft hover:bg-surface-sunk">{{ __('Add check') }}</button>
            </form>
        @endif
    </section>

    {{-- Who reports it. --}}
    @if ($owned && auth()->user()->can('indicator.manage'))
        @php
            $assignedBodies = $dataset->assignments->pluck('body_id')->filter()->all();
            $assignedInstitutions = $dataset->assignments->pluck('institution_id')->filter()->all();
        @endphp
        <section>
            <h2 class="mb-1 font-serif text-lg text-ink">{{ __('Who reports it') }}</h2>
            <p class="mb-3 text-sm text-ink-muted">{{ $health ? __('Give it to a whole body, and every facility beneath it reports it; or, for a project, tick only the facilities running it.') : __('Give it to everyone, and every :one beneath fills it; or tick only the :many you want it from.', $w) }}</p>
            <form method="POST" action="{{ route('body.indicators.assign', $dataset) }}" class="space-y-4 rounded border border-rule bg-surface p-5">
                @csrf
                <div>
                    <p class="mb-1 text-xs font-semibold uppercase tracking-wide text-ink-muted">{{ $health ? __('Whole bodies') : __('Every :one of', $w) }}</p>
                    @foreach ($bodies as $b)
                        <label class="flex items-center gap-2 py-0.5 text-sm text-ink-soft" style="padding-left: {{ $b->depth * 1.25 }}rem">
                            <input type="checkbox" name="bodies[]" value="{{ $b->id }}" @checked(in_array($b->id, $assignedBodies)) class="rounded border-rule-strong">
                            {{ $health ? __('Everyone in :name', ['name' => $b->name]) : $b->name }}
                        </label>
                    @endforeach
                </div>
                <details @if ($assignedInstitutions) open @endif>
                    <summary class="cursor-pointer text-xs font-semibold uppercase tracking-wide text-ink-muted">{{ $health ? __('Named facilities only (a project)') : __('Named :many only', $w) }}</summary>
                    <div class="mt-2 grid gap-1 sm:grid-cols-2">
                        @foreach ($institutions as $i)
                            <label class="flex items-center gap-2 text-sm text-ink-soft">
                                <input type="checkbox" name="institutions[]" value="{{ $i->id }}" @checked(in_array($i->id, $assignedInstitutions)) class="rounded border-rule-strong">
                                {{ $i->name }}
                            </label>
                        @endforeach
                    </div>
                </details>
                <button class="rounded bg-accent px-4 py-2 text-sm font-semibold text-white hover:opacity-90">{{ __('Save who reports it') }}</button>
            </form>
        </section>
    @endif
@endsection
