{{--
    Which quarter, term or school year a page about a statistics form shows,
    for a form that is not filled every month. One list, because "October" says
    nothing on a termly form. The rest of the address is kept.
    See App\Support\FormPeriods.

    $dataset  the form
    $chosen   the month it is kept under ("2026-12"), or "last3"
    $several  offer the last few at once too
--}}
@props(['dataset', 'chosen', 'several' => false])
@php
    $frequency = $dataset->frequency();
    $choices = \App\Support\FormPeriods::choices($frequency, $chosen, $several);
    $keep = collect(request()->query())->except(['period', 'range', 'from', 'to', 'page'])->filter(fn ($v) => is_scalar($v));
@endphp
<form method="GET" action="{{ url()->current() }}" {{ $attributes->merge(['class' => 'no-print']) }}>
    @foreach ($keep as $name => $value)<input type="hidden" name="{{ $name }}" value="{{ $value }}">@endforeach
    <select name="period" onchange="this.form.submit()" aria-label="{{ __('Which :one', ['one' => \App\Support\FormCalendar::one($frequency)]) }}"
            class="h-[46px] max-w-full rounded-xl border border-rule-strong bg-surface px-3 text-sm font-semibold text-ink shadow-sm">
        @if ($choices['several'])
            <optgroup label="{{ __('Several at once') }}">
                @foreach ($choices['several'] as $value => $label)
                    <option value="{{ $value }}" @selected($chosen === $value)>{{ $label }}</option>
                @endforeach
            </optgroup>
            <optgroup label="{{ __('One :one', ['one' => \App\Support\FormCalendar::one($frequency)]) }}">
        @endif
        @foreach ($choices['one'] as $value => $label)
            <option value="{{ $value }}" @selected($chosen === $value)>{{ $label }}</option>
        @endforeach
        @if ($choices['several'])</optgroup>@endif
    </select>
    <noscript><button class="rounded border border-rule-strong px-3 py-1.5 text-sm">{{ __('Show') }}</button></noscript>
</form>
