{{-- Goods asked for and sent between branches: $moves (BranchMove), $service (BusinessService). --}}
@php
    $owner = \App\Support\BodyContext::currentBody();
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
                    @endphp
                    <tr class="border-b border-rule/60 align-top">
                        <td class="py-2 pr-4 font-medium text-ink">
                            {{ \App\Support\ShopGroup::shortName($m->from, $owner) }} → {{ \App\Support\ShopGroup::shortName($m->to, $owner) }}
                            <span class="block text-xs font-normal text-ink-muted">{{ $m->kind === 'ask' ? __(':shop asked for them', ['shop' => \App\Support\ShopGroup::shortName($m->to, $owner)]) : __(':shop sent them', ['shop' => \App\Support\ShopGroup::shortName($m->from, $owner)]) }}</span>
                        </td>
                        <td class="py-2 pr-4">
                            @foreach ($lines->take(3) as $l)
                                <span class="block">{{ \App\Services\BusinessService::q($l['qty']) }} × {{ $l['name'] }}@if (isset($l['received_qty'])) <span class="{{ (float) $l['received_qty'] < (float) $l['qty'] ? 'font-semibold text-rose-700' : 'text-ink-muted' }}">· {{ __(':n arrived', ['n' => $l['received_qty']]) }}</span>@endif</span>
                            @endforeach
                            @if ($lines->count() > 3)<span class="text-xs text-ink-muted">{{ __('and :n more', ['n' => $lines->count() - 3]) }}</span>@endif
                            @if ($m->note)<span class="block text-xs italic text-ink-muted">“{{ $m->note }}”</span>@endif
                        </td>
                        <td class="py-2 pr-4">
                            <span class="rounded-full px-2 py-0.5 text-xs font-semibold ring-1 {{ $states[$m->state][1] ?? '' }}">{{ $states[$m->state][0] ?? $m->state }}</span>
                            @if ($late)<span class="ml-1 rounded-full bg-rose-50 px-2 py-0.5 text-xs font-semibold text-rose-800 ring-1 ring-rose-200">{{ __('Waiting too long') }}</span>@endif
                            @if ($short)<span class="ml-1 rounded-full bg-rose-50 px-2 py-0.5 text-xs font-semibold text-rose-800 ring-1 ring-rose-200">{{ __('Arrived short') }}</span>@endif
                        </td>
                        <td class="whitespace-nowrap py-2 pr-4 text-ink-soft">{{ $m->updated_at?->setTimezone('Africa/Douala')->translatedFormat('D j M, H:i') }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif
