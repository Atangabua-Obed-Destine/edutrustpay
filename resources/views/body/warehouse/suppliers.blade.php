@extends('layouts.console')

@section('title', __('Suppliers'))
@section('subtitle', __('Whom :warehouse buys from, and what is owed to each · Amounts in FCFA', ['warehouse' => $here->name()]))
@section('header-actions')
    <a href="{{ $here->url('suppliers.export') }}" class="inline-flex items-center gap-1.5 rounded border border-rule-strong px-3 py-1.5 text-sm font-semibold text-ink hover:bg-surface-sunk">{!! \App\Support\Icon::svg('download', 'h-4 w-4') !!} Excel</a>
    <x-print-button />
@endsection

@php $card = 'rounded-2xl border border-rule bg-surface p-5'; $box = 'rounded border border-rule-strong bg-surface px-3 py-2 text-sm'; @endphp
@section('content')
<div class="space-y-6">
    <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
        <x-kpi :label="__('Suppliers')" :value="count_text($rows->count())" icon="users" tone="slate" />
        <x-kpi :label="__('Owed to them')" :value="money_text($rows->sum('owed'))" icon="receipt" tone="amber" />
        <x-kpi :label="__('Should have been paid by now')" :value="money_text($rows->sum('overdue'))" icon="clock" tone="red" :alert="$rows->sum('overdue') > 0" />
    </div>
    <section class="{{ $card }}">
        <div class="overflow-x-auto"><table class="min-w-full text-sm">
            <thead><tr class="border-b border-rule text-left text-xs uppercase tracking-wide text-ink-muted"><th class="py-2 pr-4 font-semibold">{{ __('Supplier') }}</th><th class="py-2 pr-4 font-semibold">{{ __('Last purchase') }}</th><th class="py-2 pr-4 text-right font-semibold">{{ __('Bought') }}</th><th class="py-2 pr-4 text-right font-semibold">{{ __('Owed') }}</th><th class="py-2 pr-4 text-right font-semibold">{{ __('Should have been paid') }}</th></tr></thead>
            <tbody>
            @forelse ($rows as $r)
                <tr class="border-b border-rule/60 {{ $r['supplier']->is_active ? '' : 'text-ink-muted' }}">
                    <td class="min-w-32 py-2 pr-4"><a href="{{ $here->url('suppliers.show', supplier: $r['supplier']) }}" class="font-semibold text-accent hover:underline">{{ $r['supplier']->name }}</a>@if ($r['supplier']->phone)<span class="block text-xs text-ink-muted">{{ $r['supplier']->phone }}</span>@endif</td>
                    <td class="whitespace-nowrap py-2 pr-4">{{ $r['last']?->translatedFormat('j M Y') ?? '—' }}</td>
                    <td class="whitespace-nowrap py-2 pr-4 text-right tabular-nums">{{ money_text($r['bought']) }}</td>
                    <td class="whitespace-nowrap py-2 pr-4 text-right font-semibold tabular-nums">{{ $r['owed'] > 0 ? money_text($r['owed']) : '—' }}</td>
                    <td class="whitespace-nowrap py-2 pr-4 text-right tabular-nums {{ $r['overdue'] > 0 ? 'font-semibold text-rose-700' : '' }}">{{ $r['overdue'] > 0 ? money_text($r['overdue']) : '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="5" class="py-8 text-center text-ink-muted">{{ __('No supplier yet. A supplier is added with the first purchase from them, or below.') }}</td></tr>
            @endforelse
            </tbody>
        </table></div>
    </section>
    @if ($here->may('purchase'))
    <form method="POST" action="{{ $here->url('suppliers.store') }}" class="{{ $card }} no-print">
        @csrf
        <h2 class="text-[17px] font-bold text-ink">{{ __('Add a supplier') }}</h2>
        <div class="mt-3 grid gap-3 sm:flex sm:flex-wrap sm:items-end">
            <x-field name="name" :label="__('Name')" required class="flex-1"><x-input name="name" required maxlength="191" autocomplete="off" /></x-field>
            <x-field name="phone" :label="__('Phone')"><x-input name="phone" maxlength="40" autocomplete="off" /></x-field>
            <x-field name="note" :label="__('Note')" class="flex-1"><x-input name="note" maxlength="500" /></x-field>
            <button class="justify-self-start rounded bg-accent px-4 py-2 text-sm font-semibold text-white">{{ __('Add') }}</button>
        </div>
    </form>
    @endif
</div>
@endsection
