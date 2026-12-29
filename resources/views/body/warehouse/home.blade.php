@extends('layouts.console')

{{-- The warehouse at a glance: what waits, what it holds and owes, what happened last. --}}

@section('title', $here->name())
@section('subtitle', trim(($here->warehouse->city ? $here->warehouse->city.' · ' : '').__('What it buys, holds, sends to the branches and gets back').($here->costs() ? ' · '.__('Amounts in FCFA') : '')))

@section('header-actions')
    @if ($here->may('send'))<a href="{{ $here->url('send') }}" class="inline-flex items-center gap-1.5 rounded bg-accent px-3 py-1.5 text-sm font-semibold text-white hover:brightness-110">{!! \App\Support\Icon::svg('truck', 'h-4 w-4') !!} {{ __('Send goods') }}</a>@endif
    @if ($here->may('purchase'))<a href="{{ $here->url('purchases.create') }}" class="inline-flex items-center gap-1.5 rounded border border-rule-strong px-3 py-1.5 text-sm font-semibold text-ink hover:bg-surface-sunk">{!! \App\Support\Icon::svg('receipt', 'h-4 w-4') !!} {{ __('Enter a purchase') }}</a>@endif
    @if ($here->may('count'))<a href="{{ $here->url('losses.create') }}" class="inline-flex items-center gap-1.5 rounded border border-rule-strong px-3 py-1.5 text-sm font-semibold text-ink hover:bg-surface-sunk">{{ __('Write off a loss') }}</a>@endif
    @can('institution.update')<a href="{{ $here->url('settings') }}" class="text-sm text-ink-muted hover:underline">{{ __('Settings') }}</a>@endcan
@endsection

@php
    $card = 'rounded-2xl border border-rule bg-surface p-5';
    $list = fn ($moves, $end) => $moves->map(fn ($m) => $here->owner->shortName($m->{$end}))->unique()->implode(', ');
    // What waits: words, how many, where, and whether it presses.
    $waits = array_values(array_filter([
        $toAnswer->isNotEmpty() ? [trans_choice('{1}1 request or order to answer|[2,*]:count requests and orders to answer', $toAnswer->count()).': '.$list($toAnswer, 'to'), $here->url('moves', show: 'to_answer'), 'clipboard-list', true] : null,
        $toReceive->isNotEmpty() ? [trans_choice('{1}1 load sent back, to count and receive|[2,*]:count loads sent back, to count and receive', $toReceive->count()).': '.$list($toReceive, 'from'), $here->url('moves', show: 'to_receive'), 'package', true] : null,
        $late->isNotEmpty() ? [trans_choice('{1}1 delivery has been on the way for more than 5 days|[2,*]:count deliveries have been on the way for more than 5 days', $late->count()).': '.$list($late, 'to'), $here->url('moves', show: 'road'), 'clock', true] : null,
        $lookInto->isNotEmpty() ? [trans_choice('{1}1 delivery was received after it was taken back, and its goods were not all here any more|[2,*]:count deliveries were received after they were taken back, and their goods were not all here any more', $lookInto->count()), $here->url('moves.show', move: $lookInto->first()), 'alert-triangle', true] : null,
        $overdue > 0 ? [__(':amount should have been paid to suppliers by now', ['amount' => money_text($overdue)]), $here->url('suppliers'), 'coins', true] : null,
        $soonSum > $overdue ? [__(':amount to pay to suppliers within 7 days', ['amount' => money_text($soonSum - $overdue)]), $here->url('suppliers'), 'coins', false] : null,
        $toSettle > 0 ? [trans_choice('{1}1 product of a branch waits for somebody to say which it is|[2,*]:count products of the branches wait for somebody to say which they are', $toSettle), $here->url('matching'), 'zoom-question', false] : null,
        $count ? [__('A count is open since :when', ['when' => local_time($count->created_at, 'j F, H:i')]), $here->url('counts.show', count: $count), 'list-check', false] : null,
    ]));
@endphp

