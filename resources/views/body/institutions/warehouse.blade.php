@extends('layouts.console')

{{-- An owner's warehouse, for a reader who may not open its pages: what it is, and whom to call. --}}

@section('title', $institution->name)
@section('subtitle', implode(' · ', array_filter([$institution->typeLabel(), $institution->city])))

@section('content')
<section class="max-w-2xl rounded-2xl border border-rule bg-surface p-5 text-sm">
    <p class="flex items-start gap-3 text-ink">
        <span class="mt-0.5 text-ink-soft">{!! \App\Support\Icon::svg('building-warehouse', 'h-5 w-5') !!}</span>
        <span>{{ __('The warehouse of :body, kept in this console. It buys goods and sends them to the branches. It sells nothing and sends no figures, so there are no sales, no reports and no key here.', ['body' => $institution->body->name]) }}</span>
    </p>
    @if ($institution->contact_name || $institution->contact_phone || $institution->contact_email)
        <dl class="mt-4 grid gap-3 border-t border-rule pt-4 sm:grid-cols-3">
            @foreach ([__('Whom to call') => $institution->contact_name, __('Phone') => $institution->contact_phone, __('Email') => $institution->contact_email] as $label => $value)
                @if ($value)<div><dt class="text-xs text-ink-muted">{{ $label }}</dt><dd class="font-semibold text-ink">{{ $value }}</dd></div>@endif
            @endforeach
        </dl>
    @endif
</section>
@endsection
