{{-- What changed the stock: $entries (WarehouseEntry with product, move, purchaseLine.purchase, stockCount); $product: false leaves the product out. --}}
@php
    $kinds = \App\Models\WarehouseEntry::kinds();
    $reasons = \App\Models\WarehouseEntry::reasons();
    $costs = $here->costs();
    $q = fn ($v) => \App\Services\Warehouse\Num::q($v);
    $withProduct = $product ?? true;
@endphp
<div class="mt-3 overflow-x-auto">
    <table class="min-w-full text-sm">
        <thead><tr class="border-b border-rule text-left text-xs uppercase tracking-wide text-ink-muted">
            <th class="py-2 pr-4 font-semibold">{{ __('When') }}</th>
            @if ($withProduct)<th class="py-2 pr-4 font-semibold">{{ __('Product') }}</th>@endif
            <th class="py-2 pr-4 font-semibold">{{ __('What') }}</th>
            <th class="py-2 pr-4 text-right font-semibold">{{ __('Quantity') }}</th>
            <th class="py-2 pr-4 text-right font-semibold">{{ __('Held after') }}</th>
            @if ($costs)<th class="py-2 pr-4 text-right font-semibold">{{ __('Value') }}</th>@endif
            <th class="py-2 pr-4 font-semibold">{{ __('By') }}</th>
        </tr></thead>
        <tbody>
        @forelse ($entries as $e)
            @php
                $p = $e->purchaseLine?->purchase;
                $url = match (true) {
                    $e->move !== null => $here->url('moves.show', move: $e->move),
                    $p !== null && ($here->may('purchase') || $costs) => $here->url('purchases.show', purchase: $p),
                    $e->stockCount !== null => $here->url('counts.show', count: $e->stockCount),
                    default => null,
                };
                $about = $e->move ? $here->owner->shortName($e->move->from_institution_id === $here->warehouse->id ? $e->move->to : $e->move->from) : null;
                $text = $kinds[$e->kind].($about ? ' · '.$about : '').($e->reason ? ' · '.($reasons[$e->reason] ?? $e->reason) : '');
            @endphp
            <tr class="border-b border-rule/60 align-top">
                <td class="whitespace-nowrap py-2 pr-4 text-ink-soft">{{ local_time($e->created_at, 'j M Y, H:i') }}@if ($e->happened_on && ! $e->happened_on->isSameDay($e->created_at->copy()->setTimezone('Africa/Douala')))<span class="block text-xs text-ink-muted">{{ __('for :day', ['day' => $e->happened_on->translatedFormat('j M Y')]) }}</span>@endif</td>
                @if ($withProduct)<td class="min-w-36 py-2 pr-4"><a href="{{ $here->url('products.show', product: $e->product) }}" class="font-medium text-ink hover:underline">{{ $e->product->name }}</a><span class="block text-xs text-ink-muted">{{ $e->product->sku }}</span></td>@endif
                <td class="min-w-28 py-2 pr-4">@if ($url)<a href="{{ $url }}" class="text-accent hover:underline">{{ $text }}</a>@else{{ $text }}@endif @if ($e->note)<span class="block text-xs italic text-ink-muted">“{{ $e->note }}”</span>@endif</td>
                <td class="py-2 pr-4 text-right font-semibold tabular-nums {{ (float) $e->qty < 0 ? 'text-rose-700' : ((float) $e->qty > 0 ? 'text-emerald-700' : 'text-ink-muted') }}">{{ (float) $e->qty > 0 ? '+' : '' }}{{ $q($e->qty) }}</td>
                <td class="py-2 pr-4 text-right tabular-nums">{{ $q($e->qty_after) }}</td>
                @if ($costs)<td class="whitespace-nowrap py-2 pr-4 text-right tabular-nums">{{ (float) $e->value > 0 ? '+' : '' }}{{ money_text($e->value) }}</td>@endif
                <td class="py-2 pr-4 text-ink-soft">{{ $e->user_name ?? '—' }}</td>
            </tr>
        @empty
            <tr><td colspan="7" class="py-6 text-center text-ink-muted">{{ $none ?? __('Nothing has come in or gone out yet.') }}</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
