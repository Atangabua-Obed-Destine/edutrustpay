{{--
    An indicator's breakdown as a small table: its own dimensions, ages across.
    Expects $by (cell => value), $indicator and $show (formats a value).
--}}
@php $grid = $indicator->grid(); @endphp
<div class="mt-1 overflow-x-auto">
    @if (count($grid['rows']) > 1)
        <table class="text-xs">
            <tr class="text-ink-muted"><td class="pr-2"></td>@foreach ($grid['cols'] as $label)<td class="px-1.5 text-right">{{ $label }}</td>@endforeach</tr>
            @foreach ($grid['rows'] as $row => $rowLabel)
                <tr><td class="pr-2 text-ink-muted">{{ $rowLabel }}</td>@foreach (array_keys($grid['cols']) as $col)<td class="px-1.5 text-right tabular-nums">{{ $show($by[($grid['key'])($row, (string) $col)] ?? null) }}</td>@endforeach</tr>
            @endforeach
        </table>
    @else
        <span class="text-xs text-ink-muted">
            @foreach ($grid['cols'] as $col => $label)
                {{ $label }} <span class="tabular-nums text-ink">{{ $show($by[($grid['key'])((string) array_key_first($grid['rows']), (string) $col)] ?? null) }}</span>@if (! $loop->last) · @endif
            @endforeach
        </span>
    @endif
</div>
