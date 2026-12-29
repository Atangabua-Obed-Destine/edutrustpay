@extends('layouts.console')

@section('title', __('Send goods to a branch'))
@section('subtitle', __('Give the order here; the place that holds the goods sends them'))

{{--
    The owner orders goods to be sent from the warehouse, or from a branch, to a
    branch (contract 1.12). The products are those of the sender's last stock
    list, or of the warehouse's books, less what it has already promised. The list may hold thousands, so it
    is searched in the page, and only the lines chosen are sent.
--}}

@section('content')
@php $card = 'rounded-2xl border border-rule bg-surface p-5'; @endphp

<x-breadcrumb :items="[__('Goods between branches') => route('body.business.moves'), __('Send goods') => null]" />

@if (! $from)
    <div class="{{ $card }} max-w-3xl text-sm text-ink-soft">
        {{ __('No stock list has come in yet, so what each place holds is not known. As soon as one has, goods can be ordered here.') }}
    </div>
@else
<form method="POST" action="{{ route('body.business.order.store') }}" class="max-w-4xl space-y-6" id="etp-order">
    @csrf
    <input type="hidden" name="id" value="{{ $id }}">

    <section class="{{ $card }}">
        <div class="grid gap-4 sm:grid-cols-2">
            <x-field name="from" :label="__('From')" required
                     :hint="$from->isWarehouse() ? __('What it holds now, less what others asked for.') : __('Its stock list of :when.', ['when' => \Carbon\Carbon::parse($list->generated_at)->setTimezone('Africa/Douala')->translatedFormat('j F, H:i')])">
                <select name="from" id="from" data-reload="{{ route('body.business.order') }}"
                        class="w-full rounded border {{ $errors->has('from') ? 'border-rose-400' : 'border-rule-strong' }} bg-surface px-3 py-2 text-sm text-ink focus:border-accent focus:outline-none focus:ring-1 focus:ring-accent">
                    @foreach ($senders as $p)
                        <option value="{{ $p->uuid }}" @selected($p->is($from))>{{ $names[$p->uuid] }}@if ($p->isWarehouse()) ({{ __('warehouse') }})@endif</option>
                    @endforeach
                </select>
            </x-field>
            <x-field name="to" :label="__('To')" required>
                <select name="to" id="to"
                        class="w-full rounded border {{ $errors->has('to') ? 'border-rose-400' : 'border-rule-strong' }} bg-surface px-3 py-2 text-sm text-ink focus:border-accent focus:outline-none focus:ring-1 focus:ring-accent">
                    @unless ($to)<option value="">{{ __('— choose a branch —') }}</option>@endunless
                    @foreach ($receivers as $p)
                        <option value="{{ $p->uuid }}" @selected($to && $p->is($to))>{{ $names[$p->uuid] }}</option>
                    @endforeach
                </select>
            </x-field>
        </div>
    </section>

    <section class="{{ $card }}">
        <h2 class="flex items-center gap-2 text-[17px] font-bold text-ink">{!! \App\Support\Icon::svg('package', 'h-5 w-5 text-ink-soft') !!} {{ __('Which goods') }}</h2>

        @if ($errors->has('lines') || $errors->has('lines.*'))
            <ul class="mt-3 space-y-1 rounded border border-rose-300 bg-rose-50 px-4 py-3 text-sm text-rose-900" role="alert">
                @foreach (collect($errors->get('lines'))->concat(collect($errors->get('lines.*'))->flatten())->unique() as $message)
                    <li>{{ $message }}</li>
                @endforeach
            </ul>
        @endif
        <noscript><p class="mt-3 text-sm text-rose-700">{{ __('Choosing the goods needs JavaScript, which is switched off in this browser.') }}</p></noscript>

        <div id="etp-suggest" class="mt-3 hidden flex-wrap items-center gap-3 rounded-xl bg-surface-sunk px-4 py-3 text-sm">
            <p class="min-w-0 flex-1 text-ink-soft" data-words></p>
            <button type="button" class="rounded-lg bg-accent px-3 py-1.5 font-semibold text-white">{{ __('Add them') }}</button>
        </div>

        <ul id="etp-lines" class="mt-3 divide-y divide-rule"></ul>
        <p id="etp-none" class="mt-3 text-sm text-ink-muted">{{ __('Nothing chosen yet. Find a product below and click it.') }}</p>

        <div class="mt-4 border-t border-rule pt-4">
            <label for="etp-find" class="block text-sm font-medium text-ink-soft">{{ __('Find a product') }}</label>
            <input type="search" id="etp-find" autocomplete="off" placeholder="{{ __('Name, code or category') }}"
                   class="mt-1 w-full rounded border border-rule-strong bg-surface px-3 py-2 text-sm text-ink focus:border-accent focus:outline-none focus:ring-1 focus:ring-accent">
            <ul id="etp-found" class="mt-2 divide-y divide-rule" aria-live="polite"></ul>
        </div>
    </section>

    <section class="{{ $card }}">
        <x-field name="note" :label="__('A word to those who send them')" :hint="__('Optional. For example: before Saturday, please.')">
            <x-input name="note" :maxlength="\EdutrustPay\Contract\Move::NOTE_MAX" />
        </x-field>
    </section>

    <div class="flex flex-wrap items-center gap-3">
        <button type="submit" class="rounded bg-accent px-4 py-2 text-sm font-semibold text-white hover:opacity-90">{{ __('Give the order') }}</button>
        <a href="{{ route('body.business.moves') }}" class="text-sm text-ink-muted hover:underline">{{ __('Cancel') }}</a>
        <p class="w-full text-xs text-ink-muted sm:w-auto sm:flex-1">{{ $from->isWarehouse() ? __('Nothing leaves by itself: the people of the warehouse read the order in this console, send what they can, or refuse it. The stock changes only then.') : __('Nothing leaves by itself: the staff there read the order in their own system, send what they can, or refuse it. The stock changes only then.') }}</p>
    </div>
