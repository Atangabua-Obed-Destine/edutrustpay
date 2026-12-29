@extends('layouts.console')

@section('title', __('Stock across the branches'))
@section('subtitle', ($shops->contains(fn ($s) => $s->isWarehouse()) ? __('One line per product, one column per branch and for the warehouse, and what to do') : __('One line per product, one column per branch, and what to do')).(auth()->user()->can('finance.view') ? ' · '.__('Amounts in FCFA') : ''))

{{--
    Every branch's last stock list side by side, and after them what the warehouse
    holds by its books, kept in this console. Which products are the same is said by the
    matches to the warehouse's list, else by the code. The advice is the console's own: move goods from a
    branch where they sleep to one where they sell, order what nobody can
    spare, wake what has not sold in 90 days, and the same product priced
    differently.
--}}

@section('header-actions')
    @if ($mayOrder)
        <a href="{{ route('body.business.order') }}" class="inline-flex items-center gap-1.5 rounded bg-accent px-3 py-1.5 text-sm font-semibold text-white hover:brightness-110">{!! \App\Support\Icon::svg('send', 'h-4 w-4') !!} {{ __('Send goods') }}</a>
    @endif
    <x-print-button />
@endsection

@php
    $money = auth()->user()->can('finance.view');
    $svc = app(\App\Services\BusinessService::class);
    $names = $shops->mapWithKeys(fn ($s) => [$s->id => $svc->shortName($s)]);
    $kinds = ['move' => [__('Move'), 'bg-sky-50 text-sky-800 ring-sky-200'], 'order' => [__('Order'), 'bg-violet-50 text-violet-800 ring-violet-200'], 'asleep' => [__('Asleep'), 'bg-slate-100 text-slate-700 ring-slate-200'], 'price' => [__('Price'), 'bg-amber-50 text-amber-800 ring-amber-200']];
    $qty = fn ($v) => \App\Services\BusinessService::q($v);
    // The branches whose list has come in: a column without one is unknown, not empty.
    $branches = $shops->reject(fn ($s) => $s->isWarehouse());
    $noList = $branches->reject(fn ($s) => isset($stock['lists'][$s->id]));
    $hasWarehouse = $branches->count() < $shops->count();
    $covers = \App\Services\BusinessService::covers($branches->count() - $noList->count(), $branches->count());
@endphp

