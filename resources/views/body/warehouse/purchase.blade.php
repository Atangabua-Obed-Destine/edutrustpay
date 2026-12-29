@extends('layouts.console')

@php
    $p = $purchase;
    $opening = $p->kind === 'opening';
    $card = 'rounded-2xl border border-rule bg-surface p-5';
    $q = fn ($v) => \App\Services\Warehouse\Num::q($v);
    $costs = $here->costs();
    $methods = \App\Models\SupplierPayment::methods();
@endphp
@section('title', $opening ? __('First stock of :day', ['day' => $p->bought_on->translatedFormat('j F Y')]) : ($p->kind === 'before' ? __('Owed from before') : __('Purchase of :day', ['day' => $p->bought_on->translatedFormat('j F Y')])))
@section('subtitle', implode(' · ', array_filter([$opening ? null : ($p->supplier?->name ?? __('paid on the spot')), $p->invoice, __('entered by :name on :when', ['name' => $p->user_name ?? '?', 'when' => local_time($p->created_at)])])))
@section('header-actions')<x-print-button />@endsection

@section('content')
<x-breadcrumb :items="[__('Purchases') => $here->url('purchases')] + [$p->bought_on->translatedFormat('j M Y') => null]" />
<div class="space-y-6">
    @if ($errors->any())<div class="rounded border border-rose-300 bg-rose-50 px-4 py-3 text-sm text-rose-900" role="alert">@foreach ($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
    @if ($p->cancelled_at)<div class="rounded-lg border-l-4 border-slate-400 bg-slate-50 px-4 py-3 text-sm text-slate-800">{{ __('Cancelled by :name on :when: :why', ['name' => $p->cancelled_by_name, 'when' => local_time($p->cancelled_at), 'why' => $p->cancelled_why]) }}</div>@endif
    @if ($costs)
    <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
        <x-kpi :label="$opening ? __('Value') : __('Total')" :value="money_text($p->total)" icon="receipt" tone="slate" />
        @unless ($opening)
            <x-kpi :label="__('Paid')" :value="money_text($p->paid)" icon="cash" tone="green" />
            <x-kpi :label="__('Owed')" :value="money_text($p->owed())" icon="coins" tone="amber" :sub="$p->due_on ? __('to pay before :day', ['day' => $p->due_on->translatedFormat('j M Y')]) : null" :alert="$p->isOverdue()" />
        @endunless
    </div>
    @endif

    @if ($p->lines->isNotEmpty())
    <section class="{{ $card }}">
        <h2 class="text-[17px] font-bold text-ink">{{ __('The goods') }}</h2>
        <ul class="mt-2 divide-y divide-rule/60 text-sm">
            @foreach ($p->lines as $l)
                <li class="py-3">
                    <div class="flex flex-wrap items-baseline gap-x-6 gap-y-1">
                        <span class="min-w-0 flex-1 basis-52"><a href="{{ $here->url('products.show', product: $l->product) }}" class="font-medium text-ink hover:underline">{{ $l->product->name }}</a> <span class="text-xs text-ink-muted">{{ $l->product->sku }}</span></span>
                        <span class="tabular-nums">{{ $q($l->qty) }} {{ $l->product->unit }}@if ($costs) × {{ money_text($l->unit_cost) }} = <strong>{{ money_text($l->total) }}</strong>@endif</span>
                    </div>
                    @foreach ((array) $l->corrections as $c)
                        <p class="mt-1 text-xs text-ink-muted">{{ __('Corrected by :name on :when', ['name' => $c['by'] ?? '?', 'when' => local_time(\Carbon\Carbon::parse($c['at']))]) }}: {{ $q($c['qty']) }} → {{ $q($c['to_qty']) }}@if ($costs), {{ money_text($c['unit_cost']) }} → {{ money_text($c['to_unit_cost']) }}@endif{{ empty($c['why']) ? '' : ' · “'.$c['why'].'”' }}@if ($costs && (float) $c['away'] !== 0.0) · {{ __(':amount left with goods already sent', ['amount' => money_text(abs((float) $c['away']))]) }}@endif</p>
                    @endforeach
                    @if ($mayCorrect)
                        <details class="no-print mt-1"><summary class="cursor-pointer text-xs font-semibold text-accent">{{ __('It was typed wrong') }}</summary>
                            <form method="POST" action="{{ $here->url('purchases.correct', purchase: $p, line: $l->id) }}" class="mt-2 flex flex-wrap items-end gap-3 rounded-xl bg-surface-sunk p-3">
                                @csrf <input type="hidden" name="id" value="{{ \Illuminate\Support\Str::uuid() }}">
                                <label class="text-xs text-ink-muted">{{ __('How many') }}<input name="qty" value="{{ $q($l->qty) }}" inputmode="decimal" required class="mt-0.5 block w-24 rounded border border-rule-strong bg-surface px-2 py-1.5 text-right text-sm"></label>
                                <label class="text-xs text-ink-muted">{{ __('One cost (FCFA)') }}<input name="unit_cost" value="{{ $q($l->unit_cost) }}" inputmode="decimal" required class="mt-0.5 block w-32 rounded border border-rule-strong bg-surface px-2 py-1.5 text-right text-sm"></label>
                                <label class="min-w-0 flex-1 text-xs text-ink-muted">{{ __('What was wrong') }}<input name="why" maxlength="500" class="mt-0.5 block w-full rounded border border-rule-strong bg-surface px-2 py-1.5 text-sm"></label>
                                <button class="rounded bg-accent px-3 py-1.5 text-sm font-semibold text-white">{{ __('Put it right') }}</button>
                            </form>
                        </details>
                    @endif
                </li>
            @endforeach
        </ul>
    </section>
    @endif
    @if ($p->note)<p class="{{ $card }} text-sm text-ink-soft">{{ $p->note }}</p>@endif

    @if ($costs && $p->payments->isNotEmpty())
    <section class="{{ $card }}">
        <h2 class="text-[17px] font-bold text-ink">{{ __('What was paid') }}</h2>
        <ul class="mt-2 divide-y divide-rule/60 text-sm">@foreach ($p->payments as $pay)<li class="flex flex-wrap gap-x-4 py-2 {{ $pay->cancelled_at ? 'text-ink-muted line-through' : '' }}"><span>{{ $pay->paid_on->translatedFormat('j M Y') }}</span><strong class="tabular-nums">{{ money_text($pay->amount) }}</strong><span class="text-ink-soft">{{ $methods[$pay->method] ?? $pay->method }}{{ $pay->paid_by ? ' · '.$pay->paid_by : '' }} · {{ $pay->with_purchase ? __('with the goods') : __('entered by :name', ['name' => $pay->user_name]) }}</span></li>@endforeach</ul>
    </section>
    @endif

    <div class="no-print flex flex-wrap items-start gap-4 text-sm">
        @if ($p->supplier && $costs && (float) $p->owed() > 0)<a href="{{ $here->url('suppliers.show', supplier: $p->supplier) }}" class="rounded bg-accent px-3 py-1.5 font-semibold text-white">{{ $here->may('pay') ? __('Pay :name', ['name' => $p->supplier->name]) : __('What is owed to :name', ['name' => $p->supplier->name]) }}</a>@endif
        @if ($mayCorrect)
            <details><summary class="cursor-pointer py-1.5 font-semibold text-rose-700">{{ $opening ? __('Cancel this first stock') : __('Cancel the purchase') }}</summary>
                <form method="POST" action="{{ $here->url('purchases.cancel', purchase: $p) }}" class="mt-2 flex flex-wrap gap-2" data-confirm="{{ __('Cancel it? Its goods leave the stock and nothing is owed for it any more. It cannot be brought back.') }}" data-confirm-ok="{{ __('Cancel it') }}" data-confirm-danger>@csrf <input name="why" required maxlength="500" placeholder="{{ __('Why?') }}" aria-label="{{ __('Why?') }}" class="w-64 rounded border border-rule-strong bg-surface px-3 py-1.5"><button class="rounded border border-rose-300 px-3 py-1.5 font-semibold text-rose-700">{{ __('Cancel it') }}</button></form>
            </details>
        @endif
    </div>
</div>
@endsection
