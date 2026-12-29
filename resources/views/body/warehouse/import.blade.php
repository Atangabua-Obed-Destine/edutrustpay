@extends('layouts.console')

@section('title', __('Bring in products from a branch'))
@section('subtitle', __('Its products come into the warehouse\'s list with their name, unit and price, and are matched at once'))

@php
    $rows = collect($suggestions['sure'])->map(fn ($s) => ['item' => $s['item'], 'near' => [$s['product']], 'sure' => true])
        ->concat(collect($suggestions['maybe'])->map(fn ($m) => ['item' => $m['item'], 'near' => array_map(fn ($n) => $n['product'], $m['near']), 'sure' => false]))->sortBy(fn ($r) => mb_strtolower($r['item']->name))->values();
@endphp
@section('content')
<x-breadcrumb :items="[__('Products and stock') => $here->url('products'), __('Bring in from a branch') => null]" />
@if (! $branch)
    <p class="max-w-2xl rounded-2xl border border-rule bg-surface p-5 text-sm text-ink-soft">{{ __('No branch has sent its stock list yet. As soon as one has, its products can be brought in here. Until then, add them one by one.') }}</p>
@else
<form method="POST" action="{{ $here->url('products.import.store') }}" data-pick-form class="space-y-4">
    @csrf
    <input type="hidden" name="branch" value="{{ $branch->uuid }}"><input type="hidden" name="lines"><input type="hidden" name="count">
    <section class="rounded-2xl border border-rule bg-surface p-5">
        <div class="flex flex-wrap items-center gap-2 text-sm">
            @foreach ($branches as $b)<a href="{{ $here->url('products.import', branch: $b->uuid) }}" @class(['rounded-full px-3 py-1 font-semibold ring-1', 'bg-accent text-white ring-accent' => $b->is($branch), 'text-ink-soft ring-rule-strong' => ! $b->is($branch)])>{{ $here->owner->shortName($b) }}</a>@endforeach
            <input type="search" data-filter placeholder="{{ __('Find in this list') }}" aria-label="{{ __('Find in this list') }}" class="w-52 rounded-lg border border-rule-strong px-3 py-1.5 sm:ml-auto">
        </div>
        @foreach ($errors->all() as $e)<p class="mt-3 text-sm font-semibold text-rose-700">{{ $e }}</p>@endforeach
        @if ($rows->isEmpty())
            <p class="mt-4 text-sm text-ink-muted">{{ __('Every product of this branch is in the list already.') }}</p>
        @else
        <div class="mt-3 overflow-x-auto"><table class="min-w-full text-sm">
            <thead><tr class="border-b border-rule text-left text-xs uppercase tracking-wide text-ink-muted"><th class="w-8 py-2"><input type="checkbox" data-all aria-label="{{ __('All of them') }}"></th><th class="py-2 pr-4 font-semibold">{{ __('Product of :branch', ['branch' => $here->owner->shortName($branch)]) }}</th><th class="py-2 pr-4 font-semibold">{{ __('In the warehouse\'s list') }}</th></tr></thead>
            <tbody>
            @foreach ($rows as $r)
                <tr class="border-b border-rule/60" data-sku="{{ $r['item']->sku }}">
                    <td class="py-2"><input type="checkbox" data-tick aria-label="{{ $r['item']->name }}"></td>
                    <td class="py-2 pr-4"><span class="font-medium text-ink">{{ $r['item']->name }}</span><span class="block text-xs text-ink-muted">{{ implode(' · ', array_filter([$r['item']->sku, $r['item']->category, $r['item']->unit])) }}</span></td>
                    <td class="py-2 pr-4">
                        <select data-as aria-label="{{ __('In the warehouse\'s list') }}" class="max-w-[16rem] rounded border border-rule-strong bg-surface px-2 py-1.5 text-sm">
                            <option value="new">{{ __('A new product') }}</option>
                            @foreach ($r['near'] as $p)<option value="{{ $p->uuid }}" @selected($r['sure'] && $loop->first)>{{ __('It is :name (:code)', ['name' => $p->name, 'code' => $p->sku]) }}</option>@endforeach
                        </select>
                        @if ($r['near'] && ! $r['sure'])<span class="block text-xs text-amber-800">{{ __('Something like it is in the list: look first.') }}</span>@endif
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table></div>
        @endif
    </section>
    @if ($rows->isNotEmpty())<button class="rounded bg-accent px-4 py-2 text-sm font-semibold text-white">{{ __('Bring in the chosen ones') }} (<span data-picked>0</span>)</button>@endif
</form>
@endif
@endsection
