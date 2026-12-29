@extends('layouts.console')

@section('title', $product->name)
@section('subtitle', implode(' · ', array_filter([$product->sku, $product->category, $product->unit, $product->is_active ? null : __('not used any more')])))

@section('header-actions')
    @if ($here->may('products'))<a href="{{ $here->url('products.edit', product: $product) }}" class="rounded bg-accent px-3 py-1.5 text-sm font-semibold text-white">{{ __('Change') }}</a>@endif
    <x-print-button />
@endsection

@php
    $q = fn ($v) => \App\Services\Warehouse\Num::q($v);
    $low = (float) $product->alert > 0 && (float) ($row->qty ?? 0) <= (float) $product->alert;
@endphp
@section('content')
<x-breadcrumb :items="[__('Products and stock') => $here->url('products'), $product->name => null]" />
<div class="space-y-6">
    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <x-kpi :label="__('Held here')" :value="$q($row?->qty)" icon="package" tone="violet" :sub="(float) $product->alert > 0 ? __('alert at :n', ['n' => $q($product->alert)]) : null" :alert="$low" />
        @if ($here->costs())
            <x-kpi :label="__('One costs')" :value="$cost ? money_text((string) $cost) : null" icon="coins" tone="teal" :sub="$cost ? ((float) $row->qty > 0 ? __('average of what is held') : __('the last average known')) : __('not known yet')" />
            <x-kpi :label="__('Value')" :value="money_text($row->value ?? 0)" icon="cash" tone="green" />
        @endif
        <x-kpi :label="__('Selling price')" :value="(float) $product->price > 0 ? money_text($product->price) : null" icon="receipt" tone="amber" :sub="__('for a branch that gets it as new')" />
    </div>

    <section class="rounded-2xl border border-rule bg-surface p-5">
        <h2 class="text-[17px] font-bold text-ink">{{ __('In the branches') }}</h2>
        <div class="mt-3 overflow-x-auto"><table class="min-w-full text-sm">
            <thead><tr class="border-b border-rule text-left text-xs uppercase tracking-wide text-ink-muted"><th class="py-2 pr-4 font-semibold">{{ __('Branch') }}</th><th class="py-2 pr-4 font-semibold">{{ __('What it is there') }}</th><th class="py-2 pr-4 text-right font-semibold">{{ __('Held') }}</th><th class="py-2 pr-4 text-right font-semibold">{{ __('Sold in 30 days') }}</th><th class="py-2 pr-4 text-right font-semibold">{{ __('On the way') }}</th></tr></thead>
            <tbody>
            @foreach ($here->owner->branches() as $b)
                @php $m = $matches[$b->id] ?? null; $at = $here->needs->of($b)[$product->id] ?? null; @endphp
                <tr class="border-b border-rule/60">
                    <td class="py-2 pr-4 font-medium text-ink">{{ $here->owner->shortName($b) }}</td>
                    <td class="py-2 pr-4">
                        @if ($m){{ $m->sku }} · {{ $m->name }}@else<span class="text-ink-muted">{{ __('nobody has said yet') }}</span>@endif
                        @if ($m?->doubt)<span class="ml-1 rounded-full bg-amber-50 px-2 py-0.5 text-xs font-semibold text-amber-800 ring-1 ring-amber-200">{{ __('in doubt') }}</span>@endif
                        @if ($here->may('products') && (! $m || $m->doubt))<a href="{{ $here->url('matching', branch: $b->uuid) }}" class="ml-1 font-semibold text-accent hover:underline">{{ $m ? __('Look at it') : __('Match it') }}</a>@endif
                    </td>
                    <td class="py-2 pr-4 text-right tabular-nums">{{ $at['held'] ?? '—' }}</td><td class="py-2 pr-4 text-right tabular-nums">{{ $at['sold'] ?? '—' }}</td><td class="py-2 pr-4 text-right tabular-nums">{{ $at['coming'] ?? '—' }}</td>
                </tr>
            @endforeach
            </tbody>
        </table></div>
    </section>

    <section class="rounded-2xl border border-rule bg-surface p-5">
        <h2 class="text-[17px] font-bold text-ink">{{ __('Everything that came in and went out') }}</h2>
        @include('body.warehouse.partials.entries', ['entries' => $entries, 'product' => false])
        <div class="no-print mt-4">{{ $entries->links() }}</div>
    </section>
</div>
@endsection
