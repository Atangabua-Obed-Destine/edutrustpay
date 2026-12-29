@extends('layouts.console')

@section('title', __('Write off a loss'))
@section('subtitle', __('Goods of :warehouse that are broken, spoiled, stolen or gone', ['warehouse' => $here->name()]))
@section('content')
<x-breadcrumb :items="[$here->name() => $here->url('home'), __('Write off a loss') => null]" />
<form method="POST" action="{{ $here->url('losses.store') }}" class="max-w-4xl space-y-6">
    @csrf <input type="hidden" name="id" value="{{ $id }}">
    <section class="rounded-2xl border border-rule bg-surface p-5">
        <x-goods :goods="$goods" :max="$max" :draft="'loss:'.$here->warehouse->uuid" :empty="__('Find what is lost below, and click it.')"
                 :columns="[['key' => 'qty', 'label' => __('How many'), 'kind' => 'qty', 'required' => true], ['key' => 'reason', 'label' => __('Why'), 'kind' => 'select', 'options' => collect($reasons)->map(fn ($word, $k) => [$k, $word])->values()->all()]]" />
    </section>
    <section class="rounded-2xl border border-rule bg-surface p-5"><x-field name="note" :label="__('What happened')"><x-input name="note" maxlength="500" data-draft /></x-field></section>
    <div class="flex items-center gap-3"><button class="rounded bg-accent px-4 py-2 text-sm font-semibold text-white">{{ __('Write it off') }}</button><a href="{{ $here->url('home') }}" class="text-sm text-ink-muted hover:underline">{{ __('Cancel') }}</a></div>
</form>
@endsection