</form>

<script type="application/json" id="etp-order-data">{!! json_encode([
    'goods' => $goods,
    'suggested' => (object) $suggested,
    'lines' => $lines,
    'names' => (object) $names,
    'from' => $names[$from->uuid],
    'max' => \EdutrustPay\Contract\Move::MAX_LINES,
    'words' => [
        'free' => __(':n not promised'),
        'at' => __(':to has :held, sold :sold in 30 days'),
        'coming' => __(':n on the way'),
        'unlisted' => __('not in the stock list of :to'),
        'qty' => __('How many of :name'),
        'remove' => __('Take out :name'),
        'over' => __('More than :from has free (:n)'),
        'gone' => $from->isWarehouse() ? __(':from has none of it free') : __('Not in the stock list of :from, or none is free'),
        'none' => __('No product of :from matches.'),
        'empty' => __(':from has nothing that is not already promised.'),
        'more' => __('and :n more: write a little more of the name'),
        'suggest_one' => __('1 product is advised for :to, from what it sells and has left.'),
        'suggest' => __(':n products are advised for :to, from what it sells and has left.'),
        'full' => __('At most :max products in one order.'),
    ],
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) !!}</script>
@endif
@endsection

@push('scripts')
<script>
(() => {
    const holder = document.getElementById('etp-order-data');
    if (! holder) { return; }
    const { goods, suggested, lines, names, from, max, words } = JSON.parse(holder.textContent);
    const $ = (id) => document.getElementById(id);
    const to = $('to'), find = $('etp-find'), found = $('etp-found'), list = $('etp-lines'), none = $('etp-none'), suggest = $('etp-suggest');
    const say = (text, values) => Object.entries(values).reduce((t, [k, v]) => t.split(':' + k).join(v), text);
    const key = (sku) => sku.toLowerCase();
    const bySku = new Map(goods.map((g) => [key(g.sku), g]));
    const plain = (t) => t.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
    goods.forEach((g) => { g.text = plain(g.name + ' ' + g.sku + ' ' + g.category); });
    // What is chosen: code (small letters) => {sku, qty}, in the order it was chosen.
    const chosen = new Map();
    const number = (t) => { const v = String(t).replace(/[\s\u00a0\u202f]/g, '').replace(',', '.'); return /^\d+(\.\d+)?$/.test(v) ? Number(v) : NaN; };
    const el = (tag, cls, text) => { const e = document.createElement(tag); if (cls) { e.className = cls; } if (text !== undefined) { e.textContent = text; } return e; };

    /** "12 not promised · Douala has 2, sold 4 in 30 days · 3 on the way" */
    const stands = (g) => {
        const out = [say(words.free, { n: g.free })];
        const name = names[to.value];
        if (name) {
            const at = g.at[to.value];
            out.push(at ? say(words.at, { held: at[0], sold: at[1], to: name }) : say(words.unlisted, { to: name }));
            if (at && Number(at[2]) > 0) { out.push(say(words.coming, { n: at[2] })); }
        }
        return out.join(' · ');
    };

    const drawLines = () => {
        list.replaceChildren();
        let i = 0;
        chosen.forEach((line, k) => {
            const g = bySku.get(k);
            const li = el('li', 'flex flex-wrap items-center gap-3 py-3');
            const what = el('div', 'min-w-0 flex-1 text-sm');
            what.append(el('p', 'font-medium text-ink', g ? g.name : line.sku));
            const sub = el('p', 'text-xs text-ink-muted', g ? stands(g) : '');
            const warn = el('p', 'text-xs font-semibold text-rose-700');
            what.append(sub, warn);
            const sku = el('input'); sku.type = 'hidden'; sku.name = `lines[${i}][sku]`; sku.value = line.sku;
            const qty = el('input', 'w-24 rounded border border-rule-strong bg-surface px-3 py-2 text-right text-sm tabular-nums text-ink focus:border-accent focus:outline-none focus:ring-1 focus:ring-accent');
            qty.type = 'text'; qty.inputMode = 'decimal'; qty.name = `lines[${i}][qty]`; qty.value = line.qty; qty.maxLength = 20; qty.autocomplete = 'off';
            qty.setAttribute('aria-label', say(words.qty, { name: g ? g.name : line.sku }));
            const check = () => {
                line.qty = qty.value;
                warn.textContent = ! g ? say(words.gone, { from }) : (number(qty.value) > Number(g.free) ? say(words.over, { n: g.free, from }) : '');
            };
            qty.addEventListener('input', check);
            // Enter in a quantity goes back to the search, it does not give the order half made.
            qty.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); find.focus(); } });
            const out = el('button', 'rounded px-2 py-1 text-lg leading-none text-ink-muted hover:text-rose-700', '×');
            out.type = 'button'; out.setAttribute('aria-label', say(words.remove, { name: g ? g.name : line.sku }));
            out.addEventListener('click', () => { chosen.delete(k); draw(); find.focus(); });
            li.append(what, sku, qty, out);
            list.append(li);
            check();
            i++;
        });
        none.classList.toggle('hidden', chosen.size > 0);
    };

    const add = (sku, qty) => {
        const k = key(sku);
        if (chosen.has(k) || chosen.size >= max) { return; }
        chosen.set(k, { sku: bySku.get(k)?.sku ?? sku, qty });
    };

    const drawFound = () => {
        const asked = plain(find.value).split(/\s+/).filter(Boolean);
        const sold = (g) => Number(g.at[to.value]?.[1] ?? 0);
        let hits = goods.filter((g) => ! chosen.has(key(g.sku)) && asked.every((w) => g.text.includes(w)));
        // What the branch sells most comes first.
        hits = hits.map((g, i) => [g, i]).sort((a, b) => sold(b[0]) - sold(a[0]) || a[1] - b[1]).map(([g]) => g);
        found.replaceChildren();
        if (chosen.size >= max) { found.append(el('li', 'py-2 text-sm text-ink-muted', say(words.full, { max }))); return; }
        hits.slice(0, 8).forEach((g) => {
            const li = el('li');
            const b = el('button', 'flex w-full items-center gap-3 rounded px-2 py-2 text-left text-sm hover:bg-surface-sunk');
            b.type = 'button';
            const what = el('span', 'min-w-0 flex-1');
            what.append(el('span', 'block font-medium text-ink', g.name), el('span', 'block text-xs text-ink-muted', g.sku + ' · ' + stands(g)));
            b.append(what, el('span', 'shrink-0 text-lg font-semibold leading-none text-accent', '+'));
            b.addEventListener('click', () => {
                add(g.sku, '1');
                draw();
                const last = list.querySelector('li:last-child input[type=text]');
                last?.focus(); last?.select();
            });
            li.append(b);
            found.append(li);
        });
        if (! hits.length) { found.append(el('li', 'py-2 text-sm text-ink-muted', say(goods.length ? words.none : words.empty, { from }))); }
        if (hits.length > 8 && asked.length) { found.append(el('li', 'px-2 py-2 text-xs text-ink-muted', say(words.more, { n: hits.length - 8 }))); }
    };

    const drawSuggest = () => {
        const left = (suggested[to.value] ?? []).filter((l) => ! chosen.has(key(l.sku)) && bySku.has(key(l.sku)));
        suggest.classList.toggle('hidden', ! left.length);
        suggest.classList.toggle('flex', left.length > 0);
        suggest.querySelector('[data-words]').textContent = left.length ? say(left.length === 1 ? words.suggest_one : words.suggest, { n: left.length, to: names[to.value] }) : '';
        suggest.querySelector('button').onclick = () => { left.forEach((l) => add(l.sku, l.qty)); draw(); };
    };

    const draw = () => { drawLines(); drawFound(); drawSuggest(); };

    find.addEventListener('input', drawFound);
    find.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); found.querySelector('button')?.click(); } });
    to.addEventListener('change', draw);
    // Another sender holds other goods: the page is read again for it.
    $('from').addEventListener('change', (e) => {
        const url = new URL(e.target.dataset.reload, location.href);
        url.searchParams.set('from', e.target.value);
        if (to.value && to.value !== e.target.value) { url.searchParams.set('to', to.value); }
        location.href = url;
    });
    lines.forEach((l) => add(l.sku, l.qty || '1'));
    draw();
})();
</script>
@endpush
