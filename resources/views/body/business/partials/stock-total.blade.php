{{--
    All the owner's stock at cost, once: in the branches, in the warehouse, and
    on the road between them, which is in no stock list. Money: finance.view only.

    Expects $value (by institution id), $road (BusinessService::stock) and $service.
--}}
@php
    $inShops = $service->shops()->filter(fn ($s) => array_key_exists($s->id, $value));
    $inWarehouses = $service->warehouses()->filter(fn ($s) => array_key_exists($s->id, $value));
    $held = fn ($places) => $places->sum(fn ($s) => $value[$s->id]);
    $lists = $inShops->count() + $inWarehouses->count();
    $covers = \App\Services\BusinessService::covers($lists, $service->places()->count(), true);
@endphp
@if ($lists > 0)
    <div class="mt-4 flex flex-wrap items-center gap-x-8 gap-y-2 rounded-2xl border border-rule bg-surface px-5 py-3 text-sm" data-stock-total>
        <span class="font-semibold text-ink">{{ __('All your stock, at cost') }}@if ($covers) <span class="font-normal text-ink-muted">{{ $covers }}</span>@endif</span>
        <strong class="tabular-nums">{{ money_text($held($inShops) + $held($inWarehouses) + $road['value']) }}</strong>
        <span>{{ __('In the branches') }} <strong class="tabular-nums">{{ $inShops->isEmpty() ? '—' : money_text($held($inShops)) }}</strong></span>
        <span>{{ trans_choice('{1}In the warehouse|[2,*]In the warehouses', max(1, $service->warehouses()->count())) }} <strong class="tabular-nums">{{ $inWarehouses->isEmpty() ? '—' : money_text($held($inWarehouses)) }}</strong></span>
        <span>{{ __('On the road') }} <strong class="tabular-nums">{{ money_text($road['value']) }}</strong>@if ($road['unknown'] > 0) <span class="text-ink-muted">{{ trans_choice('{1}and 1 product sent without its cost|[2,*]and :count products sent without their cost', $road['unknown'], ['count' => $road['unknown']]) }}</span>@endif</span>
    </div>
@endif
