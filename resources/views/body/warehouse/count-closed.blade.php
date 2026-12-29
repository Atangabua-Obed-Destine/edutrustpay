@extends('layouts.console')

@php $r = (array) $count->result; $card = 'rounded-2xl border border-rule bg-surface p-5'; @endphp
@section('title', __('Count of :day', ['day' => local_time($count->closed_at, 'j F Y')]))
@section('subtitle', implode(' · ', array_filter([__('Closed by :name', ['name' => $count->closed_by_name]), $count->note])))
@section('header-actions')<x-print-button />@endsection
@section('content')
<x-breadcrumb :items="[__('Counting') => $here->url('counts'), local_time($count->closed_at, 'j M Y') => null]" />
<div class="space-y-6">
    <div class="grid grid-cols-2 gap-4 xl:grid-cols-4">
        <x-kpi :label="__('Products counted')" :value="count_text($r['counted'] ?? 0)" icon="list-check" tone="slate" :sub="__(':n as the books said', ['n' => $r['same'] ?? 0])" />
        <x-kpi :label="__('Less than the books')" :value="count_text($r['less'] ?? 0)" icon="alert-triangle" tone="red" />
        <x-kpi :label="__('More than the books')" :value="count_text($r['more'] ?? 0)" icon="package" tone="green" />
        @if ($value !== null)<x-kpi :label="__('What it changed (at cost)')" :value="money_text($value)" icon="coins" tone="teal" />@endif
    </div>
    @if (! empty($r['again']))<div class="rounded-lg border-l-4 border-amber-500 bg-amber-50 px-4 py-3 text-sm text-amber-900">{{ __('Not changed, because goods moved while they were counted: :names. Count them again.', ['names' => implode(', ', array_column($r['again'], 'name'))]) }}</div>@endif
    <section class="{{ $card }}"><h2 class="text-[17px] font-bold text-ink">{{ __('The differences') }}</h2>@include('body.warehouse.partials.entries', ['entries' => $entries, 'none' => __('None: everything was as the books said.')])</section>
</div>
@endsection
