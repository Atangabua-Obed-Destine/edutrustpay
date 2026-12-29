{{-- Goods asked for and sent between branches, or ordered by the owner: $moves (BranchMove), $service (BusinessService). --}}
@php
    $mayWithdraw = $service->mayOrder(auth()->user());
    $owner = \App\Support\BodyContext::currentBody();
    $mine = $service->owner()?->warehousesFor(auth()->user())->keyBy('id') ?? collect();
    $states = [
        'asked' => [__('Asked'), 'bg-amber-50 text-amber-800 ring-amber-200'],
        'sent' => [__('On the way'), 'bg-sky-50 text-sky-800 ring-sky-200'],
        'received' => [__('Received'), 'bg-emerald-50 text-emerald-800 ring-emerald-200'],
        'refused' => [__('Refused'), 'bg-slate-100 text-slate-700 ring-slate-200'],
        'cancelled' => [__('Cancelled'), 'bg-slate-100 text-slate-700 ring-slate-200'],
    ];
@endphp
@if ($moves->isEmpty())
    <p class="mt-3 text-sm text-ink-muted">{{ __('No goods asked for or sent between branches lately.') }}</p>
@else
    <div class="mt-3 overflow-x-auto">
        <table class="min-w-full text-sm">
            <thead>
                <tr class="border-b border-rule text-left text-xs uppercase tracking-wide text-ink-muted">
                    <th class="py-2 pr-4 font-semibold">{{ __('From') }} → {{ __('To') }}</th>
                    <th class="py-2 pr-4 font-semibold">{{ __('Goods') }}</th>
                    <th class="py-2 pr-4 font-semibold">{{ __('Where it stands') }}</th>
                    <th class="py-2 pr-4 font-semibold">{{ __('Since') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($moves as $m)
                    @php
                        $late = $service->isLate($m);
                        $short = $m->state === 'received' ? $m->shortLines() : [];
                        $lines = collect($m->lines);
                        $less = $m->sentLess();
                        $orderedBy = $m->isOwnersOrder() ? (collect((array) $m->history)->firstWhere('state', 'asked')['by']['name'] ?? null) : null;
                    @endphp
                    <tr class="border-b border-rule/60 align-top">
                        <td class="py-2 pr-4 font-medium text-ink">
                            @if ($w = $mine[$m->from_institution_id] ?? $mine[$m->to_institution_id] ?? null)<a href="{{ route('body.warehouse.moves.show', ['warehouse' => $w, 'move' => $m->uuid]) }}" class="hover:underline">{{ \App\Support\ShopGroup::shortName($m->from, $owner) }} → {{ \App\Support\ShopGroup::shortName($m->to, $owner) }}</a>@else{{ \App\Support\ShopGroup::shortName($m->from, $owner) }} → {{ \App\Support\ShopGroup::shortName($m->to, $owner) }}@endif @if ($m->to_place) <span class="font-normal text-ink-soft">({{ $m->to_place['name'] }})</span>@endif

                            <span class="block text-xs font-normal text-ink-muted">{{ $m->isOwnersOrder() ? ($orderedBy ? __('ordered here by :name', ['name' => $orderedBy]) : __('ordered here')) : ($m->kind === 'ask' ? __(':shop asked for them', ['shop' => \App\Support\ShopGroup::shortName($m->to, $owner)]) : __(':shop sent them', ['shop' => \App\Support\ShopGroup::shortName($m->from, $owner)])) }}</span>
                        </td>
                        <td class="py-2 pr-4">
                            @foreach ($lines->take(3) as $l)
                                <span class="block">{{ \App\Services\BusinessService::q($l['qty']) }} × {{ $l['name'] }}@if (isset($l['received_qty'])) <span class="{{ \App\Services\Warehouse\Lines::missing($l) > 0 ? 'font-semibold text-rose-700' : 'text-ink-muted' }}">· {{ __(':n arrived', ['n' => \App\Services\BusinessService::q($l['received_qty'])]) }}{{ empty($l['came_back']) ? '' : ', '.__(':n came back', ['n' => \App\Services\BusinessService::q($l['came_back'])]) }}</span>@endif</span>
                            @endforeach
                            @if ($lines->count() > 3)<span class="text-xs text-ink-muted">{{ __('and :n more', ['n' => $lines->count() - 3]) }}</span>@endif
                            @foreach (array_slice($less, 0, 3) as $l)
                                <span class="block text-xs font-semibold text-amber-800">{{ $l['sent'] > 0
                                    ? __(':name: :sent sent of :ordered ordered', ['name' => $l['name'], 'sent' => \App\Services\BusinessService::q($l['sent']), 'ordered' => \App\Services\BusinessService::q($l['ordered'])])
                                    : __(':name: none sent of :ordered ordered', ['name' => $l['name'], 'ordered' => \App\Services\BusinessService::q($l['ordered'])]) }}</span>
                            @endforeach
                            @if (count($less) > 3)<span class="block text-xs text-ink-muted">{{ __('and :n more sent short of the order', ['n' => count($less) - 3]) }}</span>@endif
                            @if ($m->note)<span class="block text-xs italic text-ink-muted">“{{ $m->note }}”</span>@endif
                        </td>
                        <td class="py-2 pr-4">
                            <span class="rounded-full px-2 py-0.5 text-xs font-semibold ring-1 {{ $states[$m->state][1] ?? '' }}">{{ $states[$m->state][0] ?? $m->state }}</span>
                            @if ($late)<span class="ml-1 rounded-full bg-rose-50 px-2 py-0.5 text-xs font-semibold text-rose-800 ring-1 ring-rose-200">{{ __('Waiting too long') }}</span>@endif
                            @if ($short)<span class="ml-1 rounded-full bg-rose-50 px-2 py-0.5 text-xs font-semibold text-rose-800 ring-1 ring-rose-200">{{ __('Arrived short') }}</span>@endif
                            @if ($m->leftBeforeWithdrawn())<span class="mt-1 block text-xs text-ink-muted">{{ __('It was withdrawn, but had already left.') }}</span>@endif
                            @if ($mayWithdraw && $m->ownerMayWithdraw())
                                <form method="POST" action="{{ route('body.business.order.withdraw', $m) }}" class="no-print mt-1"
                                      data-confirm="{{ __('Withdraw this order? If the goods have already left, they stay on their way.') }}" data-confirm-ok="{{ __('Withdraw') }}">
                                    @csrf
                                    <button type="submit" class="text-xs font-semibold text-accent hover:underline">{{ __('Withdraw the order') }}</button>
                                </form>
                            @endif
                        </td>
                        <td class="min-w-[7rem] py-2 pr-4 text-ink-soft">{{ $m->updated_at?->setTimezone('Africa/Douala')->translatedFormat('D j M, H:i') }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif
