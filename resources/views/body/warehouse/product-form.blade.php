@extends('layouts.console')

@section('title', $product->exists ? __('Change :name', ['name' => $product->name]) : __('Add a product'))
@section('subtitle', __('In the list of the warehouse. Each branch keeps its own codes and prices.'))

@php $q = fn ($v) => (float) $v > 0 ? \App\Services\Warehouse\Num::q($v) : null; @endphp
@section('content')
<x-breadcrumb :items="[__('Products and stock') => $here->url('products')] + ($product->exists ? [$product->name => $here->url('products.show', product: $product), __('Change') => null] : [__('Add a product') => null])" />
<form method="POST" action="{{ $product->exists ? $here->url('products.update', product: $product) : $here->url('products.store') }}" class="max-w-3xl space-y-6">
    @csrf
    @if ($product->exists) @method('PUT') @endif
    @isset($for)<input type="hidden" name="for" value="{{ $for->uuid }}">@endisset
    <section class="grid gap-4 rounded-2xl border border-rule bg-surface p-5 sm:grid-cols-2">
        <x-field name="name" :label="__('Name')" required class="sm:col-span-2"><x-input name="name" :value="$product->name" required maxlength="200" autofocus /></x-field>
        <x-field name="sku" :label="__('Code')" :required="$product->exists" :hint="$product->exists ? __('Goods already on the road keep the code they were sent with.') : __('Left empty, one is made.')"><x-input name="sku" :value="$product->sku" maxlength="60" autocomplete="off" /></x-field>
        <x-field name="unit" :label="__('Unit')" :hint="__('Pieces, boxes, metres… The same as in the branches: nothing is converted.')"><x-input name="unit" :value="$product->unit" maxlength="60" list="units" /></x-field>
        <x-field name="category" :label="__('Category')"><x-input name="category" :value="$product->category" maxlength="100" list="categories" /></x-field>
        <x-field name="price" :label="__('Selling price in the branches (FCFA)')" :hint="__('Needed to send it to a branch that does not have it yet.')"><x-input name="price" :value="$q($product->price)" inputmode="decimal" maxlength="20" /></x-field>
        <x-field name="alert" :label="__('Alert level')" :hint="__('The home page says when this few, or fewer, are left.')"><x-input name="alert" :value="$q($product->alert)" inputmode="decimal" maxlength="20" /></x-field>
        @if ($product->exists)
            <label class="flex items-start gap-2 text-sm text-ink sm:col-span-2"><input type="hidden" name="is_active" value="0"><input type="checkbox" name="is_active" value="1" class="mt-0.5" @checked(old('is_active', $product->is_active))> <span>{{ __('In use') }}<span class="block text-xs text-ink-muted">{{ __('Switched off, it cannot be bought or sent any more. Its history stays.') }}</span></span></label>
        @endif
    </section>
    <datalist id="units">@foreach ($units as $u)<option value="{{ $u }}"></option>@endforeach</datalist>
    <datalist id="categories">@foreach ($categories as $c)<option value="{{ $c }}"></option>@endforeach</datalist>
    <div class="flex flex-wrap items-center gap-3">
        <button class="rounded bg-accent px-4 py-2 text-sm font-semibold text-white">{{ $product->exists ? __('Save') : __('Add it to the list') }}</button>
        @unless ($product->exists || isset($for))<button name="another" value="1" class="rounded border border-rule-strong px-4 py-2 text-sm font-semibold text-ink">{{ __('Add it, and another') }}</button>@endunless
        <a href="{{ isset($for) ? $here->url('moves.show', move: $for) : $here->url('products') }}" class="text-sm text-ink-muted hover:underline">{{ __('Cancel') }}</a>
    </div>
</form>
@endsection
