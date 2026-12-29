{{--
    One warehouse, from BusinessService::warehouseCards(): $w. An amount is null
    for somebody who does not see the money, and is then not mentioned. $open:
    may the reader open its pages?
--}}
@php
    $seesMoney = auth()->user()->can('finance.view');
    // "at least", where some lines came without what they cost.
    $amount = fn (float $v, int $unknown) => $unknown > 0 ? ($v > 0 ? __('at least :amount', ['amount' => money_text($v)]) : __('value not known')) : money_text($v);
@endphp
<article class="rounded-2xl border border-rule bg-surface p-5 shadow-[0_1px_2px_rgba(16,24,40,.05)]" data-warehouse="{{ $w['name'] }}">
    <header class="flex flex-wrap items-start justify-between gap-2">
        <h3 class="min-w-0 truncate text-lg font-bold text-ink">@if ($open)<a href="{{ route('body.warehouse.home', $w['shop']) }}" class="hover:underline">{{ $w['name'] }}</a>@else{{ $w['name'] }}@endif</h3>
        <span class="inline-flex items-center gap-1.5 rounded-full bg-surface-sunk px-2.5 py-1 text-xs font-semibold text-ink-soft ring-1 ring-rule">{{ __('kept in this console') }}</span>
    </header>
    <dl class="mt-4 grid grid-cols-2 gap-x-6 gap-y-3 text-sm sm:grid-cols-3">
        <div><dt class="text-xs text-ink-muted">{{ $seesMoney ? __('Stock held (at cost)') : __('Products held') }}</dt>
            <dd class="font-semibold tabular-nums">@if ($seesMoney){{ money_text($w['value']) }}<span class="block text-xs font-normal text-ink-muted">{{ trans_choice('{0}no product|{1}1 product|[2,*]:count products', $w['products'], ['count' => count_text($w['products'])]) }}</span>@else{{ count_text($w['products']) }}@endif</dd></div>
        <div><dt class="text-xs text-ink-muted">{{ __('Waiting for its people') }}</dt>
            <dd class="font-semibold tabular-nums">{{ trans_choice('{0}nothing asked|{1}1 request or order|[2,*]:count requests and orders', $w['to_answer'], ['count' => $w['to_answer']]) }}@if ($w['to_receive'] > 0)<span class="block text-xs font-normal text-ink-muted">{{ trans_choice('{1}1 return to receive|[2,*]:count returns to receive', $w['to_receive'], ['count' => $w['to_receive']]) }}</span>@endif</dd></div>
        <div><dt class="text-xs text-ink-muted">{{ __('Sent, not yet received') }}</dt>
            <dd class="font-semibold tabular-nums">{{ trans_choice('{0}nothing|{1}1 load|[2,*]:count loads', $w['road'], ['count' => $w['road']]) }}@if ($seesMoney && $w['road'] > 0)<span class="block text-xs font-normal text-ink-muted">{{ $amount($w['road_value'], $w['road_unknown']) }}</span>@endif</dd></div>
        <div><dt class="text-xs text-ink-muted">{{ __('Arrived short, 30 days') }}</dt>
            <dd class="font-semibold tabular-nums {{ $w['lost'] > 0 ? 'text-rose-700' : '' }}">{{ trans_choice('{0}nothing|{1}1 load|[2,*]:count loads', $w['lost'], ['count' => $w['lost']]) }}@if ($w['lost'] > 0)<span class="block text-xs font-normal">{{ implode(', ', array_slice($w['lost_goods'], 0, 3)) }}@if (count($w['lost_goods']) > 3) {{ __('and :n more', ['n' => count($w['lost_goods']) - 3]) }}@endif{{ $seesMoney ? ' · '.$amount($w['lost_value'], $w['lost_unknown']) : '' }}</span>@endif</dd></div>
        @if ($seesMoney)
            <div><dt class="text-xs text-ink-muted">{{ __('Owed to suppliers') }}</dt>
                <dd class="font-semibold tabular-nums">{{ money_text($w['owed']) }}@if ($w['overdue'] > 0)<span class="block text-xs font-normal text-rose-700">{{ __(':amount should have been paid by now', ['amount' => money_text($w['overdue'])]) }}</span>@endif</dd></div>
        @endif
    </dl>
</article>
