@props(['value' => 0, 'max' => 1, 'size' => 64, 'stroke' => 7, 'color' => '#16a34a', 'label' => null])

{{-- A progress ring: how much of a whole is done (facilities reported of those expected). --}}
@php
    $r = ($size - $stroke) / 2;
    $c = 2 * M_PI * $r;
    $share = $max > 0 ? max(0, min(1, $value / $max)) : 0;
@endphp
<svg width="{{ $size }}" height="{{ $size }}" viewBox="0 0 {{ $size }} {{ $size }}" role="img" aria-label="{{ $label ?? $value.' / '.$max }}" class="flex-none">
    <circle cx="{{ $size / 2 }}" cy="{{ $size / 2 }}" r="{{ $r }}" fill="none" stroke="#eaecf0" stroke-width="{{ $stroke }}" />
    <circle cx="{{ $size / 2 }}" cy="{{ $size / 2 }}" r="{{ $r }}" fill="none" stroke="{{ $color }}" stroke-width="{{ $stroke }}" stroke-linecap="round"
            stroke-dasharray="{{ round($c * $share, 2) }} {{ round($c, 2) }}" transform="rotate(-90 {{ $size / 2 }} {{ $size / 2 }})" />
    <text x="50%" y="50%" text-anchor="middle" dominant-baseline="central" font-size="{{ round($size * 0.24) }}" font-weight="700" fill="#101828">{{ $max > 0 ? round($share * 100) : 0 }}%</text>
</svg>
