@extends('layouts.console')

@section('title', __('Counting :warehouse', ['warehouse' => $here->name()]))
@section('subtitle', implode(' · ', array_filter([__('Started by :name on :when', ['name' => $count->opened_by_name, 'when' => local_time($count->created_at)]), $count->note])))
@section('header-actions')<x-print-button />@endsection

@php
    $card = 'rounded-2xl border border-rule bg-surface p-5';
    $q = fn ($v) => \App\Services\Warehouse\Num::q($v);
    $by = $result->groupBy('state');
    $states = ['differs' => __('Not what the books say'), 'again' => __('To count again: goods moved, or the numbers cannot be compared'), 'same' => __('As the books say')];
@endphp
@section('content')
<x-breadcrumb :items="[__('Counting') => $here->url('counts'), __('The open count') => null]" />
<div class="space-y-6">
    @if ($errors->any())<div class="rounded border border-rose-300 bg-rose-50 px-4 py-3 text-sm text-rose-900" role="alert">@foreach ($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
    <section class="{{ $card }}" data-count="{{ $here->url('counts.say', count: $count) }}">
        <h2 class="text-[17px] font-bold text-ink">{{ __('What is there') }}</h2>
        <p class="mt-1 text-sm text-ink-soft">{{ __('Write how many you find. Each number is saved by itself. Write 0 when there is none; what stays empty was not counted. When several people count the same product in different places, their numbers are added.') }}</p>
        <div class="no-print mt-3 flex flex-wrap items-center gap-4 text-sm"><input type="search" data-find placeholder="{{ __('Name, code or category') }}" aria-label="{{ __('Find a product') }}" class="w-64 rounded border border-rule-strong bg-surface px-3 py-2"><label class="flex items-center gap-2"><input type="checkbox" data-left> {{ __('Only what nobody has counted') }}</label></div>
        <ul class="mt-3 divide-y divide-rule/60 text-sm">
            @foreach ($rows as $r)
                <li class="flex items-center gap-3 py-2" data-row data-others="{{ $r['others'] === '' ? '' : 1 }}">
                    <span class="min-w-0 flex-1"><span class="font-medium text-ink">{{ $r['product']->name }}</span><span class="block text-xs text-ink-muted">{{ implode(' · ', array_filter([$r['product']->sku, $r['product']->category, $r['product']->unit, $r['held'] ? null : __('none expected')])) }}</span>@if ($r['others'] !== '')<span class="block text-xs text-ink-soft">{{ __('Counted by others') }}: {{ $r['others'] }}</span>@endif</span>
                    <span data-said class="text-xs text-ink-muted" aria-live="polite"></span>
                    <input type="text" inputmode="decimal" maxlength="20" autocomplete="off" value="{{ $r['mine'] }}" data-product="{{ $r['product']->uuid }}" @disabled(! $mayCount) aria-label="{{ __('How many :name', ['name' => $r['product']->name]) }}" class="w-24 rounded border border-rule-strong bg-surface px-3 py-2 text-right tabular-nums">
                </li>
            @endforeach
        </ul>
    </section>

    <section class="{{ $card }}" id="result">
        <div class="flex flex-wrap items-center justify-between gap-3"><h2 class="text-[17px] font-bold text-ink">{{ __('What it gives so far') }}</h2><a href="{{ $here->url('counts.show', count: $count) }}#result" class="no-print text-sm font-semibold text-accent hover:underline">{{ __('Work it out again') }}</a></div>
        @if ($result->isEmpty())<p class="mt-3 text-sm text-ink-muted">{{ __('Nothing counted yet.') }}</p>@endif
        @foreach ($states as $state => $word)
            @continue (! isset($by[$state]))
            <details class="mt-3" @if ($state !== 'same') open @endif><summary class="cursor-pointer text-sm font-semibold text-ink">{{ $word }} ({{ $by[$state]->count() }})</summary>
                <ul class="mt-1 divide-y divide-rule/60 text-sm">
                    @foreach ($by[$state] as $x)
                        <li class="flex flex-wrap items-center gap-x-5 gap-y-1 py-2"><span class="min-w-0 flex-1 basis-48"><span class="font-medium text-ink">{{ $x['product']->name }}</span><span class="block text-xs text-ink-muted">{{ collect($x['people'])->map(fn ($p) => $p['name'].': '.$p['qty'])->implode(', ') }}</span></span>
                            <span class="tabular-nums">{{ __(':counted counted, :books in the books', ['counted' => $q($x['counted']), 'books' => $q($x['books'])]) }}</span>
                            @if ($state === 'differs')<strong class="tabular-nums {{ $x['difference']->isNegative() ? 'text-rose-700' : 'text-emerald-700' }}">{{ $x['difference']->isNegative() ? '' : '+' }}{{ $q($x['difference']) }}</strong>@endif
                            @if ($x['needs_cost'] && $mayCount)<label class="no-print text-xs text-ink-muted">{{ __('What one costs (FCFA)') }} <input name="costs[{{ $x['product']->id }}]" form="etp-close" value="{{ old('costs.'.$x['product']->id) }}" inputmode="decimal" maxlength="20" class="w-28 rounded border border-rule-strong bg-surface px-2 py-1 text-right text-sm"></label>@endif
                            @if ($mayCount && $state !== 'same')<form method="POST" action="{{ $here->url('counts.again', count: $count) }}" class="no-print">@csrf <input type="hidden" name="product" value="{{ $x['product']->uuid }}"><button class="text-xs font-semibold text-accent hover:underline">{{ __('Count it again') }}</button></form>@endif
                        </li>
                    @endforeach
                </ul>
            </details>
        @endforeach
        @if ($missing->isNotEmpty())
            <details class="mt-3"><summary class="cursor-pointer text-sm font-semibold text-amber-800">{{ trans_choice('{1}1 product the books know was not counted. It stays as it is.|[2,*]:count products the books know were not counted. They stay as they are.', $missing->count()) }}</summary><p class="mt-1 text-sm text-ink-soft">{{ $missing->map(fn ($s) => $s->product->name)->implode(', ') }}</p></details>
        @endif
        @if ($mayCount)
            <div class="no-print mt-5 flex flex-wrap items-center gap-4">
                @if ($result->isNotEmpty())<form method="POST" id="etp-close" action="{{ $here->url('counts.close', count: $count) }}" data-confirm="{{ __('Close the count? The books are put right by what was counted. What was not counted stays as it is.') }}" data-confirm-ok="{{ __('Close it') }}">@csrf <button class="rounded bg-accent px-4 py-2 text-sm font-semibold text-white">{{ __('Close the count') }}</button></form>
                @else<form method="POST" action="{{ $here->url('counts.drop', count: $count) }}">@csrf <button class="text-sm font-semibold text-rose-700 hover:underline">{{ __('Started by mistake: take it away') }}</button></form>@endif
            </div>
        @endif
    </section>
</div>
@endsection

@push('scripts')
<script>
(() => {
    const root = document.querySelector('[data-count]');
    const words = {!! json_encode(['saving' => __('saving…'), 'saved' => __('saved'), 'taken' => __('taken away'), 'lost' => __('NOT saved: no connection. It is tried again.'), 'out' => __('NOT saved: sign in again in another tab.')], JSON_HEX_TAG | JSON_UNESCAPED_UNICODE) !!};
    const rows = [...root.querySelectorAll('[data-row]')];
    const plain = (t) => t.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
    const waiting = new Map();
    const state = new WeakMap();
    // One number after the other for each product, so that the last one typed is the one that stays.
    const send = async (box) => {
        const s = state.get(box) ?? { saved: box.defaultValue, busy: false };
        state.set(box, s);
        if (s.busy || s.saved === box.value) { return; }
        const said = box.closest('[data-row]').querySelector('[data-said]');
        const typed = box.value;
        s.busy = true;
        said.className = 'text-xs text-ink-muted'; said.textContent = words.saving;
        let again = false;
        try {
            const r = await fetch(root.dataset.count, { method: 'PUT', body: JSON.stringify({ product: box.dataset.product, qty: typed }), headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content } });
            const answer = await r.json().catch(() => ({}));
            if (r.ok) { s.saved = typed; waiting.delete(box); said.textContent = typed.trim() === '' ? words.taken : words.saved; again = box.value !== typed; } else {
                said.className = 'text-xs font-semibold text-rose-700';
                said.textContent = answer.errors ? Object.values(answer.errors).flat().join(' ') : ([401, 419].includes(r.status) ? words.out : answer.message || words.lost);
                r.status === 422 ? waiting.delete(box) : waiting.set(box, 1);
            }
        } catch (e) {
            said.className = 'text-xs font-semibold text-rose-700'; said.textContent = words.lost; waiting.set(box, 1);
        } finally { s.busy = false; }
        if (again) { send(box); }
    };
    let wait = new WeakMap();
    root.addEventListener('input', (e) => { const b = e.target; if (b.dataset.product) { clearTimeout(wait.get(b)); waiting.set(b, 1); wait.set(b, setTimeout(() => send(b), 900)); } });
    root.addEventListener('change', (e) => { if (e.target.dataset.product) { clearTimeout(wait.get(e.target)); send(e.target); } });
    root.addEventListener('keydown', (e) => {
        if (e.key !== 'Enter' || ! e.target.dataset.product) { return; }
        const all = rows.filter((r) => ! r.hidden).map((r) => r.querySelector('[data-product]'));
        all[all.indexOf(e.target) + 1]?.focus();
    });
    setInterval(() => [...waiting.keys()].forEach(send), 8000);
    window.addEventListener('beforeunload', (e) => { if (waiting.size) { e.preventDefault(); } });
    const find = root.querySelector('[data-find]'), left = root.querySelector('[data-left]');
    const show = () => { const typed = plain(find.value).split(/\s+/).filter(Boolean); rows.forEach((r) => { r.hidden = ! typed.every((w) => plain(r.textContent).includes(w)) || (left.checked && (r.dataset.others !== '' || r.querySelector('[data-product]').value !== '')); r.classList.toggle('hidden', r.hidden); r.classList.toggle('flex', ! r.hidden); }); };
    find.addEventListener('input', show); left.addEventListener('change', show);
})();
</script>
@endpush
