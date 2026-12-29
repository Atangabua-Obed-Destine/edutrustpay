/**
 * The goods of a warehouse form (a purchase, a delivery, the first stock, a
 * loss): products are found by typing a few letters or scanning a code, each
 * chosen one is a line with its boxes, and the lines go to the server as one
 * field, `lines`, with their number in `count`. One field, because a server
 * cuts a form of many boxes at a thousand and says nothing.
 *
 * What is typed is kept in this browser until the server has it: a lost
 * connection, a closed tab or an expired sign-in costs nothing. The draft is
 * kept under the person and the form, and thrown away when the server confirms
 * (a <meta name="etp-saved"> with the form's number) and on signing out.
 *
 * Markup and settings: resources/views/components/goods.blade.php.
 */

const DRAFT = 'etp-draft:';
const KEEP_DAYS = 14;
const store = {
    get(k) { try { return JSON.parse(localStorage.getItem(k) || 'null'); } catch (e) { return null; } },
    set(k, v) { try { localStorage.setItem(k, JSON.stringify(v)); } catch (e) { /* private mode, or full */ } },
    drop(k) { try { localStorage.removeItem(k); } catch (e) { /* private mode */ } },
    keys() { try { return Object.keys(localStorage).filter((k) => k.startsWith(DRAFT)); } catch (e) { return []; } },
};

const el = (tag, cls, text) => {
    const e = document.createElement(tag);
    if (cls) { e.className = cls; }
    if (text !== undefined && text !== null) { e.textContent = text; }
    return e;
};
const say = (text, values) => Object.entries(values).reduce((t, [k, v]) => t.split(':' + k).join(v), text || '');
const plain = (t) => String(t).normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();

