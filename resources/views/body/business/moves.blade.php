@extends('layouts.console')

@section('title', __('Goods between branches'))
@section('subtitle', __('Asked for, on the way, and arrived, over the last 30 days'))

{{--
    Goods asked of or sent to another branch (contract 1.11 moves), or ordered
    here by the owner (1.12). The console keeps each step as the branches say
    it; it never changes a branch's stock. The steps and the stock of the
    warehouse are kept in this console.
--}}

@if ($mayOrder)
@section('header-actions')
    <a href="{{ route('body.business.order') }}" class="inline-flex items-center gap-1.5 rounded bg-accent px-3 py-1.5 text-sm font-semibold text-white hover:brightness-110">{!! \App\Support\Icon::svg('send', 'h-4 w-4') !!} {{ __('Send goods') }}</a>
@endsection
@endif

@section('content')
@php
    $open = $moves->filter->isOpen();
    $late = $moves->filter(fn ($m) => $service->isLate($m));
    $short = $moves->filter(fn ($m) => $m->state === 'received' && $m->shortLines());
    // Counted from what the branches said: with one that never sent anything, not all of it is known.
    $covers = \App\Services\BusinessService::covers($heard, $shops);
    $nothing = $heard === 0 && $moves->isEmpty();
    $count = fn ($n) => $nothing ? null : (string) $n;
    $sub = fn (string $words) => $nothing ? __('nothing sent yet') : $words.($covers ? ' · '.$covers : '');
    $calm = $covers ? 'slate' : 'green';
@endphp
<div class="space-y-6">
    <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
        <x-kpi :label="__('Open')" :value="$count($open->count())" icon="truck" tone="blue" :sub="$sub(__('asked for, or on the way'))" />
        <x-kpi :label="__('Waiting too long')" :value="$count($late->count())" icon="clock" :tone="$late->isNotEmpty() ? 'red' : $calm" :sub="$sub(__('asked 2 days ago, or sent 5 days ago'))" :alert="$late->isNotEmpty()" />
        <x-kpi :label="__('Arrived short')" :value="$count($short->count())" icon="alert-triangle" :tone="$short->isNotEmpty() ? 'red' : $calm" :sub="$sub(__('fewer received than sent'))" :alert="$short->isNotEmpty()" />
    </div>
    <section class="rounded-2xl border border-rule bg-surface p-5">
        @if ($nothing)
            <p class="mt-3 text-sm text-ink-muted">{{ __('Nothing sent yet.') }}</p>
        @else
        @include('body.business.partials.moves-table', ['moves' => $moves, 'service' => $service])
        @endif
        <p class="mt-3 text-xs text-ink-muted">{{ $warehouses > 0
            ? __('Each branch records its own stock when it sends or receives, and the warehouse is kept in this console; this page shows each step.')
            : __('Each branch records its own stock when it sends or receives; this page shows what they said, step by step.') }}</p>
    </section>
</div>
@endsection
