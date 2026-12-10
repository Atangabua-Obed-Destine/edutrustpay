@extends('layouts.console')

@section('title', __('Data set report'))
@section('subtitle', $dataset->name().' · '.$unitName.' · '.$range->span())

@section('header-actions')
    <x-print-button />
    <form method="GET" class="flex flex-wrap items-center gap-2">
        <select name="unit" onchange="this.form.submit()" class="h-[46px] max-w-[16rem] rounded-xl border border-rule-strong bg-surface px-3 text-sm shadow-sm" aria-label="{{ __('For') }}">
            @foreach ($units as $value => $label)
                <option value="{{ $value }}" @selected($unit === (string) $value)>{{ $label }}</option>
            @endforeach
        </select>
        @foreach ($range->query() as $name => $value)<input type="hidden" name="{{ $name }}" value="{{ $value }}">@endforeach
    </form>
    <x-range-picker :range="$range" :year-start="$yearStart" />
    <a href="{{ route('body.indicators.export', ['dataset' => $dataset, 'unit' => $unit] + $range->query()) }}" class="rounded border border-rule-strong bg-surface px-3 py-1.5 text-sm font-semibold text-ink hover:bg-surface-sunk" title="{{ __('This report as an Excel workbook: the report, the sex and age tables, each facility\'s figures and who reported when.') }}">{{ __('Excel') }}</a>
    <a href="{{ route('body.indicators.dhis2', ['dataset' => $dataset, 'format' => 'json', 'unit' => $unit] + $range->query()) }}" class="rounded border border-rule-strong px-3 py-1.5 text-sm text-ink-soft hover:bg-surface-sunk">{{ __('DHIS2 JSON') }}</a>
    <a href="{{ route('body.indicators.dhis2', ['dataset' => $dataset, 'format' => 'csv', 'unit' => $unit] + $range->query()) }}" class="rounded border border-rule-strong px-3 py-1.5 text-sm text-ink-soft hover:bg-surface-sunk">{{ __('DHIS2 CSV') }}</a>
@endsection