/** "1 200", "2,5" and "120.000" as a person writes them; NaN when it is no number. The server reads them again, exactly. */
const number = (t) => {
    const v = String(t ?? '').replace(/[\s\u00a0\u202f']/g, '').replace(',', '.');
    return /^\d+(\.\d+)?$/.test(v) ? Number(v) : NaN;
};
const money = (n) => Math.round(n).toString().replace(/\B(?=(\d{3})+(?!\d))/g, '\u00a0');

const BOX = 'rounded border border-rule-strong bg-surface px-3 py-2 text-sm text-ink focus:border-accent focus:outline-none focus:ring-1 focus:ring-accent';

/** The things of a list whose words are all in what was typed: an exact code first, then by rank, then as they came. */
function find(list, typed, skip, rank) {
    const asked = plain(typed).split(/\s+/).filter(Boolean);
    const code = plain(typed).trim();
    return list.map((g, i) => [g, i])
        .filter(([g]) => ! skip(g) && asked.every((w) => g._text.includes(w)))
        .sort((a, b) => (plain(b[0].sku) === code) - (plain(a[0].sku) === code) || rank(b[0]) - rank(a[0]) || a[1] - b[1])
        .map(([g]) => g);
}

function goods(root) {
    const cfg = JSON.parse(root.querySelector('[data-goods-config]').textContent);
    const form = root.closest('form');
    const w = cfg.words;
    const $ = (name) => root.querySelector(`[data-goods-${name}]`);
    const list = $('lines'), none = $('none'), search = $('search'), found = $('found'), total = $('total'), said = $('said'), problem = $('problem');
    const field = $('field'), count = $('count');
    const byId = new Map(cfg.goods.map((g) => [g.id, g]));
    const index = (g) => { g._text = plain([g.name, g.sku, g.sub, g.find].filter(Boolean).join(' ')); };
    cfg.goods.forEach(index);
    (cfg.match?.items ?? []).forEach(index);

    /** What is on the form: id => {id, values, pick, as_new}, in the order it was added. */
    let lines = new Map();

    const value = (line, key) => line.values[key] ?? '';
    const lineTotal = (line) => {
        const n = number(value(line, cfg.total.qty)) * number(value(line, cfg.total.each));
        return Number.isFinite(n) ? n : 0;
    };

    const drawTotal = () => {
        if (! cfg.total || ! total) { return; }
        const sum = [...lines.values()].reduce((s, l) => s + lineTotal(l), 0);
        total.textContent = say(cfg.total.words, { n: money(sum) });
        form.dispatchEvent(new CustomEvent('goods:total', { detail: { total: sum, lines: lines.size } }));
    };

    /*
     * Which product it is on the other side: of the branch it goes to, or of
     * the warehouse's list for goods that come from a branch. cfg.match has
     * the items to choose from, the likest for each line, whether this person
     * may say so, and, when it may be new there, `fresh`.
     */
    const chooser = (line, g) => {
        const m = cfg.match;
        const box = el('div', 'mt-2 rounded-lg bg-surface-sunk px-3 py-2 text-sm');
        const item = line.pick ? m.items.find((i) => i.id === line.pick) : null;
        if (item || line.as_new) {
            box.append(el('span', 'text-ink', item ? say(m.words.is, { name: item.name, code: item.sku }) : say(m.words.fresh, { price: g.price ? money(Number(g.price)) : '?' })));
            const other = el('button', 'ml-2 font-semibold text-accent hover:underline', w.change);
            other.type = 'button';
            other.addEventListener('click', () => { delete line.pick; delete line.as_new; draw(); });
            box.append(other);
            return box;
        }
        box.append(el('p', 'font-semibold text-amber-800', m.words.which));
        if (! m.may) {
            box.append(el('p', 'mt-1 text-ink-soft', m.words.may_not));
        } else {
            const near = (m.near?.[line.id] ?? []).map((id) => m.items.find((i) => i.id === id)).filter(Boolean);
            const hits = el('ul', 'mt-1 space-y-1');
            const button = (i) => {
                const li = el('li');
                const b = el('button', 'w-full rounded border border-rule bg-surface px-2 py-1.5 text-left hover:border-accent');
                b.type = 'button';
                b.append(el('span', 'font-medium text-ink', i.name), el('span', 'ml-2 text-xs text-ink-muted', [i.sku, i.sub].filter(Boolean).join(' · ')));
                b.addEventListener('click', () => { line.pick = i.id; delete line.as_new; draw(); });
                li.append(b);
                return li;
            };
            const taken = (i) => i.taken || [...lines.values()].some((l) => l.pick === i.id);
            const show = (of) => hits.replaceChildren(...of.filter((i) => ! taken(i)).slice(0, 6).map(button));
            const input = el('input', BOX + ' mt-2 w-full');
            input.type = 'search'; input.placeholder = m.words.find; input.autocomplete = 'off';
            input.setAttribute('aria-label', input.placeholder);
            input.addEventListener('input', () => show(input.value.trim() ? find(m.items, input.value, taken, () => 0) : near));
            input.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); hits.querySelector('button')?.click(); } });
            show(near);
            box.append(hits, input);
        }
        if (m.words.make_new) {
            const fresh = el('button', 'mt-2 font-semibold text-accent hover:underline', m.words.make_new);
            fresh.type = 'button';
            fresh.addEventListener('click', () => { line.as_new = true; draw(); });
            box.append(fresh);
        }
        return box;
    };

    // The lines ---------------------------------------------------------
    const warnOf = (line, g) => {
        for (const c of cfg.columns) {
            const v = value(line, c.key);
            if (v === '' ? c.required : ['qty', 'money'].includes(c.kind) && Number.isNaN(number(v))) {
                return v === '' ? null : say(w.not_a_number, { value: v });
            }
        }
        const limit = g?.limit !== undefined && g?.limit !== null ? Number(g.limit) : null;
        const qty = number(value(line, cfg.columns[0].key));
        return limit !== null && qty > limit ? say(w.over, { n: g.limit }) : null;
    };

    const input = (line, g, c, warn) => {
        const label = el('label', 'block text-xs text-ink-muted ' + (c.kind === 'text' ? 'w-full sm:w-auto sm:flex-1' : ''));
        label.append(el('span', 'block', c.label));
        let box;
        if (c.kind === 'select') {
            box = el('select', BOX + ' mt-0.5');
            c.options.forEach(([v, t]) => { const o = el('option', '', t); o.value = v; box.append(o); });
            box.value = value(line, c.key) || c.options[0]?.[0] || '';
            line.values[c.key] = box.value;
        } else {
            box = el('input', BOX + ' mt-0.5 ' + (c.kind === 'text' ? 'w-full' : 'text-right tabular-nums ' + (c.kind === 'money' ? 'w-32' : 'w-24')));
            box.type = 'text'; box.autocomplete = 'off'; box.maxLength = c.kind === 'text' ? 200 : 20;
            if (c.kind !== 'text') { box.inputMode = 'decimal'; }
            if (c.placeholder) { box.placeholder = c.placeholder; }
            box.value = value(line, c.key);
        }
        box.dataset.box = c.key;
        box.setAttribute('aria-label', c.label + ', ' + (g?.name ?? ''));
        const heard = () => { line.values[c.key] = box.value; warn(); drawTotal(); keep(); };
        box.addEventListener('input', heard);
        box.addEventListener('change', heard);
        // Enter goes to the next box, and from the last one back to the search: it never sends a form half made.
        box.addEventListener('keydown', (e) => {
            if (e.key !== 'Enter') { return; }
            e.preventDefault();
            const all = [...list.querySelectorAll('[data-box]')];
            const mine = [...box.closest('li').querySelectorAll('[data-box]')];
            const next = mine[mine.indexOf(box) + 1] ?? (cfg.fixed ? all[all.indexOf(box) + 1] : search);
            next?.focus(); next?.select?.();
        });
        label.append(box);
        return label;
    };

    const drawLine = (line) => {
        const g = byId.get(line.id);
        const li = el('li', 'py-3');
        li.dataset.line = line.id;
        const row = el('div', 'flex flex-wrap items-end gap-3');
        const what = el('div', 'min-w-0 basis-full text-sm sm:flex-1 sm:basis-48');
        what.append(el('p', 'font-medium text-ink', g?.name ?? w.gone));
        const sub = [g?.sku, g?.sub].filter(Boolean).join(' · ');
        if (sub) { what.append(el('p', 'text-xs text-ink-muted', sub)); }
        if (g?.known) { what.append(el('p', 'text-xs text-ink-muted', g.known)); }
        row.append(what);
        const warn = el('p', 'mt-1 text-xs font-semibold text-rose-700');
        const sum = cfg.total ? el('span', 'min-w-[6rem] pb-2 text-right text-sm font-semibold tabular-nums text-ink') : null;
        const check = () => {
            warn.textContent = (g ? warnOf(line, g) : w.gone) ?? '';
            if (sum) { sum.textContent = money(lineTotal(line)); }
        };
        cfg.columns.forEach((c) => row.append(input(line, g, c, check)));
        if (sum) { row.append(sum); }
        if (! cfg.fixed) {
            const out = el('button', 'mb-1 rounded px-2 py-1 text-lg leading-none text-ink-muted hover:text-rose-700', '×');
            out.type = 'button';
            out.setAttribute('aria-label', say(w.remove, { name: g?.name ?? '' }));
            out.addEventListener('click', () => { lines.delete(line.id); draw(); search?.focus(); });
            row.append(out);
        }
        li.append(row, warn);
        if (cfg.match && g && ! g.known && ! (Number(value(line, cfg.columns[0].key)) === 0 && cfg.fixed && value(line, cfg.columns[0].key) !== '')) { li.append(chooser(line, g)); }
        check();
        return li;
    };

    const draw = () => {
        list.replaceChildren(...[...lines.values()].map(drawLine));
        none?.classList.toggle('hidden', lines.size > 0);
        drawTotal();
        drawFound();
        keep();
    };

    const add = (g, values = {}) => {
        if (! lines.has(g.id)) {
            if (lines.size >= cfg.max) { said.textContent = say(w.full, { max: cfg.max }); return; }
            lines.set(g.id, { id: g.id, values: { ...(g.values ?? {}), ...values } });
            search.value = '';
            draw();
        }
        const li = [...list.children].find((l) => l.dataset.line === g.id);
        li?.scrollIntoView({ block: 'nearest' });
        const box = li?.querySelector('[data-box]');
        box?.focus(); box?.select?.();
    };

    // The search ---------------------------------------------------------
    const drawFound = () => {
        if (! search) { return; }
        const typed = search.value.trim();
        const hits = find(cfg.goods, typed, (g) => g.hidden || (lines.has(g.id) && plain(g.sku) !== plain(typed)), (g) => Number(g.rank ?? 0));
        found.replaceChildren(...hits.slice(0, 8).map((g) => {
            const li = el('li');
            const b = el('button', 'flex w-full items-center gap-3 rounded px-2 py-2 text-left text-sm hover:bg-surface-sunk');
            b.type = 'button';
            const what = el('span', 'min-w-0 flex-1');
            what.append(el('span', 'block font-medium text-ink', g.name), el('span', 'block text-xs text-ink-muted', [g.sku, g.sub].filter(Boolean).join(' · ')));
            b.append(what, el('span', 'shrink-0 text-lg font-semibold leading-none text-accent', '+'));
            b.addEventListener('click', () => add(g));
            li.append(b);
            return li;
        }));
        if (! hits.length) { found.append(el('li', 'py-2 text-sm text-ink-muted', cfg.goods.some((g) => ! g.hidden) ? w.none_found : w.none_at_all)); }
        if (hits.length > 8 && typed) { found.append(el('li', 'px-2 py-2 text-xs text-ink-muted', say(w.more, { n: hits.length - 8 }))); }
    };
    search?.addEventListener('input', drawFound);
    search?.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); if (search.value.trim()) { found.querySelector('button')?.click(); } } });

    // A product that is not in the list yet --------------------------------
    const maker = $('new');
    maker?.querySelector('[data-open]')?.addEventListener('click', () => {
        const box = maker.querySelector('[data-box]');
        box.hidden = ! box.hidden;
        if (! box.hidden) { const name = box.querySelector('[data-name]'); name.value = search.value; name.focus(); near(); }
    });
    let asking = 0;
    const near = async () => {
        const box = maker.querySelector('[data-near]');
        const name = maker.querySelector('[data-name]').value.trim();
        const mine = ++asking;
        if (name.length < 3) { box.replaceChildren(); return; }
        try {
            const r = await fetch(cfg.create.nearest + (cfg.create.nearest.includes('?') ? '&' : '?') + new URLSearchParams({ name }), { headers: { Accept: 'application/json' } });
            const { products } = await r.json();
            if (mine !== asking) { return; }
            box.replaceChildren(...(products.length ? [el('p', 'text-xs font-semibold text-amber-800', w.is_it)] : []), ...products.map((p) => {
                const b = el('button', 'mr-2 mt-1 rounded border border-rule bg-surface px-2 py-1 text-left text-sm hover:border-accent', p.name + ' (' + p.sku + ')');
                b.type = 'button';
                b.addEventListener('click', () => { const g = byId.get(p.id); if (g) { maker.querySelector('[data-box]').hidden = true; add(g); } });
                return b;
            }));
        } catch (e) { /* no answer: the product can still be added */ }
    };
    let wait;
    maker?.querySelector('[data-name]')?.addEventListener('input', () => { clearTimeout(wait); wait = setTimeout(near, 350); });
    maker?.querySelector('[data-save]')?.addEventListener('click', async (e) => {
        const box = maker.querySelector('[data-box]'), wrong = maker.querySelector('[data-wrong]'), button = e.currentTarget;
        const body = {};
        box.querySelectorAll('[data-field]').forEach((i) => { body[i.dataset.field] = i.value; });
        button.disabled = true; wrong.textContent = '';
        try {
            const r = await fetch(cfg.create.url, { method: 'POST', body: JSON.stringify(body), headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content } });
            const answer = await r.json().catch(() => ({}));
            if (! r.ok) { wrong.textContent = answer.errors ? Object.values(answer.errors).flat().join(' ') : (r.status === 419 ? w.signed_out : answer.message || w.no_answer); return; }
            const g = answer.product;
            index(g); byId.set(g.id, g); cfg.goods.push(g);
            box.hidden = true;
            box.querySelectorAll('[data-field]').forEach((i) => { i.value = ''; });
            add(g);
        } catch (err) { wrong.textContent = w.no_answer; } finally { button.disabled = false; }
    });
    // Enter there adds the product, and does not send the whole form.
    maker?.querySelector('[data-box]')?.addEventListener('keydown', (e) => { if (e.key === 'Enter' && e.target.matches('input')) { e.preventDefault(); maker.querySelector('[data-save]').click(); } });

    // The draft ----------------------------------------------------------
    const key = cfg.draft ? DRAFT + cfg.user + ':' + cfg.draft : null;
    let ready = false;
    // The page as it opened, when nobody had typed anything: that is no draft.
    let untouched = null;
    const shape = (fields) => JSON.stringify([fields, [...lines.values()]]);
    const others = () => [...form.elements].filter((f) => f.name && ! root.contains(f) && ! ['_token', '_method'].includes(f.name) && ! ['submit', 'button', 'file', 'password'].includes(f.type));
    const typed = () => {
        const fields = {};
        others().forEach((f) => { if (['checkbox', 'radio'].includes(f.type)) { if (f.checked) { fields[f.name] = f.value; } } else { fields[f.name] = f.value; } });
        return fields;
    };
    const keep = () => {
        if (! key || ! ready) { return; }
        const fields = typed();
        if (! lines.size && ! others().some((f) => f.dataset.draft !== undefined && f.value)) { store.drop(key); return; }
        if (shape(fields) === untouched) { store.drop(key); return; }
        store.set(key, { id: fields.id, at: Date.now(), fields, lines: [...lines.values()] });
    };
    const restore = (d) => {
        others().forEach((f) => {
            if (['checkbox', 'radio'].includes(f.type)) { f.checked = d.fields[f.name] === f.value; } else if (d.fields[f.name] !== undefined) { f.value = d.fields[f.name]; }
            f.dispatchEvent(new Event('change', { bubbles: true }));
        });
        lines = new Map(d.lines.filter((l) => byId.has(l.id)).map((l) => [l.id, l]));
        const bar = $('draft');
        bar.hidden = false;
        bar.querySelector('[data-words]').textContent = say(w.draft, { when: new Date(d.at).toLocaleString([], { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) });
        bar.querySelector('button').addEventListener('click', () => { store.drop(key); location.reload(); });
    };
    form.addEventListener('input', (e) => { if (! root.contains(e.target)) { keep(); } });
    form.addEventListener('change', (e) => { if (! root.contains(e.target)) { keep(); } });

    // Sending ------------------------------------------------------------
    form.addEventListener('submit', (e) => {
        problem.textContent = '';
        const stop = (why, line) => {
            e.preventDefault(); e.stopImmediatePropagation();
            problem.textContent = why;
            const li = line ? [...list.children].find((l) => l.dataset.line === line.id) : null;
            (li ?? problem).scrollIntoView({ block: 'center' });
            li?.querySelector('[data-box]')?.focus();
        };
        if (! lines.size && ! cfg.may_be_empty) { return stop(w.empty); }
        for (const line of lines.values()) {
            const g = byId.get(line.id);
            const name = g?.name ?? '';
            const none = cfg.fixed && number(value(line, cfg.columns[0].key)) === 0;
            const box = cfg.columns.find((c, i) => c.required && ! (none && i > 0) && (value(line, c.key).trim() === '' || (['qty', 'money'].includes(c.kind) && Number.isNaN(number(value(line, c.key))))));
            if (box) { return stop(say(w.fill, { name, what: box.label.toLowerCase() }), line); }
            if (cfg.match && g && ! g.known && ! none && ! line.pick && ! line.as_new) { return stop(say(cfg.match.words.choose, { name }), line); }
        }
        if (navigator.onLine === false) { keep(); return stop(key ? w.offline_kept : w.offline); }
        const out = [...lines.values()].map((l) => ({ [cfg.fixed ? 'line' : 'product']: l.id, ...l.values, ...(l.pick ? { pick: l.pick } : {}), ...(l.as_new ? { as_new: true } : {}) }));
        field.value = JSON.stringify(out);
        count.value = out.length;
        keep();
    }, true);

    // What came back from the server first, then a draft, then what the page proposes.
    const start = (cfg.lines ?? []).filter((l) => byId.has(l.id));
    lines = new Map(start.map((l) => [l.id, { ...l, values: { ...(byId.get(l.id)?.values ?? {}), ...(l.values ?? {}) } }]));
    const draft = key && ! cfg.returned ? store.get(key) : null;
    if (draft && Date.now() - draft.at < KEEP_DAYS * 864e5) { restore(draft); }
    draw();
    if (! cfg.returned && $('draft')?.hidden !== false) { untouched = shape(typed()); }
    ready = true;
    root.goods = { add: (id, values) => { const g = byId.get(id); if (g) { add(g, values); } }, has: (id) => lines.has(id) };
    form.dispatchEvent(new CustomEvent('goods:ready'));
}

