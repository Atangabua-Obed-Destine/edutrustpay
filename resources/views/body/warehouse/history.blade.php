@extends('layouts.console')

@section('title', __('Everything in and out'))
@section('subtitle', __('Every change of what :warehouse holds, the last first', ['warehouse' => $here->name()]))
@section('header-actions')
    <a href="{{ $here->url('history.export', ...$asked) }}" class="inline-flex items-center gap-1.5 rounded border border-rule-strong px-3 py-1.5 text-sm font-semibold text-ink hover:bg-surface-sunk">{!! \App\Support\Icon::svg('download', 'h-4 w-4') !!} Excel</a>
    <x-print-button />
@endsection

@php $box = 'rounded-lg border border-rule-strong bg-surface px-3 py-1.5'; $kinds = \App\Models\WarehouseEntry::kinds(); @endphp
@section('content')
<section class="rounded-2xl border border-rule bg-surface p-5">
    <form method="GET" class="no-print flex flex-wrap items-end gap-2 text-sm">
        <select name="kind" aria-label="{{ __('What') }}" class="{{ $box }}"><option value="">{{ __('Everything') }}</option>@foreach ($kinds as $k => $word)<option value="{{ $k }}" @selected(($asked['kind'] ?? '') === $k)>{{ $word }}</option>@endforeach</select>
        <label class="text-xs text-ink-muted">{{ __('From') }}<input type="date" name="from" value="{{ $asked['from'] ?? '' }}" class="{{ $box }} block text-sm text-ink"></label>
        <label class="text-xs text-ink-muted">{{ __('To') }}<input type="date" name="to" value="{{ $asked['to'] ?? '' }}" class="{{ $box }} block text-sm text-ink"></label>
        <input type="search" name="q" value="{{ $asked['q'] ?? '' }}" placeholder="{{ __('Product or code') }}" aria-label="{{ __('Find') }}" class="{{ $box }} w-52">
        <button class="rounded-lg bg-accent px-3 py-1.5 font-semibold text-white">{{ __('Show') }}</button>
    </form>
    @if ($here->costs() && $sums->isNotEmpty())
        <p class="mt-3 flex flex-wrap gap-x-5 gap-y-1 text-sm text-ink-soft">@foreach ($kinds as $k => $word)@if (isset($sums[$k]))<span>{{ $word }}: <strong class="tabular-nums text-ink">{{ money_text($sums[$k]->value) }}</strong></span>@endif @endforeach</p>
    @endif
    @include('body.warehouse.partials.entries', ['entries' => $entries, 'none' => $asked ? __('Nothing of this kind in these days.') : null])
    <div class="no-print mt-4">{{ $entries->links() }}</div>
</section>
@endsection
