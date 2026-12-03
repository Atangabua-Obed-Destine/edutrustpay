{{--
    A breakdown by sex, age, or both, as a small table. Expects $by (cell => value),
    $disaggregation and $show (formats a value).
--}}
@php
    $sexes = ['m' => __('Male'), 'f' => __('Female'), 'x' => __('Not recorded')];
    $bands = ['lt1' => __('under 1'), '1_4' => '1–4', '5_14' => '5–14', '15_24' => '15–24', '25_59' => '25–59', '60p' => '60+', 'unknown' => __('age not recorded')];
@endphp
<div class="mt-1 overflow-x-auto">
    @if ($disaggregation === 'sex_age')
        <table class="text-xs">
            <tr class="text-ink-muted"><td class="pr-2"></td>@foreach ($bands as $label)<td class="px-1.5 text-right">{{ $label }}</td>@endforeach</tr>
            @foreach ($sexes as $s => $sexLabel)
                <tr><td class="pr-2 text-ink-muted">{{ $sexLabel }}</td>@foreach (array_keys($bands) as $band)<td class="px-1.5 text-right tabular-nums">{{ $show($by[$s.'.'.$band] ?? null) }}</td>@endforeach</tr>
            @endforeach
        </table>
    @else
        @php $labels = $disaggregation === 'sex' ? $sexes : $bands; @endphp
        <span class="text-xs text-ink-muted">
            @foreach ($labels as $key => $label)
                {{ $label }} <span class="tabular-nums text-ink">{{ $show($by[$key] ?? null) }}</span>@if (! $loop->last) · @endif
            @endforeach
        </span>
    @endif
</div>
