@extends('layouts.console')

@section('title', __('Purchases'))
@section('subtitle', $here->name().($owed !== null ? ' · '.__(':amount FCFA still owed for these', ['amount' => money_text($owed)]) : ''))

@section('header-actions')
    @if ($here->may('purchase'))<a href="{{ $here->url('purchases.create') }}" class="rounded bg-accent px-3 py-1.5 text-sm font-semibold text-white hover:brightness-110">{{ __('Enter a purchase') }}</a>@endif
    @if ($here->costs())<a href="{{ $here->url('purchases.export', ...$asked) }}" class="inline-flex items-center gap-1.5 rounded border border-rule-strong px-3 py-1.5 text-sm font-semibold text-ink hover:bg-surface-sunk">{!! \App\Support\Icon::svg('download', 'h-4 w-4') !!} Excel</a>@endif
    <x-print-button />
@endsection

@section('content')
<section class="rounded-2xl border border-rule bg-surface p-5">
    <form method="GET" class="no-print flex flex-wrap gap-2 text-sm">
        <select name="supplier" aria-label="{{ __('Supplier') }}" class="rounded-lg border border-rule-strong bg-surface px-3 py-1.5"><option value="">{{ __('Every supplier') }}</option>@foreach ($suppliers as $s)<option value="{{ $s->uuid }}" @selected(($asked['supplier'] ?? '') === $s->uuid)>{{ $s->name }}</option>@endforeach</select>
        <select name="state" aria-label="{{ __('State') }}" class="rounded-lg border border-rule-strong bg-surface px-3 py-1.5">@foreach (['' => __('All'), 'owed' => __('Something still owed'), 'late' => __('Should have been paid'), 'cancelled' => __('Cancelled')] as $k => $word)<option value="{{ $k }}" @selected(($asked['state'] ?? '') === $k)>{{ $word }}</option>@endforeach</select>
        <input type="search" name="q" value="{{ $asked['q'] ?? '' }}" placeholder="{{ __('Product, invoice or note') }}" aria-label="{{ __('Find') }}" class="w-52 rounded-lg border border-rule-strong px-3 py-1.5">
        <button class="rounded-lg bg-accent px-3 py-1.5 font-semibold text-white">{{ __('Find') }}</button>
    </form>
    @include('body.warehouse.partials.purchase-table', ['purchases' => $purchases, 'withSupplier' => true])
    <div class="no-print mt-4">{{ $purchases->links() }}</div>
</section>
@endsection
