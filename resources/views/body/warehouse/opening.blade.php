@extends('layouts.console')

@section('title', __('What is in the warehouse today'))
@section('subtitle', __('The first stock of each product: how many there are, and what one cost'))

@section('content')
<x-breadcrumb :items="[__('Products and stock') => $here->url('products'), __('Enter the first stock') => null]" />
<form method="POST" action="{{ $here->url('opening.store') }}" class="max-w-4xl space-y-6">
    @csrf
    <input type="hidden" name="id" value="{{ $id }}">
    <section class="rounded-2xl border border-rule bg-surface p-5">
        <p class="mb-4 text-sm text-ink-soft">{{ __('Count first, then write here. It can be done in several parts, on several days. What is bought later is entered as a purchase.') }}@if ($known) {{ trans_choice('{1}1 product has its first stock already and is not offered here.|[2,*]:count products have their first stock already and are not offered here.', $known) }}@endif</p>
        <x-goods :goods="$goods" :max="$max" :draft="'opening:'.$here->warehouse->uuid"
                 :columns="[['key' => 'qty', 'label' => __('How many'), 'kind' => 'qty', 'required' => true], ['key' => 'cost', 'label' => __('One cost (FCFA)'), 'kind' => 'money', 'required' => true]]"
                 :total="['qty' => 'qty', 'each' => 'cost', 'words' => __('Total :n FCFA')]"
                 :create="$here->may('products') ? ['url' => $here->url('products.store'), 'nearest' => $here->url('products.nearest')] : null" />
    </section>
    <div class="flex items-center gap-3">
        <button class="rounded bg-accent px-4 py-2 text-sm font-semibold text-white">{{ __('Enter this stock') }}</button>
        <a href="{{ $here->url('products') }}" class="text-sm text-ink-muted hover:underline">{{ __('Cancel') }}</a>
    </div>
</form>
@endsection
