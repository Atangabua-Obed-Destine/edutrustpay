{{-- $purchases (with lines.product, and supplier when $withSupplier). --}}
@php $looks = ['owed' => 'bg-amber-50 text-amber-800 ring-amber-200', 'part' => 'bg-amber-50 text-amber-800 ring-amber-200', 'paid' => 'bg-emerald-50 text-emerald-800 ring-emerald-200', 'cancelled' => 'bg-slate-100 text-slate-700 ring-slate-200']; @endphp
<div class="mt-3 overflow-x-auto"><table class="min-w-full text-sm">
    <thead><tr class="border-b border-rule text-left text-xs uppercase tracking-wide text-ink-muted">
        <th class="py-2 pr-4 font-semibold">{{ __('Day') }}</th>@if ($withSupplier)<th class="py-2 pr-4 font-semibold">{{ __('Supplier') }}</th>@endif<th class="py-2 pr-4 font-semibold">{{ __('Goods') }}</th>
        @if ($here->costs())<th class="py-2 pr-4 text-right font-semibold">{{ __('Total') }}</th><th class="py-2 pr-4 text-right font-semibold">{{ __('Owed') }}</th>@endif
        <th class="py-2 pr-4 font-semibold">{{ __('State') }}</th>
    </tr></thead>
    <tbody>
    @forelse ($purchases as $p)
        <tr class="border-b border-rule/60 align-top {{ $p->cancelled_at ? 'text-ink-muted' : '' }}">
            <td class="whitespace-nowrap py-2 pr-4"><a href="{{ $here->url('purchases.show', purchase: $p) }}" class="font-semibold text-accent hover:underline">{{ $p->bought_on->translatedFormat('j M Y') }}</a>@if ($p->invoice)<span class="block text-xs text-ink-muted">{{ $p->invoice }}</span>@endif</td>
            @if ($withSupplier)<td class="min-w-28 py-2 pr-4">{{ $p->supplier?->name ?? __('paid on the spot') }}</td>@endif
            <td class="min-w-44 py-2 pr-4">@if ($p->kind === 'before'){{ __('Owed from before') }}@else @foreach ($p->lines->take(3) as $l)<span class="block">{{ \App\Services\Warehouse\Num::q($l->qty) }} × {{ $l->product->name }}</span>@endforeach @if ($p->lines->count() > 3)<span class="text-xs text-ink-muted">{{ __('and :n more', ['n' => $p->lines->count() - 3]) }}</span>@endif @endif</td>
            @if ($here->costs())<td class="whitespace-nowrap py-2 pr-4 text-right tabular-nums">{{ money_text($p->total) }}</td><td class="whitespace-nowrap py-2 pr-4 text-right font-semibold tabular-nums">{{ (float) $p->owed() > 0 ? money_text($p->owed()) : '—' }}</td>@endif
            <td class="py-2 pr-4"><span class="whitespace-nowrap rounded-full px-2 py-0.5 text-xs font-semibold ring-1 {{ $looks[$p->status()] }}">{{ $p->statusWords() }}</span>@if ($p->due_on && ! in_array($p->status(), ['paid', 'cancelled'], true))<span class="block whitespace-nowrap text-xs {{ $p->isOverdue() ? 'font-semibold text-rose-700' : 'text-ink-muted' }}">{{ __('to pay before :day', ['day' => $p->due_on->translatedFormat('j M Y')]) }}</span>@endif</td>
        </tr>
    @empty
        <tr><td colspan="6" class="py-8 text-center text-ink-muted">{{ __('No purchase here.') }}</td></tr>
    @endforelse
    </tbody>
</table></div>
