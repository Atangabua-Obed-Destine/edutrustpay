@extends('layouts.console')

@section('title', __('Products and stock'))
@section('subtitle', $here->name().($value !== null ? ' · '.__('worth :amount FCFA at cost', ['amount' => money_text($value)]) : ''))

@php $plain = 'inline-flex items-center gap-1.5 rounded border border-rule-strong px-3 py-1.5 text-sm font-semibold text-ink hover:bg-surface-sunk'; @endphp
@section('header-actions')
    @if ($here->may('products'))
        <a href="{{ $here->url('products.create') }}" class="rounded bg-accent px-3 py-1.5 text-sm font-semibold text-white hover:brightness-110">{{ __('Add a product') }}</a>
        <a href="{{ $here->url('products.import') }}" class="{{ $plain }}">{{ __('Bring in from a branch') }}</a>
        <a href="{{ $here->url('matching') }}" class="{{ $plain }}">{{ __('Match with the branches') }}@if ($toSettle) <span class="rounded-full bg-amber-500 px-1.5 text-xs text-white">{{ $toSettle }}</span>@endif</a>
    @endif
    @if ($here->may('count') && $here->costs())<a href="{{ $here->url('opening') }}" class="{{ $plain }}">{{ __('Enter the first stock') }}</a>@endif
    <a href="{{ $here->url('products.export', show: $show, q: $q) }}" class="{{ $plain }}">{!! \App\Support\Icon::svg('download', 'h-4 w-4') !!} Excel</a>
    <x-print-button />
@endsection

@section('content')
<section class="rounded-2xl border border-rule bg-surface p-5">
    <div class="no-print flex flex-wrap items-center gap-3 text-sm">
        @foreach (['all' => __('All'), 'held' => __('Held'), 'low' => __('To buy again'), 'off' => __('Not used any more')] as $key => $word)
            <a href="{{ $here->url('products', show: $key, q: $q) }}" @class(['rounded-full px-3 py-1 font-semibold ring-1', 'bg-accent text-white ring-accent' => $show === $key, 'text-ink-soft ring-rule-strong hover:bg-surface-sunk' => $show !== $key])>{{ $word }}</a>
        @endforeach
        <form method="GET" class="flex gap-2 sm:ml-auto">
            <input type="hidden" name="show" value="{{ $show }}">
            <input type="search" name="q" value="{{ $q }}" placeholder="{{ __('Name, code or category') }}" aria-label="{{ __('Find a product') }}" class="w-52 rounded-lg border border-rule-strong px-3 py-1.5">
            <button class="rounded-lg bg-accent px-3 py-1.5 font-semibold text-white">{{ __('Find') }}</button>
        </form>
    </div>
    <div class="mt-3 overflow-x-auto">
        <table class="min-w-full text-sm">
            <thead><tr class="border-b border-rule text-left text-xs uppercase tracking-wide text-ink-muted">
                <th class="py-2 pr-4 font-semibold">{{ __('Product') }}</th>
                <th class="py-2 pr-4 text-right font-semibold">{{ __('Held here') }}</th>
                @if ($here->costs())<th class="py-2 pr-4 text-right font-semibold">{{ __('One costs') }}</th><th class="py-2 pr-4 text-right font-semibold">{{ __('Value') }}</th>@endif
                <th class="py-2 pr-4 text-right font-semibold">{{ __('Selling price') }}</th>
                @foreach ($branches as $b)<th class="py-2 pr-4 text-right font-semibold">{{ $here->owner->shortName($b) }}<span class="block font-normal normal-case">{{ $here->owner->list($b) ? __('held · sold 30 d') : __('nothing sent yet') }}</span></th>@endforeach
            </tr></thead>
            <tbody>
            @forelse ($rows as $r)
                @php $p = $r['product']; @endphp
                <tr class="border-b border-rule/60 align-top">
                    <td class="py-2 pr-4"><a href="{{ $here->url('products.show', product: $p) }}" class="font-medium text-ink hover:underline">{{ $p->name }}</a><span class="block text-xs text-ink-muted">{{ implode(' · ', array_filter([$p->sku, $p->category, $p->is_active ? null : __('not used any more')])) }}</span></td>
                    <td class="whitespace-nowrap py-2 pr-4 text-right tabular-nums"><span class="{{ $r['low'] ? 'font-bold text-rose-700' : 'font-semibold text-ink' }}">{{ $r['qty'] }}</span> <span class="text-xs text-ink-muted">{{ $p->unit }}</span>@if ($r['low'])<span class="block text-xs text-rose-700">{{ __('alert at :n', ['n' => \App\Services\Warehouse\Num::q($p->alert)]) }}</span>@endif</td>
                    @if ($here->costs())<td class="py-2 pr-4 text-right tabular-nums">{{ $r['cost'] ? money_text($r['cost']) : '—' }}</td><td class="py-2 pr-4 text-right tabular-nums">{{ money_text($r['value']) }}</td>@endif
                    <td class="py-2 pr-4 text-right tabular-nums">{{ (float) $p->price > 0 ? money_text($p->price) : '—' }}</td>
                    @foreach ($branches as $b)
                        @php $at = $here->needs->of($b)[$p->id] ?? null; @endphp
                        <td class="whitespace-nowrap py-2 pr-4 text-right tabular-nums">@if ($at)<span class="{{ $at['need'] ? 'font-bold text-rose-700' : 'font-semibold text-ink' }}">{{ $at['held'] }}</span> <span class="text-ink-muted">· {{ $at['sold'] }}</span>@if ($at['coming'] !== '0')<span class="block text-xs text-ink-muted">{{ __(':n on the way', ['n' => $at['coming']]) }}</span>@endif @else<span class="text-ink-muted">—</span>@endif</td>
                    @endforeach
                </tr>
            @empty
                <tr><td colspan="{{ 6 + $branches->count() }}" class="py-8 text-center text-ink-muted">{{ $any ? __('No product matches.') : __('The product list is empty. Bring it in from a branch, or add the products one by one.') }}</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <div class="no-print mt-4">{{ $rows->links() }}</div>
</section>
@endsection
