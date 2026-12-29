{{-- Where a delivery stands, as the warehouse sees it: $m (BranchMove). --}}
@php
    $from = $m->from_institution_id === $here->warehouse->id;
    $short = $m->state === 'received' && $m->shortLines();
    [$word, $look] = match (true) {
        $m->state === 'asked' => [$from ? __('To answer') : __('Asked'), 'bg-amber-50 text-amber-800 ring-amber-200'],
        $m->state === 'sent' => $from ? [__('On the way'), 'bg-sky-50 text-sky-800 ring-sky-200'] : [__('To receive'), 'bg-amber-50 text-amber-800 ring-amber-200'],
        $m->state === 'received' => $short ? [__('Arrived short'), 'bg-rose-50 text-rose-800 ring-rose-200'] : [__('Received'), 'bg-emerald-50 text-emerald-800 ring-emerald-200'],
        $m->state === 'refused' => [__('Refused'), 'bg-slate-100 text-slate-700 ring-slate-200'],
        default => [$from && $m->wasSentBefore() ? __('Taken back') : __('Cancelled'), 'bg-slate-100 text-slate-700 ring-slate-200'],
    };
@endphp
<span class="whitespace-nowrap rounded-full px-2 py-0.5 text-xs font-semibold ring-1 {{ $look }}">{{ $word }}</span>
@if ($m->isOpen() && app(\App\Services\BusinessService::class)->isLate($m))<span class="ml-1 whitespace-nowrap rounded-full bg-rose-50 px-2 py-0.5 text-xs font-semibold text-rose-800 ring-1 ring-rose-200">{{ __('Waiting too long') }}</span>@endif
@if ($m->look_into)<span class="ml-1 whitespace-nowrap rounded-full bg-rose-50 px-2 py-0.5 text-xs font-semibold text-rose-800 ring-1 ring-rose-200">{{ __('To look into') }}</span>@endif