@section('content')
<div class="space-y-6">
    {{-- The lists and when each came in. --}}
    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
        @foreach ($shops as $shop)
            @php $list = $stock['lists'][$shop->id] ?? null; @endphp
            <x-kpi :label="$names[$shop->id]" :value="! $list ? null : ($money ? money_text($stock['value'][$shop->id] ?? 0) : count_text($list->item_count))" :icon="$shop->isWarehouse() ? 'building-warehouse' : 'building-store'" :tone="$shop->isWarehouse() ? 'violet' : 'teal'"
                   :sub="$shop->isWarehouse() ? trans_choice('{0}no product held now|{1}1 product held now|[2,*]:count products held now', $list->item_count, ['count' => count_text($list->item_count)]) : ($list ? __(':n products · list of :when', ['n' => $list->item_count, 'when' => \Carbon\Carbon::parse($list->generated_at)->setTimezone('Africa/Douala')->translatedFormat('j M H:i')]).($list->skipped ? ' · '.__(':n left out (code not usable)', ['n' => $list->skipped]) : '') : ($svc->hasSentSales($shop) ? __('No stock list yet') : __('nothing sent yet')))" />
        @endforeach
    </div>
    @if ($money && $hasWarehouse)
        @include('body.business.partials.stock-total', ['value' => $stock['value'], 'road' => $stock['road'], 'service' => $svc])
    @endif

    {{-- What to do. --}}
    <section class="rounded-2xl border border-rule bg-surface p-5">
        <h2 class="flex items-center gap-2 text-[17px] font-bold text-ink">{!! \App\Support\Icon::svg('sparkles', 'h-5 w-5 text-ink-soft') !!} {{ __('What to do') }}</h2>
        @forelse ($stock['advice'] as $a)
            <div class="mt-3 flex items-start gap-3">
                <span class="mt-0.5 rounded-full px-2 py-0.5 text-[11px] font-semibold ring-1 {{ $kinds[$a['kind']][1] }}">{{ $kinds[$a['kind']][0] }}</span>
                <p class="min-w-0 text-sm text-ink">{{ $a['text'] }} @include('body.business.partials.order-link', ['a' => $a, 'service' => $svc])</p>
            </div>
        @empty
            <p class="mt-3 text-sm text-ink-muted">{{ $noList->isEmpty() ? __('Nothing to suggest: every branch holds what it sells.') : ($noList->count() === $branches->count() ? __('No stock list has come in yet.') : __('Nothing to suggest from the stock lists that have come in.')) }}</p>
        @endforelse
        @if ($noList->isNotEmpty() && $noList->count() < $branches->count())
            <p class="mt-3 text-xs text-ink-muted">{{ __('Not counted here, because no stock list has come from it yet: :names.', ['names' => $noList->map(fn ($s) => $names[$s->id])->implode(', ')]) }}</p>
        @endif
    </section>

    {{-- Product by product. --}}
    <section class="rounded-2xl border border-rule bg-surface p-5">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="flex items-center gap-2 text-[17px] font-bold text-ink">{!! \App\Support\Icon::svg('package', 'h-5 w-5 text-ink-soft') !!} {{ __('Product by product') }}</h2>
            <form method="GET" class="flex gap-2 no-print">
                <input type="search" name="q" value="{{ $q }}" placeholder="{{ __('Find a product') }}" class="rounded-lg border border-rule-strong px-3 py-1.5 text-sm">
                <button class="rounded-lg bg-accent px-3 py-1.5 text-sm font-semibold text-white">{{ __('Find') }}</button>
            </form>
        </div>
        <div class="mt-3 overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead>
                    <tr class="border-b border-rule text-left text-xs uppercase tracking-wide text-ink-muted">
                        <th class="py-2 pr-4 font-semibold">{{ __('Product') }}</th>
                        @foreach ($shops as $shop)
                            <th class="py-2 pr-4 text-right font-semibold">{{ $names[$shop->id] }}<span class="block font-normal normal-case">{{ ! isset($stock['lists'][$shop->id]) ? __('nothing sent yet') : ($shop->isWarehouse() ? __('warehouse · held') : __('held · sold 30 d')) }}</span></th>
                        @endforeach
                        <th class="py-2 pr-4 text-right font-semibold">{{ __('All') }}@if ($covers)<span class="block font-normal normal-case">{{ $covers }}</span>@endif</th>
                        @if ($money)<th class="py-2 pr-4 text-right font-semibold">{{ __('Value at cost') }}</th>@endif
                        <th class="py-2 pr-4 font-semibold">{{ __('To do') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($rows as $r)
                        <tr class="border-b border-rule/60 align-top">
                            <td class="py-2 pr-4"><span class="font-medium text-ink">{{ $r['name'] }}</span><span class="block text-xs text-ink-muted">{{ $r['sku'] }}@if ($r['category']) · {{ $r['category'] }}@endif</span></td>
                            @foreach ($shops as $shop)
                                @php $s = $r['at'][$shop->id] ?? null; $low = $s && $s['sold_30'] > 0 && $s['qty'] <= max($s['alert'] ?? 0, 0); @endphp
                                <td class="py-2 pr-4 text-right tabular-nums">
                                    @if ($s)
                                        <span class="{{ $low ? 'font-bold text-rose-700' : 'font-semibold text-ink' }}">{{ $qty($s['qty']) }}</span>@unless ($shop->isWarehouse()) <span class="text-ink-muted">· {{ $qty($s['sold_30']) }}</span>@endunless

                                        @if ($s['promised'] > 0)<span class="block text-xs text-ink-muted">{{ __(':n promised', ['n' => $qty($s['promised'])]) }}</span>@endif
                                        @if ($s['coming'] > 0)<span class="block text-xs text-ink-muted">{{ __(':n on the way', ['n' => $qty($s['coming'])]) }}</span>@endif
                                        @if ($money && ! $shop->isWarehouse())<span class="block text-xs text-ink-muted whitespace-nowrap!">{{ money_text($s['price']) }}</span>@endif
                                    @else
                                        <span class="text-ink-muted">—</span>
                                    @endif
                                </td>
                            @endforeach
                            <td class="py-2 pr-4 text-right font-semibold tabular-nums">{{ $qty($r['qty']) }}</td>
                            @if ($money)<td class="py-2 pr-4 text-right tabular-nums">{{ money_text($r['value']) }}</td>@endif
                            <td class="py-2 pr-4">
                                @foreach ($r['advice'] as $a)
                                    <span class="mr-1 rounded-full px-2 py-0.5 text-[11px] font-semibold ring-1 {{ $kinds[$a['kind']][1] }}" title="{{ $a['text'] }}">{{ $kinds[$a['kind']][0] }}</span>
                                @endforeach
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="{{ 4 + $shops->count() }}" class="py-6 text-center text-ink-muted">{{ $q !== '' ? __('No product matches.') : __('No stock list has come in yet.') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    @can('body.update')
        <form method="POST" action="{{ route('body.business.share-stock') }}" class="no-print flex flex-wrap items-center gap-3 rounded-2xl border border-rule bg-surface px-5 py-3 text-sm">
            @csrf
            <input type="hidden" name="share" value="{{ $body->share_stock ? 0 : 1 }}">
            <span class="min-w-0 flex-1 text-ink-soft">{{ $body->share_stock ? __('The branches see each other\'s quantities at their tills (never costs or profits).') : __('The branches do not see each other\'s stock.') }}@if ($hasWarehouse && ! $body->share_stock) {{ __('They can still ask the warehouse for goods, and send goods back to it.') }}@endif</span>
            <button class="rounded-lg border border-rule-strong px-3 py-1.5 font-semibold">{{ $body->share_stock ? __('Stop sharing') : __('Share again') }}</button>
        </form>
    @endcan
</div>
@endsection