@section('content')
<div class="space-y-6">
    @if ($mine->count() > 1)
        <nav class="no-print flex flex-wrap gap-2 text-sm" aria-label="{{ __('Warehouses') }}">
            @foreach ($mine as $w)<a href="{{ route('body.warehouse.home', $w) }}" @class(['rounded-full px-3 py-1 font-semibold ring-1', 'bg-accent text-white ring-accent' => $w->is($here->warehouse), 'bg-surface text-ink-soft ring-rule-strong hover:bg-surface-sunk' => ! $w->is($here->warehouse)])>{{ $here->owner->shortName($w) }}</a>@endforeach
        </nav>
    @endif

    @if ($steps)
        <section class="{{ $card }}">
            <h2 class="text-[17px] font-bold text-ink">{{ __('The first days') }}</h2>
            <ol class="mt-3 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                @foreach ($steps as $i => $s)
                    <li class="rounded-xl bg-surface-sunk p-4 text-sm">
                        <p class="flex items-center gap-2 font-semibold text-ink"><span @class(['flex h-6 w-6 flex-none items-center justify-center rounded-full text-xs', 'bg-emerald-600 text-white' => $s['done'], 'bg-surface text-ink ring-1 ring-rule-strong' => ! $s['done']])>{{ $s['done'] ? '✓' : $i + 1 }}</span> {{ $s['title'] }}</p>
                        <p class="mt-1 text-ink-soft">{{ $s['text'] }}</p>
                        @if ($s['url'] && ! $s['done'])<a href="{{ $s['url'] }}" class="mt-2 inline-block font-semibold text-accent hover:underline">{{ __('Do it now') }}</a>@endif
                    </li>
                @endforeach
            </ol>
        </section>
    @endif

    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <x-kpi :label="__('Products held')" :value="count_text($held)" icon="package" tone="violet" :href="$here->url('products')" :sub="$low->isEmpty() ? null : trans_choice('{1}1 at or below its alert level|[2,*]:count at or below their alert level', $low->count())" :alert="$low->isNotEmpty()" />
        @if ($value !== null)<x-kpi :label="__('Stock held (at cost)')" :value="money_text($value)" icon="coins" tone="teal" :href="$here->url('products')" />@endif
        <x-kpi :label="__('On the way to the branches')" :value="count_text($road->count())" icon="truck" tone="blue" :href="$here->url('moves', show: 'road')" :sub="$road->isEmpty() ? __('nothing on the road') : $list($road, 'to')" />
        @if ($owed !== null)<x-kpi :label="__('Owed to suppliers')" :value="money_text($owed)" icon="receipt" tone="amber" :href="$here->url('suppliers')" :sub="$overdue > 0 ? __(':amount should have been paid by now', ['amount' => money_text($overdue)]) : null" :alert="$overdue > 0" />@endif
    </div>

    <section class="{{ $card }}">
        <h2 class="flex items-center gap-2 text-[17px] font-bold text-ink">{!! \App\Support\Icon::svg('list-check', 'h-5 w-5 text-ink-soft') !!} {{ __('What waits for you') }}</h2>
        @forelse ($waits as [$text, $url, $icon, $presses])
            <a href="{{ $url }}" class="mt-2 flex items-center gap-3 rounded-lg px-2 py-2 text-sm hover:bg-surface-sunk">
                <span class="{{ $presses ? 'text-amber-700' : 'text-ink-muted' }}">{!! \App\Support\Icon::svg($icon, 'h-5 w-5') !!}</span>
                <span class="min-w-0 flex-1 {{ $presses ? 'font-semibold' : '' }} text-ink">{{ $text }}</span>
                <span class="text-accent">{!! \App\Support\Icon::svg('arrow-right', 'h-4 w-4') !!}</span>
            </a>
        @empty
            <p class="mt-3 text-sm text-ink-muted">{{ __('Nothing waits: everything asked was answered, and everything sent back was received.') }}</p>
        @endforelse
        @foreach ($needs as $n)
            <a href="{{ $here->url('send', to: $n['branch']->uuid) }}" class="mt-2 flex items-center gap-3 rounded-lg px-2 py-2 text-sm hover:bg-surface-sunk">
                <span class="text-ink-muted">{!! \App\Support\Icon::svg('sparkles', 'h-5 w-5') !!}</span>
                <span class="min-w-0 flex-1 text-ink">{{ trans_choice('{1}:branch is running out of 1 product that is held here|[2,*]:branch is running out of :count products that are held here', $n['products'], ['branch' => $here->owner->shortName($n['branch'])]) }}</span>
                <span class="font-semibold text-accent">{{ __('Prepare a delivery') }}</span>
            </a>
        @endforeach
    </section>

    @if ($low->isNotEmpty())
        <section class="{{ $card }}">
            <h2 class="flex items-center gap-2 text-[17px] font-bold text-ink">{!! \App\Support\Icon::svg('alert-triangle', 'h-5 w-5 text-amber-700') !!} {{ __('To buy again') }}</h2>
            <ul class="mt-3 grid gap-x-8 text-sm sm:grid-cols-2">
                @foreach ($low->take(12) as $l)
                    <li class="flex justify-between gap-3 border-b border-rule/60 py-1.5"><a href="{{ $here->url('products.show', product: $l['product']) }}" class="min-w-0 truncate text-ink hover:underline">{{ $l['product']->name }}</a><span class="whitespace-nowrap tabular-nums text-ink-soft">{{ __(':n held, alert at :alert', ['n' => $l['qty'], 'alert' => \App\Services\Warehouse\Num::q($l['product']->alert)]) }}</span></li>
                @endforeach
            </ul>
            @if ($low->count() > 12)<a href="{{ $here->url('products', show: 'low') }}" class="mt-3 inline-block text-sm font-semibold text-accent hover:underline">{{ __('See all :n', ['n' => $low->count()]) }}</a>@endif
        </section>
    @endif

    <section class="{{ $card }}">
        <div class="flex items-center justify-between gap-3">
            <h2 class="flex items-center gap-2 text-[17px] font-bold text-ink">{!! \App\Support\Icon::svg('history', 'h-5 w-5 text-ink-soft') !!} {{ __('What happened last') }}</h2>
            <a href="{{ $here->url('history') }}" class="text-sm font-semibold text-accent hover:underline">{{ __('Everything') }}</a>
        </div>
        @include('body.warehouse.partials.entries', ['entries' => $entries])
    </section>
</div>
@endsection
