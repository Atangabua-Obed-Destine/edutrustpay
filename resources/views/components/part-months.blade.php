@props(['parts'])

{{-- Which months in the figures were sent only in part: one sentence, the same on every page. --}}
@if ($parts->text() !== null)
    <p {{ $attributes->merge(['class' => 'text-sm font-medium text-amber-700']) }}>{{ $parts->text() }}</p>
@endif