// A form the server has is not a draft any more; nor is an old one, nor somebody else's after signing out.
const saved = document.querySelector('meta[name="etp-saved"]')?.content;
store.keys().forEach((k) => {
    const d = store.get(k);
    if (! d || (saved && d.id === saved) || Date.now() - d.at > KEEP_DAYS * 864e5) { store.drop(k); }
});
document.addEventListener('submit', (e) => { if (/\/logout$/.test(e.target.action || '')) { store.keys().forEach(store.drop); } });

document.querySelectorAll('[data-goods-form]').forEach(goods);

/**
 * A long list to pick from (the products of a branch, on the pages that match
 * them or bring them in): each row has `data-sku`, a box to tick (data-tick) or
 * none, and what it is (data-as: a list, or a box for a code). Only the rows
 * that say something are sent, as one field, for the same reason as above.
 */
document.querySelectorAll('[data-pick-form]').forEach((form) => {
    const rows = [...form.querySelectorAll('[data-sku]')];
    const said = (r) => { const t = r.querySelector('[data-tick]'), a = r.querySelector('[data-as]'); return (t ? t.checked : true) && a?.value.trim() ? { sku: r.dataset.sku, as: a.value.trim() } : null; };
    const shown = form.querySelector('[data-picked]');
    const tell = () => { if (shown) { shown.textContent = rows.filter(said).length; } };
    form.querySelector('[data-all]')?.addEventListener('change', (e) => { rows.forEach((r) => { if (! r.hidden) { r.querySelector('[data-tick]').checked = e.target.checked; } }); tell(); });
    form.querySelector('[data-filter]')?.addEventListener('input', (e) => { const words = plain(e.target.value).split(/\s+/).filter(Boolean); rows.forEach((r) => { r.hidden = ! words.every((w) => plain(r.textContent).includes(w)); }); });
    form.addEventListener('click', (e) => { const c = e.target.closest('[data-is]'); if (c) { c.closest('[data-sku]').querySelector('[data-as]').value = c.dataset.is; tell(); } });
    form.addEventListener('keydown', (e) => { if (e.key === 'Enter' && e.target.matches('input')) { e.preventDefault(); } });
    form.addEventListener('input', tell);
    form.addEventListener('submit', () => {
        const out = rows.map(said).filter(Boolean);
        form.querySelector('[name=lines]').value = JSON.stringify(out);
        form.querySelector('[name=count]').value = out.length;
    }, true);
    tell();
});
