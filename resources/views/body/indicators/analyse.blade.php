@extends('layouts.console')

@php $w = statistics_words(); $monthly = $range->frequency === 'monthly'; $of = ['of' => \App\Support\FormCalendar::one($range->frequency)]; $schools = \App\Support\Sector::isSchools(); @endphp
@section('title', __('Analyse: :name', ['name' => $dataset->name()]))
@section('subtitle', $unitName.' · '.$range->span())

@section('header-actions')
    <button type="button" data-etp-present class="inline-flex items-center gap-1.5 rounded border border-rule-strong px-3 py-1.5 text-sm text-ink-soft hover:bg-surface-sunk">
        {!! \App\Support\Icon::svg('presentation', 'h-4 w-4') !!} {{ __('Present') }}
    </button>
    <x-print-button />
    @if ($view !== 'reporting' && $item)
        <a href="{{ route('body.indicators.analyse.xlsx', ['dataset' => $dataset] + request()->query()) }}" class="rounded border border-rule-strong px-3 py-1.5 text-sm text-ink-soft hover:bg-surface-sunk">{{ __('Excel') }}</a>
    @endif
@endsection

@section('content')
    @php
        $fmt = fn ($v) => $v === null ? '—' : number_format((float) $v, $decimals, '.', ' ');
        $input = 'rounded border border-rule-strong bg-surface px-2 py-1.5 text-sm';
        $showNames = ['time' => __('Over time'), 'units' => __('Compare'), 'reporting' => __('Reporting rates')];
    @endphp
    <x-breadcrumb :items="[__('Statistics') => route('body.indicators.index'), $dataset->code => route('body.indicators.show', ['dataset' => $dataset, 'period' => $period]), __('Analyse') => null]" />

    {{-- The choices, in one row above the chart. --}}
    <div class="mb-5 flex flex-wrap items-end gap-3 rounded border border-rule bg-surface p-3 print:hidden">
    <form method="GET" class="contents">
        @foreach ($range->query() as $name => $value)<input type="hidden" name="{{ $name }}" value="{{ $value }}">@endforeach
        <label class="text-xs text-ink-muted">{{ __('What') }}
            <select name="item" class="mt-0.5 block max-w-md {{ $input }}" onchange="this.form.submit()" @disabled($view === 'reporting')>
                @foreach ($items->groupBy(fn ($i) => $i->section ?? '') as $section => $group)
                    <optgroup label="{{ $section ?: __('Lines') }}">
                        @foreach ($group as $option)
                            <option value="{{ $option->key }}" @selected($item?->key === $option->key)>{{ \Illuminate\Support\Str::limit($option->name, 80) }}</option>
                        @endforeach
                    </optgroup>
                @endforeach
            </select>
        </label>
        <label class="text-xs text-ink-muted">{{ __('For') }}
            <select name="unit" class="mt-0.5 block max-w-[16rem] {{ $input }}" onchange="this.form.submit()">
                @foreach ($units as $value => $name)
                    <option value="{{ $value }}" @selected($unit === (string) $value)>{{ $name }}</option>
                @endforeach
            </select>
        </label>
        <label class="text-xs text-ink-muted">{{ __('Show') }}
            <select name="view" class="mt-0.5 block {{ $input }}" onchange="this.form.submit()">
                @foreach ($showNames as $value => $name)
                    <option value="{{ $value }}" @selected($view === $value)>{{ $name }}</option>
                @endforeach
            </select>
        </label>
        @if ($view !== 'reporting')
            <label class="text-xs text-ink-muted">{{ $view === 'units' ? __('Compare') : __('Lines for') }}
                <select name="split" class="mt-0.5 block {{ $input }}" onchange="this.form.submit()">
                    @if ($view === 'time')<option value="none" @selected($split === 'none')>{{ __('The total') }}</option>@endif
                    @if ($levels->count() > 1)<option value="level" @selected($split === 'level')>{{ $schools ? __('Each part') : __('Each district') }}</option>@endif
                    <option value="facility" @selected($split === 'facility' || ($view === 'units' && $split === 'none'))>{{ __('Each :one', $w) }}</option>
                </select>
            </label>
        @endif
        <noscript><button class="rounded bg-accent px-3 py-1.5 text-sm font-semibold text-white">{{ __('Show') }}</button></noscript>
    </form>
        <div class="text-xs text-ink-muted">{{ $monthly ? __('Months') : __('When') }}
            <div class="mt-0.5">
                @if ($monthly)
                    <x-range-picker :range="$range->range" :year-start="$yearStart" align="left" />
                @else
                    <x-form-period :dataset="$dataset" :chosen="$range->key" :several="true" />
                @endif
            </div>
        </div>
    </div>

    @if ($items->isEmpty())
        <p class="text-sm text-ink-muted">{{ $schools ? __('This form has no figures to chart yet.') : __('This data set has no figures to chart yet.') }}</p>
    @else
        {{-- The chart. --}}
        <section class="mb-6 rounded border border-rule bg-surface p-4">
            <div class="mb-3 flex flex-wrap items-baseline justify-between gap-2">
                <h2 class="font-serif text-lg text-ink">
                    {{ $view === 'reporting' ? __('Reporting rate') : $item->name }}
                    @if ($view === 'reporting')<span class="text-sm text-ink-muted">· {{ __('% of :n :many', ['n' => count($counted)] + institution_words_of(count($counted), $w)) }}</span>@elseif ($item->unit)<span class="text-sm text-ink-muted">· {{ $item->unit }}</span>@endif
                </h2>
                @if ($view !== 'reporting')
                    <p class="text-xs text-ink-muted">
                        @if ($item->kind === 'computed')
                            <span class="rounded bg-surface-sunk px-1.5 py-0.5 font-mono ring-1 ring-rule">{{ $item->model->formula() }}</span> ·
                        @elseif ($item->isRate)
                            {{ __('A rate each :one sends: the average of what was sent.', $w) }} ·
                        @endif
                        @if (! $item->isRate && $range->several() && ($item->over ?? 'sum') === 'last' && $schools)
                            {{ __('A head count: the last :of each :one gave, not all of them added up.', $of + $w) }}
                        @endif
                        <span class="font-semibold text-ink">{{ __(':months: :value, from :n of :all :many.', institution_words_of(count($counted), $w) + ['months' => $range->length(), 'value' => $fmt($total['range']['value']), 'n' => $total['range']['from'], 'all' => count($counted)]) }}</span>
                    </p>
                @endif
            </div>
            @if ($tooMany)
                <p class="mb-2 text-xs text-amber-800">{{ __('The chart shows the four that reported most; every one is in the table below.') }}</p>
            @endif
            <x-chart :width="1100" :type="$chartType" :categories="$categories" :series="$series" :decimals="$decimals" :links="$links"
                     :unit="$view === 'reporting' ? '%' : $item->unit" :label="$view === 'reporting' ? __('Reporting rate') : $item->name" />
            <p class="mt-2 text-xs text-ink-muted">{{ \App\Support\FigureAggregate::settingUpText($settingUp) }} {{ __('A :of nobody reported is left empty, never drawn as zero. A rate for several :many is worked out from their added-up figures, not by averaging their rates.', $of + $w) }} {{ $view === 'units' ? __('Click a :one to follow it :of by :of.', $of + $w) : __('Click a :of to open its figures.', $of) }}</p>
        </section>

        {{-- The table behind it. --}}
        <section class="mb-8">
            @if ($view === 'reporting')
                <h2 class="mb-2 text-sm font-semibold uppercase tracking-wide text-ink-muted">{{ __('Who sent it, and when') }}</h2>
                <div class="overflow-x-auto rounded border border-rule">
                    <table class="min-w-full divide-y divide-rule text-sm">
                        <thead class="bg-surface-sunk text-xs text-ink-muted">
                            <tr>
                                <th class="px-3 py-2 text-left font-semibold">{{ __(':One', $w) }}</th>
                                @foreach ($months as $m)<th class="px-2 py-2 text-center font-semibold">{{ $label($m) }}</th>@endforeach
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-rule bg-surface">
                            @foreach ($institutions->sortBy('name') as $institution)
                                <tr>
                                    <td class="px-3 py-1.5 text-ink-soft">{{ $institution->name }}</td>
                                    @foreach ($months as $m)
                                        @php
                                            $row = $sent->get($institution->id)?->get($m);
                                            $deadline = $dataset->deadline($m);
                                            $late = $row && $deadline && \Illuminate\Support\Carbon::parse($row->first_at)->gt($deadline);
                                        @endphp
                                        <td class="px-2 py-1.5 text-center text-xs">
                                            @if (! $row)<span class="text-ink-muted" title="{{ $institution->isLive() ? __('not sent') : __('still being set up') }}">–</span>
                                            @elseif ($late)<span class="font-semibold text-amber-800" title="{{ __('sent late') }}">{{ __('late') }}</span>
                                            @else<span class="font-semibold text-emerald-700" title="{{ __('sent') }}">✓</span>@endif
                                        </td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot class="bg-surface-sunk text-xs">
                            <tr>
                                <td class="px-3 py-1.5 font-semibold text-ink">{{ __('Reported') }}</td>
                                @foreach ($reporting as $r)<td class="px-2 py-1.5 text-center tabular-nums">{{ $r['reported'] }}/{{ $r['expected'] }}</td>@endforeach
                            </tr>
                            @if ($dataset->due_day)
                                <tr>
                                    <td class="px-3 py-1.5 text-ink-soft">{{ __('On time (by day :d)', ['d' => $dataset->due_day]) }}</td>
                                    @foreach ($reporting as $r)<td class="px-2 py-1.5 text-center tabular-nums">{{ $r['on_time'] }}/{{ $r['expected'] }}</td>@endforeach
                                </tr>
                            @endif
                        </tfoot>
                    </table>
                </div>
            @else
                <h2 class="mb-2 text-sm font-semibold uppercase tracking-wide text-ink-muted">{{ __(':One by :of', $w + $of) }}</h2>
                <div class="overflow-x-auto rounded border border-rule">
                    <table class="min-w-full divide-y divide-rule text-sm">
                        <thead class="bg-surface-sunk text-xs text-ink-muted">
                            <tr>
                                <th class="px-3 py-2 text-left font-semibold">{{ __(':One', $w) }}</th>
                                @foreach ($months as $m)<th class="px-2 py-2 text-right font-semibold">{{ $label($m) }}</th>@endforeach
                                <th class="px-3 py-2 text-right font-semibold">{{ $range->length() }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-rule bg-surface">
                            @foreach ($groups as $group)
                                @if ($group->name)
                                    <tr class="bg-surface-sunk/50"><td colspan="{{ count($months) + 2 }}" class="px-3 py-1 text-xs font-semibold uppercase tracking-wide text-ink-muted">{{ $group->name }}</td></tr>
                                @endif
                                @foreach ($group->rows as $row)
                                    <tr>
                                        <td class="px-3 py-1.5 text-ink-soft">{{ $row->institution->name }}</td>
                                        @foreach ($row->months as $v)<td class="px-2 py-1.5 text-right tabular-nums {{ $v === null ? 'text-ink-muted' : '' }}">{{ $fmt($v) }}</td>@endforeach
                                        <td class="px-3 py-1.5 text-right font-medium tabular-nums">{{ $fmt($row->total) }}</td>
                                    </tr>
                                @endforeach
                                @if ($group->name)
                                    <tr class="font-medium">
                                        <td class="px-3 py-1.5 text-ink">{{ __('Total, :name', ['name' => $group->name]) }}</td>
                                        @foreach ($group->months as $v)<td class="px-2 py-1.5 text-right tabular-nums">{{ $fmt($v) }}</td>@endforeach
                                        <td class="px-3 py-1.5 text-right tabular-nums">{{ $fmt($group->total) }}</td>
                                    </tr>
                                @endif
                            @endforeach
                        </tbody>
                        <tfoot class="border-t-2 border-rule-strong bg-surface-sunk font-semibold">
                            <tr>
                                <td class="px-3 py-1.5 text-ink">{{ __('Total') }}</td>
                                @foreach ($total['months'] as $t)
                                    <td class="px-2 py-1.5 text-right tabular-nums" title="{{ __('from :n of :all :many', ['n' => $t['from'], 'all' => count($counted)] + institution_words_of(count($counted), $w)) }}">{{ $fmt($t['value']) }}</td>
                                @endforeach
                                <td class="px-3 py-1.5 text-right tabular-nums">{{ $fmt($total['range']['value']) }}</td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            @endif
        </section>
    @endif

    {{-- Computed indicators: rates worked out from the lines, as DHIS2's indicators are. --}}
    <section class="mb-8 print:hidden">
        <h2 class="mb-1 font-serif text-lg text-ink">{{ $schools ? __('Rates worked out here') : __('Computed indicators') }}</h2>
        <p class="mb-3 text-sm text-ink-muted">{{ $schools
            ? __('One figure of this form divided by another, such as pupils per teacher. The lines on top are added up, the lines underneath are added up, and one is divided by the other. The schools give nothing more for it.')
            : __('A rate worked out from this data set\'s own lines: the numerator lines added up, over the denominator lines added up, times a factor. Nothing more is reported for them.') }}</p>
        @if ($computed->isEmpty())
            <p class="text-sm italic text-ink-muted">{{ __('None yet.') }}</p>
        @else
            <ul class="divide-y divide-rule rounded border border-rule bg-surface text-sm">
                @foreach ($computed as $c)
                    <li class="flex flex-wrap items-center justify-between gap-2 px-4 py-2">
                        <a href="{{ route('body.indicators.analyse', ['dataset' => $dataset, 'item' => 'c'.$c->id, 'unit' => $unit] + $range->query()) }}" class="text-ink hover:underline">{{ $c->name() }}</a>
                        <span class="text-xs text-ink-muted">{{ $c->formula() }}</span>
                        @if ($owned && auth()->user()->can('indicator.manage'))
                            <form method="POST" action="{{ route('body.indicators.computed.destroy', [$dataset, $c]) }}" data-confirm="{{ __('Remove :name? Its chart and table go with it; the figures it is worked out from stay.', ['name' => $c->name()]) }}" data-confirm-title="{{ __('Remove this indicator?') }}" data-confirm-ok="{{ __('Remove') }}" data-confirm-danger>@csrf @method('DELETE')<button class="text-xs text-ink-muted hover:text-rose-700 hover:underline">{{ __('Remove') }}</button></form>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif

        @if ($owned && auth()->user()->can('indicator.manage'))
            <div class="mt-3 flex flex-wrap items-start gap-3">
                @if (isset(\App\Models\ComputedIndicator::USUAL[$dataset->code]))
                    <form method="POST" action="{{ route('body.indicators.computed.usual', $dataset) }}">@csrf
                        <button class="rounded border border-rule-strong px-3 py-2 text-sm text-ink-soft hover:bg-surface-sunk">{{ $schools ? __('Add the example rate') : __('Add the usual indicators') }}</button>
                    </form>
                @endif
                <details class="min-w-[18rem] flex-1">
                    <summary class="cursor-pointer py-2 text-sm text-accent">{{ __('Add one of your own') }}</summary>
                    <form method="POST" action="{{ route('body.indicators.computed.store', $dataset) }}" class="mt-2 grid gap-3 rounded border border-rule bg-surface p-4 sm:grid-cols-2">
                        @csrf
                        <x-field name="code" :label="__('Code')" required><x-input name="code" :value="old('code')" :placeholder="$schools ? 'PUPILS_PER_TEACHER' : 'ANC1_EARLY'" /></x-field>
                        <x-field name="factor" :label="__('Times')" required><x-select name="factor" :options="[1 => '1', 100 => '100 (%)', 1000 => '1 000', 10000 => '10 000', 100000 => '100 000']" :selected="old('factor', 100)" /></x-field>
                        <x-field name="name_en" :label="__('Name in English')" required><x-input name="name_en" :value="old('name_en')" /></x-field>
                        <x-field name="name_fr" :label="__('Name in French')" required><x-input name="name_fr" :value="old('name_fr')" /></x-field>
                        <x-field name="numerator" :label="$schools ? __('On top: line codes, added up') : __('Numerator: line codes, added up')" required><x-input name="numerator" :value="old('numerator')" :placeholder="$schools ? 'PUPILS.F1 PUPILS.F2' : 'III.02'" /></x-field>
                        <x-field name="denominator" :label="$schools ? __('Underneath: line codes, added up') : __('Denominator: line codes, added up')" required><x-input name="denominator" :value="old('denominator')" :placeholder="$schools ? 'TEACHERS' : 'III.01.1'" /></x-field>
                        <x-field name="unit_en" :label="__('Unit (optional)')"><x-input name="unit_en" :value="old('unit_en')" :placeholder="$schools ? __('pupils per teacher') : '% of ANC1'" /></x-field>
                        <div class="flex items-end"><button class="rounded bg-accent px-4 py-2 text-sm font-semibold text-white hover:opacity-90">{{ __('Add') }}</button></div>
                    </form>
                </details>
            </div>
        @endif
    </section>
@endsection
