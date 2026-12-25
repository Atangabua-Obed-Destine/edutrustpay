@props(['institution'])

{{--
    The person to ring at an institution that has gone quiet, beside its name:
    "Sr Agnes · 677 00 00 00". Nothing recorded says so, because the next step
    is then to find the number, not to look for it on this page.
--}}
@if ($institution->contact_phone || $institution->contact_name || $institution->contact_email)
    <span {{ $attributes->merge(['class' => 'block text-xs font-normal text-ink-muted']) }}>
        {{ $institution->contact_name }}@if ($institution->contact_name && ($institution->contact_phone || $institution->contact_email)) · @endif
        @if ($institution->contact_phone)
            <a href="tel:{{ preg_replace('/[^0-9+]/', '', $institution->contact_phone) }}" class="whitespace-nowrap text-accent underline-offset-2 hover:underline">{{ $institution->contact_phone }}</a>
        @elseif ($institution->contact_email)
            <a href="mailto:{{ $institution->contact_email }}" class="text-accent underline-offset-2 hover:underline">{{ $institution->contact_email }}</a>
        @endif
    </span>
@else
    <span {{ $attributes->merge(['class' => 'block text-xs font-normal italic text-ink-muted']) }}>{{ __('no number recorded') }}</span>
@endif
