@extends('layouts.console')

@section('title', $supplier->name)
@section('subtitle', implode(' · ', array_filter([$supplier->phone, $supplier->note, $supplier->is_active ? null : __('not used any more')])) ?: __('Supplier of :warehouse', ['warehouse' => $here->name()]))
@section('header-actions')<x-print-button />@endsection

@php
    $card = 'rounded-2xl border border-rule bg-surface p-5';
    $box = 'mt-0.5 block w-full rounded border border-rule-strong bg-surface px-3 py-2 text-sm text-ink';
    $label = 'block text-sm text-ink-soft';
    $today = local_today()->toDateString();
    $owed = $owing->sum(fn ($p) => (float) $p->owed());
    $overdue = $owing->filter->isOverdue()->sum(fn ($p) => (float) $p->owed());
    $methods = \App\Models\SupplierPayment::methods();
    // Three forms stand on this page: what was typed comes back only to the one it was typed in.
    $paying = old('method') !== null;
    $owing_form = old('owed_amount') !== null;
    $typed = fn (bool $mine, string $k, $else = null) => $mine ? old($k, $else) : $else;
    $id = fn (bool $mine) => $typed($mine, 'id', (string) \Illuminate\Support\Str::uuid());
@endphp
@section('content')
<x-breadcrumb :items="[__('Suppliers') => $here->url('suppliers'), $supplier->name => null]" />
<div class="space-y-6">
    @if ($errors->any())<div class="rounded border border-rose-300 bg-rose-50 px-4 py-3 text-sm text-rose-900" role="alert">@foreach ($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
    <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
        <x-kpi :label="__('Bought in all')" :value="money_text($purchases->whereNull('cancelled_at')->where('kind', 'goods')->sum(fn ($p) => (float) $p->total))" icon="receipt" tone="slate" />
        <x-kpi :label="__('Owed')" :value="money_text($owed)" icon="coins" tone="amber" />
        <x-kpi :label="__('Should have been paid by now')" :value="money_text($overdue)" icon="clock" tone="red" :alert="$overdue > 0" />
    </div>

    @if ($owing->isNotEmpty() && $here->may('pay'))
    <form method="POST" action="{{ $here->url('suppliers.pay', supplier: $supplier) }}" class="{{ $card }} no-print">
        @csrf
        <input type="hidden" name="id" value="{{ $id($paying) }}">
        <h2 class="text-[17px] font-bold text-ink">{{ __('Enter a payment') }}</h2>
        <p class="mt-1 text-sm text-ink-muted">{{ __('It pays the oldest debt first. To share it out yourself, open the list below.') }}</p>
        <div class="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
            <label class="{{ $label }}">{{ __('How much (FCFA)') }}<input name="amount" value="{{ $typed($paying, 'amount') }}" inputmode="decimal" maxlength="20" autocomplete="off" class="{{ $box }}"></label>
            <label class="{{ $label }}">{{ __('Paid on') }}<input name="paid_on" type="date" value="{{ $typed($paying, 'paid_on', $today) }}" max="{{ $today }}" required class="{{ $box }}"></label>
            <label class="{{ $label }}">{{ __('How') }}<select name="method" class="{{ $box }}">@foreach ($methods as $k => $word)<option value="{{ $k }}" @selected($typed($paying, 'method', 'cash') === $k)>{{ $word }}</option>@endforeach</select></label>
            <label class="{{ $label }}">{{ __('Note') }}<input name="note" value="{{ $typed($paying, 'note') }}" maxlength="500" class="{{ $box }}"></label>
        </div>
        <details class="mt-3" @if ($paying && array_filter((array) old('part'))) open @endif>
            <summary class="cursor-pointer text-sm font-semibold text-accent">{{ __('Which purchases it pays') }}</summary>
            <ul class="mt-2 divide-y divide-rule/60 text-sm">
                @foreach ($owing as $p)
                    <li class="flex flex-wrap items-center justify-between gap-3 py-2"><span>{{ $p->bought_on->translatedFormat('j M Y') }}{{ $p->invoice ? ' · '.$p->invoice : '' }}{{ $p->kind === 'before' ? ' · '.__('owed from before') : '' }} · {{ __(':amount owed', ['amount' => money_text($p->owed())]) }}</span><input name="part[{{ $p->uuid }}]" value="{{ $typed($paying, 'part.'.$p->uuid) }}" inputmode="decimal" maxlength="20" autocomplete="off" aria-label="{{ __('Paid of the purchase of :day', ['day' => $p->bought_on->translatedFormat('j M Y')]) }}" class="w-32 rounded border border-rule-strong bg-surface px-2 py-1.5 text-right"></li>
                @endforeach
            </ul>
        </details>
        <button class="mt-4 rounded bg-accent px-4 py-2 text-sm font-semibold text-white">{{ __('Enter the payment') }}</button>
    </form>
    @endif

    <section class="{{ $card }}">
        <h2 class="text-[17px] font-bold text-ink">{{ __('Purchases') }}</h2>
        @include('body.warehouse.partials.purchase-table', ['withSupplier' => false])
        @if ($here->may('purchase') && $supplier->is_active)<a href="{{ $here->url('purchases.create', supplier: $supplier->uuid) }}" class="no-print mt-3 inline-block text-sm font-semibold text-accent hover:underline">{{ __('Enter a purchase from :name', ['name' => $supplier->name]) }}</a>@endif
    </section>

    @if ($payments->isNotEmpty())
    <section class="{{ $card }}">
        <h2 class="text-[17px] font-bold text-ink">{{ __('Payments') }}</h2>
        <ul class="mt-2 divide-y divide-rule/60 text-sm">
            @foreach ($payments as $uuid => $parts)
                @php $one = $parts->first(); @endphp
                <li class="flex flex-wrap items-start gap-x-4 gap-y-1 py-2">
                    <span class="{{ $one->cancelled_at ? 'text-ink-muted line-through' : '' }}">{{ $one->paid_on->translatedFormat('j M Y') }} · <strong class="tabular-nums">{{ money_text($parts->sum(fn ($x) => (float) $x->amount)) }}</strong> · {{ $methods[$one->method] ?? $one->method }}{{ $one->paid_by ? ' · '.$one->paid_by : '' }}</span>
                    <span class="flex-1 text-ink-muted">{{ $one->with_purchase ? __('with the goods') : __('entered by :name', ['name' => $one->user_name]) }}{{ $one->note ? ' · “'.$one->note.'”' : '' }}@if ($one->cancelled_at) · {{ __('Cancelled by :name on :when: :why', ['name' => $one->cancelled_by_name, 'when' => local_time($one->cancelled_at), 'why' => $one->cancelled_why]) }}@endif</span>
                    @if (! $one->with_purchase && ! $one->cancelled_at && $here->may('pay'))
                        <details class="no-print"><summary class="cursor-pointer text-xs font-semibold text-rose-700">{{ __('Cancel it') }}</summary>
                            <form method="POST" action="{{ $here->url('suppliers.payments.cancel', supplier: $supplier, payment: $uuid) }}" class="mt-1 flex gap-2">@csrf <input name="why" required maxlength="500" placeholder="{{ __('Why?') }}" aria-label="{{ __('Why?') }}" class="w-48 rounded border border-rule-strong bg-surface px-2 py-1"><button class="rounded border border-rose-300 px-2 py-1 text-xs font-semibold text-rose-700">{{ __('Cancel the payment') }}</button></form>
                        </details>
                    @endif
                </li>
            @endforeach
        </ul>
    </section>
    @endif

    @if ($here->may('purchase'))
    <div class="no-print grid gap-6 lg:grid-cols-2">
        <details class="{{ $card }}" @if ($owing_form) open @endif>
            <summary class="cursor-pointer text-[17px] font-bold text-ink">{{ __('Something was owed from before') }}</summary>
            <form method="POST" action="{{ $here->url('suppliers.owed', supplier: $supplier) }}" class="mt-3 grid gap-3 sm:grid-cols-2">
                @csrf <input type="hidden" name="id" value="{{ $id($owing_form) }}">
                <p class="text-sm text-ink-muted sm:col-span-2">{{ __('A debt older than this warehouse in the console. No goods come into the stock with it.') }}</p>
                <label class="{{ $label }}">{{ __('How much is still owed (FCFA)') }}<input name="owed_amount" value="{{ $typed($owing_form, 'owed_amount') }}" required inputmode="decimal" maxlength="20" autocomplete="off" class="{{ $box }}"></label>
                <label class="{{ $label }}">{{ __('Since') }}<input name="since" type="date" value="{{ $typed($owing_form, 'since') }}" max="{{ $today }}" required class="{{ $box }}"></label>
                <label class="{{ $label }}">{{ __('To pay before') }}<input name="due_on" type="date" value="{{ $typed($owing_form, 'due_on') }}" class="{{ $box }}"></label>
                <label class="{{ $label }}">{{ __('Note') }}<input name="note" value="{{ $typed($owing_form, 'note') }}" maxlength="500" class="{{ $box }}"></label>
                <button class="justify-self-start rounded bg-accent px-4 py-2 text-sm font-semibold text-white">{{ __('Enter the debt') }}</button>
            </form>
        </details>
        <details class="{{ $card }}">
            <summary class="cursor-pointer text-[17px] font-bold text-ink">{{ __('Name, phone and note') }}</summary>
            <form method="POST" action="{{ $here->url('suppliers.update', supplier: $supplier) }}" class="mt-3 grid gap-3 sm:grid-cols-2">
                @csrf @method('PUT')
                <label class="{{ $label }}">{{ __('Name') }}<input name="name" value="{{ $supplier->name }}" required maxlength="191" class="{{ $box }}"></label>
                <label class="{{ $label }}">{{ __('Phone') }}<input name="phone" value="{{ $supplier->phone }}" maxlength="40" class="{{ $box }}"></label>
                <label class="{{ $label }} sm:col-span-2">{{ __('Note') }}<input name="note" value="{{ $supplier->note }}" maxlength="500" class="{{ $box }}"></label>
                <label class="flex items-center gap-2 text-sm text-ink"><input type="checkbox" name="is_active" value="1" @checked($supplier->is_active)> {{ __('Still used') }}</label>
                <button class="justify-self-start rounded bg-accent px-4 py-2 text-sm font-semibold text-white sm:col-span-2">{{ __('Save') }}</button>
            </form>
        </details>
    </div>
    @endif
</div>
@endsection
