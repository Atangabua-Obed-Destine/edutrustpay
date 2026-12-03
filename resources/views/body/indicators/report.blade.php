@extends('layouts.console')

@section('title', __('Data set report'))
@section('subtitle', $dataset->name().' · '.$unitName.' · '.period_text($period))

@section('header-actions')
    <x-print-button />
    <form method="GET" class="flex flex-wrap items-center gap-2">
        <select name="unit" onchange="this.form.submit()" class="max-w-[16rem] rounded border border-rule-strong bg-surface px-2 py-1.5 text-sm" aria-label="{{ __('For') }}">
            @foreach ($units as $value => $label)
                <option value="{{ $value }}" @selected($unit === (string) $value)>{{ $label }}</option>
            @endforeach
        </select>
        <input type="month" name="period" value="{{ $period }}" max="{{ now()->format('Y-m') }}" onchange="this.form.submit()"
               class="rounded border border-rule-strong bg-surface px-2 py-1.5 text-sm" aria-label="{{ __('Month') }}">
    </form>
    <a href="{{ route('body.indicators.dhis2', ['dataset' => $dataset, 'format' => 'json', 'period' => $period, 'unit' => $unit]) }}" class="rounded border border-rule-strong px-3 py-1.5 text-sm text-ink-soft hover:bg-surface-sunk">{{ __('DHIS2 JSON') }}</a>
    <a href="{{ route('body.indicators.dhis2', ['dataset' => $dataset, 'format' => 'csv', 'period' => $period, 'unit' => $unit]) }}" class="rounded border border-rule-strong px-3 py-1.5 text-sm text-ink-soft hover:bg-surface-sunk">{{ __('DHIS2 CSV') }}</a>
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
        <p class="text-sm text-ink-soft">{{ __(':unit · :month', ['unit' => $unitName, 'month' => period_text($period)]) }}@if ($dataset->dhis2_code) · DHIS2 {{ $dataset->dhis2_code }}@endif</p>
        <p class="mt-1 text-sm text-ink-muted">
            {{ __('Reporting rate :reported of :expected (:rate%).', ['reported' => $reported, 'expected' => $expected, 'rate' => $expected ? round($reported / $expected * 100) : 0]) }}
            @if ($onTime !== null) {{ __('On time :ontime.', ['ontime' => $onTime]) }} @endif
            {{ __('Figures added up from the facilities that reported; one that did not is left out, never counted as zero.') }}
        </p>
    </div>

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
            <div class="overflow-x-auto rounded border border-rule">
                <table class="min-w-full divide-y divide-rule text-sm">
                    <thead class="bg-surface-sunk text-xs text-ink-muted">
                        <tr>
                            <th class="px-3 py-1.5 text-left font-semibold">{{ __('Data element') }}</th>
                            <th class="px-2 py-1.5 font-semibold"></th>
                            @foreach ($bands as $label)
                                <th class="px-2 py-1.5 text-right font-semibold">{{ $label }}</th>
                            @endforeach
                            <th class="px-3 py-1.5 text-right font-semibold">{{ __('Total') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-rule bg-surface">
                        @foreach ($group as $ind)
                            @php
                                $t = $totals[$ind->id] ?? null;
                                $by = $t['by'] ?? [];
                                $rows = match ($ind->disaggregation) {
                                    'sex_age' => array_keys($sexes),
                                    'sex' => array_keys($sexes),
                                    default => [null],
                                };
                            @endphp
                            @foreach ($rows as $r => $sex)
                                <tr>
                                    @if ($r === 0)
                                        <td class="px-3 py-1.5 align-top text-ink-soft" rowspan="{{ count($rows) }}">{{ $ind->name() }}@if ($ind->dhis2_code)<span class="block font-mono text-[11px] text-ink-muted">{{ $ind->dhis2_code }}</span>@endif</td>
                                    @endif
                                    <td class="px-2 py-1.5 text-xs text-ink-muted">{{ $sex !== null ? $sexes[$sex] : '' }}</td>
                                    @foreach (array_keys($bands) as $band)
                                        <td class="px-2 py-1.5 text-right tabular-nums">
                                            @if ($ind->disaggregation === 'sex_age')
                                                {{ $show($by[$sex.'.'.$band] ?? null) }}
                                            @elseif ($ind->disaggregation === 'age' && $r === 0)
                                                {{ $show($by[$band] ?? null) }}
                                            @endif
                                        </td>
                                    @endforeach
                                    <td class="px-3 py-1.5 text-right font-semibold tabular-nums">
                                        @if ($ind->disaggregation === 'sex' || $ind->disaggregation === 'sex_age')
                                            @php
                                                $sum = $ind->disaggregation === 'sex' ? ($by[$sex] ?? null) : collect(array_keys($bands))->reduce(fn ($c, $b) => isset($by[$sex.'.'.$b]) ? bcadd($c ?? '0', (string) $by[$sex.'.'.$b], 6) : $c, null);
                                            @endphp
                                            <span class="font-normal">{{ $show($sum) }}</span>
                                            @if ($r === count($rows) - 1)<span class="block border-t border-rule">{{ $t ? $show($t['total']) : '' }}</span>@endif
                                        @elseif ($ind->value_type === 'number')
                                            <span class="text-xs font-normal text-ink-muted">{{ __('per facility') }}</span>
                                        @else
                                            {{ $t ? $show($t['total']) : '' }}
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endforeach
@endsection