@section('content')
    @php
        $show = function ($v) {
            if ($v === null || $v === '') {
                return '';
            }
            $p = \App\Http\Controllers\Body\IndicatorController::plain((string) $v);

            return str_contains($p, '.') ? $p : count_text((int) $p);
        };
        $sexes = ['m' => __('M'), 'f' => __('F'), 'x' => __('?')];
        $bands = ['lt1' => '<1', '1_4' => '1–4', '5_14' => '5–14', '15_24' => '15–24', '25_59' => '25–59', '60p' => '60+', 'unknown' => '?'];
    @endphp
    <x-breadcrumb :items="[__('Statistics') => route('body.indicators.index'), $dataset->code => route('body.indicators.show', ['dataset' => $dataset, 'period' => $period]), __('Data set report') => null]" />

    {{-- The heading a printed copy carries. --}}
    <div class="mb-4 rounded border border-rule bg-surface px-5 py-4">
        <p class="font-serif text-lg text-ink">{{ $dataset->name() }}</p>
        <p class="text-sm text-ink-soft">{{ __(':unit · :month', ['unit' => $unitName, 'month' => $range->span()]) }}@if ($dataset->dhis2_code) · DHIS2 {{ $dataset->dhis2_code }}@endif</p>
        <p class="mt-1 text-sm text-ink-muted">
            @if (count($months) > 1)
                {{ __('Over :n months, facilities sent :reported of the :expected monthly reports expected (:rate%).', ['n' => count($months), 'reported' => $reported, 'expected' => $expected, 'rate' => $expected ? round($reported / $expected * 100) : 0]) }}
            @else
                {{ __('Reporting rate :reported of :expected (:rate%).', ['reported' => $reported, 'expected' => $expected, 'rate' => $expected ? round($reported / $expected * 100) : 0]) }}
            @endif
            @if ($onTime !== null) {{ __('On time :ontime.', ['ontime' => $onTime]) }} @endif
            {{ __('Figures added up from the facilities that reported; one that did not is left out, never counted as zero.') }}
        </p>
        @if (count($months) > 1)
            <p class="mt-1 text-sm text-ink-muted">{{ __('Over several months, each line reads as it counts: what happened is added up month by month; opening stock is taken from the first month; closing stock, beds and staff in post from the last month; average monthly consumption is averaged. A rate a facility works out itself is not added up: see Analyse.') }}</p>
        @endif
    </div>

    @if ($ownLinks)
        <div class="no-print mb-4 rounded border border-rule bg-surface px-5 py-3 text-sm">
            <p class="font-semibold text-ink">{{ count($ownLinks) === 1 ? __('This form for these dates in the facility\'s own system') : __('This form for these dates in each facility\'s own system') }}</p>
            <p class="mt-0.5 text-xs text-ink-muted">{{ __('Worked out there from every record, for any dates, including single days. It opens in a new tab under your own sign-in there, with the access the facility gave you.') }}</p>
            <p class="mt-2 flex flex-wrap gap-x-4 gap-y-1">
                @foreach ($ownLinks as $link)
                    <a href="{{ $link->url }}" target="_blank" rel="noopener noreferrer" class="font-semibold text-accent hover:underline">{{ $link->institution->name }} ↗</a>
                @endforeach
            </p>
        </div>
    @endif

    @if (array_filter($unmapped))
        <div class="mb-4 rounded border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900 print:hidden">
            <p class="font-semibold">{{ __('The DHIS2 export leaves out what has no DHIS2 code yet. Codes are never guessed; they come from the district or national DHIS2 team.') }}</p>
            <ul class="mt-1 list-inside list-disc">
                @if ($unmapped['orgUnits'])<li>{{ __('Facilities: :list', ['list' => implode(', ', $unmapped['orgUnits'])]) }}</li>@endif
                @if ($unmapped['dataElements'])<li>{{ __('Data elements: :list', ['list' => implode(', ', $unmapped['dataElements'])]) }}</li>@endif
                @if ($unmapped['cells'])<li>{{ __('Breakdown cells: :list', ['list' => implode(', ', $unmapped['cells'])]) }}</li>@endif
            </ul>
        </div>
    @endif

    @foreach ($indicators->groupBy(fn ($i) => $i->section() ?? '') as $section => $group)
        <section class="mb-5 break-inside-avoid">
            @if ($section !== '')
                <h2 class="mb-1 text-xs font-semibold uppercase tracking-wide text-ink-muted">{{ $section }}</h2>
            @endif
            <div class="divide-y divide-rule rounded border border-rule bg-surface text-sm">
                @foreach ($group as $ind)
                    @php
                        $t = $totals[$ind->id] ?? null;
                        $by = $t['by'] ?? [];
                        $grid = $ind->grid();
                    @endphp
                    <div class="px-3 py-2">
                        <div class="flex flex-wrap items-baseline justify-between gap-2">
                            <p class="text-ink-soft">
                                {{ $ind->name() }}
                                @if ($ind->dhis2_code)<span class="ml-1 font-mono text-[11px] text-ink-muted">{{ $ind->dhis2_code }}</span>@endif
                                @if (! collect($months)->contains(fn ($m) => $ind->isDue($m)))<span class="ml-1 text-xs text-ink-muted">· {{ count($months) > 1 ? __('quarterly: not due in these months') : __('quarterly: not due this month') }}</span>@elseif (($ind->frequency ?? 'monthly') === 'quarterly')<span class="ml-1 text-xs text-ink-muted">· {{ count($months) > 1 ? __('for each quarter, added up') : __('for the quarter') }}</span>@endif
                                @if (count($months) > 1 && in_array($t['over'] ?? null, ['first', 'last', 'average'], true))<span class="ml-1 text-xs text-ink-muted">· {{ ['first' => __('at the start'), 'last' => __('at the end'), 'average' => __('monthly average')][$t['over']] }}</span>@endif
                            </p>
                            <p class="font-semibold tabular-nums">
                                @if ($ind->value_type === 'option')
                                    <span class="text-xs font-normal text-ink-soft">
                                        @forelse ($t['options'] ?? [] as $code => $n)
                                            {{ $ind->optionName($code) }} <span class="font-semibold text-ink">{{ $n }}</span>@if (! $loop->last) · @endif
                                        @empty — @endforelse
                                    </span>
                                @elseif ($ind->value_type === 'number' && ($t['over'] ?? 'rate') === 'rate')
                                    <span class="text-xs font-normal text-ink-muted">{{ __('per facility') }}</span>
                                @else
                                    {{ $t ? $show($t['total']) : '' }}
                                @endif
                            </p>
                        </div>
                        @if ($grid['cols'] && $ind->value_type === 'integer')
                            <div class="mt-1 overflow-x-auto">
                                <table class="text-xs">
                                    <tr class="text-ink-muted">
                                        @if (count($grid['rows']) > 1)<td class="pr-2"></td>@endif
                                        @foreach ($grid['cols'] as $label)<td class="px-2 text-right">{{ $label }}</td>@endforeach
                                        @if (count($grid['rows']) > 1)<td class="px-2 text-right">{{ __('Total') }}</td>@endif
                                    </tr>
                                    @foreach ($grid['rows'] as $row => $rowLabel)
                                        @php $cellsHere = array_map(fn ($col) => ($grid['key'])((string) $row, (string) $col), array_keys($grid['cols'])); @endphp
                                        <tr>
                                            @if (count($grid['rows']) > 1)<td class="pr-2 text-ink-muted">{{ $rowLabel }}</td>@endif
                                            @foreach ($cellsHere as $cell)<td class="px-2 text-right tabular-nums">{{ $show($by[$cell] ?? null) }}</td>@endforeach
                                            @if (count($grid['rows']) > 1)
                                                <td class="px-2 text-right tabular-nums">{{ $by ? $show(collect($cellsHere)->reduce(fn ($c, $k) => bcadd($c, (string) ($by[$k] ?? '0'), 6), '0')) : '' }}</td>
                                            @endif
                                        </tr>
                                    @endforeach
                                </table>
                            </div>
                        @endif
                    </div>
                @endforeach
            </div>
        </section>
    @endforeach
@endsection
