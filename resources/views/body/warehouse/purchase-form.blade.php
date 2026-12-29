@extends('layouts.console')

@section('title', __('Enter a purchase'))
@section('subtitle', __('The goods come into the stock of :warehouse at once, at what they cost', ['warehouse' => $here->name()]))

@php
    $card = 'rounded-2xl border border-rule bg-surface p-5';
    $today = local_today()->toDateString();
@endphp
@section('content')
<x-breadcrumb :items="[__('Purchases') => $here->url('purchases'), __('Enter a purchase') => null]" />
<form method="POST" action="{{ $here->url('purchases.store') }}" class="max-w-4xl space-y-6" id="etp-purchase">
    @csrf
    <input type="hidden" name="id" value="{{ $id }}">
    <section class="{{ $card }} grid gap-4 sm:grid-cols-2">
        <x-field name="supplier" :label="__('Supplier')" :hint="__('A new name is added to the suppliers. May stay empty when everything was paid on the spot.')"><x-input name="supplier" :value="$supplier" maxlength="191" list="suppliers" autocomplete="off" data-draft /></x-field>
        <x-field name="bought_on" :label="__('Bought on')" required><x-input name="bought_on" type="date" :value="$today" :max="$today" required /></x-field>
        <x-field name="invoice" :label="__('Invoice number')"><x-input name="invoice" maxlength="100" autocomplete="off" data-draft /></x-field>
        <x-field name="due_on" :label="__('To pay before')" :hint="__('When something stays owed. The home page reminds you a week before.')"><x-input name="due_on" type="date" /></x-field>
    </section>
    <datalist id="suppliers">@foreach ($suppliers as $s)<option value="{{ $s }}"></option>@endforeach</datalist>

    <section class="{{ $card }}">
        <h2 class="mb-3 text-[17px] font-bold text-ink">{{ __('What was bought') }}</h2>
        <x-goods :goods="$goods" :max="$max" :draft="'purchase:'.$here->warehouse->uuid"
                 :columns="[['key' => 'qty', 'label' => __('How many'), 'kind' => 'qty', 'required' => true], ['key' => 'cost', 'label' => __('One cost (FCFA)'), 'kind' => 'money', 'required' => true]]"
                 :total="['qty' => 'qty', 'each' => 'cost', 'words' => __('Total :n FCFA')]"
                 :create="$here->may('products') ? ['url' => $here->url('products.store'), 'nearest' => $here->url('products.nearest')] : null" />
    </section>

    <section class="{{ $card }}">
        <h2 class="text-[17px] font-bold text-ink">{{ __('What was paid with it') }}</h2>
        <div class="mt-3 flex flex-wrap gap-5 text-sm text-ink">
            @foreach (['nothing' => __('Nothing yet'), 'all' => __('All of it'), 'part' => __('A part')] as $k => $word)<label class="flex items-center gap-2"><input type="radio" name="paying" value="{{ $k }}" @checked(old('paying', 'nothing') === $k)> {{ $word }}</label>@endforeach
        </div>
        <div class="mt-4 grid gap-4 sm:grid-cols-3" data-paying>
            <x-field name="paid" :label="__('How much (FCFA)')" data-part><x-input name="paid" inputmode="decimal" maxlength="20" autocomplete="off" /></x-field>
            <x-field name="method" :label="__('How')"><x-select name="method" :options="\App\Models\SupplierPayment::methods()" selected="cash" /></x-field>
            <x-field name="paid_by" :label="__('Who paid')"><x-input name="paid_by" maxlength="191" /></x-field>
        </div>
    </section>
    <section class="{{ $card }}"><x-field name="note" :label="__('Note')"><x-input name="note" maxlength="500" data-draft /></x-field></section>
    <div class="flex items-center gap-3"><button class="rounded bg-accent px-4 py-2 text-sm font-semibold text-white">{{ __('Enter the purchase') }}</button><a href="{{ $here->url('purchases') }}" class="text-sm text-ink-muted hover:underline">{{ __('Cancel') }}</a></div>
</form>
@endsection

@push('scripts')
<script>
(() => {
    const form = document.getElementById('etp-purchase');
    const show = () => {
        const how = form.elements.paying.value;
        form.querySelector('[data-paying]').hidden = how === 'nothing';
        form.querySelector('[data-part]').hidden = how !== 'part';
    };
    form.addEventListener('change', show);
    form.addEventListener('goods:ready', show);
    show();
})();
</script>
@endpush
