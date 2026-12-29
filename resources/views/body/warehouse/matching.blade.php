@extends('layouts.console')

@section('title', __('Which product is which'))
@section('subtitle', __('Every branch has its own codes. Say once what each product is, and it is remembered.'))

@php
    $card = 'rounded-2xl border border-rule bg-surface p-5';
    $name = $branch ? $here->owner->shortName($branch) : '';
    $doubtWords = ['renamed' => __('It now has another name there.'), 'other' => __('The code now belongs to another product there.'), 'gone' => __('The branch does not list this code any more.')];
@endphp
@section('content')
<x-breadcrumb :items="[__('Products and stock') => $here->url('products'), __('Match with the branches') => null]" />
<div class="space-y-6">
    @if ($errors->any())<div class="rounded border border-rose-300 bg-rose-50 px-4 py-3 text-sm text-rose-900" role="alert">@foreach ($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif

    @if ($proposals || $doubts->isNotEmpty())
    <section class="{{ $card }}">
        <h2 class="text-[17px] font-bold text-ink">{{ __('Waiting for your word') }}</h2>
        @foreach ($proposals as $p)
            <div class="mt-3 flex flex-wrap items-center gap-3 border-b border-rule/60 pb-3 text-sm">
                <p class="min-w-0 flex-1 basis-64 text-ink">{{ __(':branch received “:name” (:from) and booked it on its own product :code.', ['branch' => $here->owner->shortName($p['branch']), 'name' => $p['name'], 'from' => $p['from_sku'], 'code' => $p['sku'].($p['item'] ? ' · '.$p['item']->name : '')]) }} {{ __('Is it the same product?') }}</p>
                @foreach ([1 => __('Yes, that is it'), 0 => __('No')] as $yes => $word)
                    <form method="POST" action="{{ $here->url('matching.settle') }}">@csrf <input type="hidden" name="move" value="{{ $p['move']->uuid }}"><input type="hidden" name="line" value="{{ $p['line'] }}"><input type="hidden" name="yes" value="{{ $yes }}"><button class="rounded-lg px-3 py-1.5 font-semibold {{ $yes ? 'bg-accent text-white' : 'border border-rule-strong text-ink' }}">{{ $word }}</button></form>
                @endforeach
            </div>
        @endforeach
        @foreach ($doubts as $m)
            <div class="mt-3 flex flex-wrap items-center gap-3 border-b border-rule/60 pb-3 text-sm">
                <p class="min-w-0 flex-1 basis-64 text-ink"><span class="font-semibold">{{ $m->product->name }}</span> ({{ $m->product->sku }}) · {{ $here->owner->shortName($m->institution) }}: {{ $m->sku }} · {{ $m->name }}<span class="block text-amber-800">{{ $doubtWords[$m->doubt] ?? '' }}@if (! empty($m->seen['name'])) {{ __('Now it says: :code · :name', ['code' => $m->seen['sku'], 'name' => $m->seen['name']]) }}@endif</span></p>
                @if ($m->doubt !== 'gone')
                    <form method="POST" action="{{ $here->url('matching.confirm') }}">@csrf <input type="hidden" name="branch" value="{{ $m->institution->uuid }}"><input type="hidden" name="count" value="1"><input type="hidden" name="lines" value="{{ json_encode([['sku' => $m->seen['sku'] ?? $m->sku, 'as' => $m->product->uuid]]) }}"><button class="rounded-lg bg-accent px-3 py-1.5 font-semibold text-white">{{ __('It is the same product') }}</button></form>
                @endif
                <form method="POST" action="{{ $here->url('matching.undo') }}">@csrf <input type="hidden" name="match" value="{{ $m->id }}"><button class="rounded-lg border border-rule-strong px-3 py-1.5 font-semibold text-ink">{{ __('Undo the match') }}</button></form>
            </div>
        @endforeach
    </section>
    @endif

    @if (! $branch)
        <p class="{{ $card }} text-sm text-ink-soft">{{ __('There is no branch yet.') }}</p>
    @else
    <div class="flex flex-wrap items-center gap-2 text-sm">
        @foreach ($branches as $b)<a href="{{ $here->url('matching', branch: $b->uuid) }}" @class(['rounded-full px-3 py-1 font-semibold ring-1', 'bg-accent text-white ring-accent' => $b->is($branch), 'bg-surface text-ink-soft ring-rule-strong' => ! $b->is($branch)])>{{ $here->owner->shortName($b) }}</a>@endforeach
        <form method="GET" class="flex gap-2 sm:ml-auto"><input type="hidden" name="branch" value="{{ $branch->uuid }}"><input type="search" name="q" value="{{ $q }}" placeholder="{{ __('Name or code') }}" aria-label="{{ __('Find a product') }}" class="w-52 rounded-lg border border-rule-strong bg-surface px-3 py-1.5"><button class="rounded-lg bg-accent px-3 py-1.5 font-semibold text-white">{{ __('Find') }}</button></form>
    </div>
    @if (! $list)<p class="{{ $card }} text-sm text-ink-soft">{{ __(':branch has not sent its stock list yet, so its products are not known here.', ['branch' => $name]) }}</p>@endif

    @if ($sure)
    <form method="POST" action="{{ $here->url('matching.confirm') }}" data-pick-form class="{{ $card }}">
        @csrf
        <input type="hidden" name="branch" value="{{ $branch->uuid }}"><input type="hidden" name="lines"><input type="hidden" name="count">
        <h2 class="text-[17px] font-bold text-ink">{{ __('Same code, and the same or nearly the same name') }}</h2>
        <p class="mt-1 text-sm text-ink-muted">{{ __('Look through them, take the tick off what is wrong, and confirm the others together.') }}</p>
        <label class="mt-3 flex items-center gap-2 text-sm text-ink-soft"><input type="checkbox" data-all checked> {{ __('All of them') }}</label>
        <ul class="mt-2 divide-y divide-rule/60 text-sm">
            @foreach ($sure as $s)<li data-sku="{{ $s['item']->sku }}" class="flex items-center gap-3 py-2"><input type="checkbox" data-tick checked aria-label="{{ $s['item']->name }}"><input type="hidden" data-as value="{{ $s['product']->uuid }}"><span class="min-w-0 flex-1"><span class="font-medium text-ink">{{ $s['item']->name }}</span> <span class="text-ink-muted">{{ $s['item']->sku }}</span> = {{ $s['product']->name }} <span class="text-ink-muted">{{ $s['product']->sku }}</span></span></li>@endforeach
        </ul>
        <button class="mt-4 rounded bg-accent px-4 py-2 text-sm font-semibold text-white">{{ __('Confirm them') }} (<span data-picked>0</span>)</button>
    </form>
    @endif

    @if ($maybe)
    <form method="POST" action="{{ $here->url('matching.confirm') }}" data-pick-form class="{{ $card }}">
        @csrf
        <input type="hidden" name="branch" value="{{ $branch->uuid }}"><input type="hidden" name="lines"><input type="hidden" name="count">
        <h2 class="text-[17px] font-bold text-ink">{{ __('To look at one by one') }}</h2>
        <p class="mt-1 text-sm text-ink-muted">{{ __('Click what it is, or write the code of the warehouse. Leave empty what the warehouse does not deal in.') }}</p>
        <ul class="mt-2 divide-y divide-rule/60 text-sm">
            @foreach ($maybe as $m)
                <li data-sku="{{ $m['item']->sku }}" class="flex flex-wrap items-center gap-x-4 gap-y-2 py-3">
                    <span class="min-w-0 basis-full sm:basis-64"><span class="font-medium text-ink">{{ $m['item']->name }}</span><span class="block text-xs text-ink-muted">{{ implode(' · ', array_filter([$m['item']->sku, $m['item']->unit])) }}</span></span>
                    <input type="text" data-as list="etp-products" autocomplete="off" aria-label="{{ __('Code in the warehouse for :name', ['name' => $m['item']->name]) }}" placeholder="{{ __('Code in the warehouse') }}" class="w-44 rounded border border-rule-strong bg-surface px-3 py-1.5">
                    <span class="flex flex-wrap gap-2">
                        @foreach ($m['near'] as $n)<button type="button" data-is="{{ $n['product']->sku }}" class="rounded-full bg-sky-50 px-3 py-1 text-xs font-semibold text-sky-800 ring-1 ring-sky-200">{{ $n['product']->name }}</button>@endforeach
                        <button type="button" data-is="new" class="rounded-full px-3 py-1 text-xs font-semibold text-ink-soft ring-1 ring-rule-strong">{{ __('New in the list') }}</button>
                    </span>
                </li>
            @endforeach
        </ul>
        <datalist id="etp-products">@foreach ($products as $p)<option value="{{ $p->sku }}">{{ $p->name }}</option>@endforeach</datalist>
        @if ($more)<p class="mt-3 text-xs text-ink-muted">{{ __('and :n more: search for them, or save these first', ['n' => $more]) }}</p>@endif
        <button class="mt-4 rounded bg-accent px-4 py-2 text-sm font-semibold text-white">{{ __('Save these') }} (<span data-picked>0</span>)</button>
    </form>
    @endif

    <section class="{{ $card }}">
        <h2 class="text-[17px] font-bold text-ink">{{ __('Matched with :branch', ['branch' => $name]) }} <span class="font-normal text-ink-muted">({{ $matched->count() }})</span></h2>
        @if ($matched->isEmpty())<p class="mt-3 text-sm text-ink-muted">{{ __('None yet.') }}</p>@endif
        <ul class="mt-2 divide-y divide-rule/60 text-sm">
            @foreach ($matched as $m)
                <li class="flex items-center gap-3 py-2">
                    <span class="min-w-0 flex-1"><a href="{{ $here->url('products.show', product: $m->product) }}" class="font-medium text-ink hover:underline">{{ $m->product->name }}</a> <span class="text-ink-muted">{{ $m->product->sku }}</span> = {{ $m->name }} <span class="text-ink-muted">{{ $m->sku }}</span></span>
                    <form method="POST" action="{{ $here->url('matching.undo') }}" data-confirm="{{ __('Undo this match? The two are then different products again, until somebody matches them.') }}" data-confirm-ok="{{ __('Undo it') }}">@csrf <input type="hidden" name="match" value="{{ $m->id }}"><button class="text-xs font-semibold text-accent hover:underline">{{ __('Undo') }}</button></form>
                </li>
            @endforeach
        </ul>
    </section>
    @endif
</div>
@endsection
