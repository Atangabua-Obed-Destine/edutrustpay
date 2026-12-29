@extends('layouts.console')

@section('title', __('Send goods'))
@section('subtitle', __('To which branch?'))
@section('content')
<x-breadcrumb :items="[__('Deliveries') => $here->url('moves'), __('Send goods') => null]" />
@if ($branches->isEmpty())<p class="rounded-2xl border border-rule bg-surface p-5 text-sm text-ink-soft">{{ __('There is no branch yet to send goods to.') }}</p>@endif
<div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
    @foreach ($branches as $b)
        <div class="rounded-2xl border border-rule bg-surface p-5 text-sm">
            <h2 class="text-[17px] font-bold text-ink">{{ $here->owner->shortName($b['branch']) }}</h2>
            <p class="text-ink-muted">{{ $b['branch']->city }}</p>
            <p class="mt-2 text-ink-soft">{{ $b['list'] ? ($b['needs'] ? trans_choice('{1}Running out of 1 product that is held here|[2,*]Running out of :count products that are held here', $b['needs']) : __('Not running out of anything that is held here')) : __('Has not sent its stock list yet') }}</p>
            @if ($b['asked'])<p class="mt-1"><a href="{{ $here->url('moves', show: 'to_answer', branch: $b['branch']->uuid) }}" class="font-semibold text-amber-800 hover:underline">{{ trans_choice('{1}Has asked for goods: answer it|[2,*]Has asked for goods :count times: answer them', $b['asked']) }}</a></p>@endif
            <a href="{{ $here->url('send', to: $b['branch']->uuid) }}" class="mt-3 inline-block rounded bg-accent px-3 py-1.5 font-semibold text-white">{{ __('Send goods there') }}</a>
        </div>
    @endforeach
</div>
@endsection
