{{-- From an advice to move goods straight to the order, filled in: $a (an advice of BusinessService::stock) and $service. --}}
@if ($a['kind'] === 'move' && $service->mayOrder(auth()->user()))
    @php
        $places = $service->places()->pluck('uuid', 'id');
    @endphp
    <a href="{{ route('body.business.order', ['from' => $places[$a['from']], 'to' => $places[$a['to']], 'sku' => $a['sku'], 'qty' => \App\Services\BusinessService::q($a['qty'])]) }}" class="no-print whitespace-nowrap font-semibold text-accent hover:underline">{{ __('Order it') }}</a>
@endif
