/**
 * The console's window, after PosInnova's desktop (public/js/desktop.js there):
 * the title bar's menus, "Go to…" (Ctrl K), the status bar's clock and
 * connection light, and the question before an action that cannot be taken
 * back. No library: it works on the slowest connection the console is read on.
 */

const words = (() => {
    try { return JSON.parse(document.getElementById('etp-words')?.textContent || '{}'); } catch (e) { return {}; }
})();

/* ── Menus: click to open; once one is open, moving across opens the next. ── */
function initMenus() {
    const items = [...document.querySelectorAll('#etp-titlebar .etp-mb-item')];
    if (!items.length) return;
    let open = null;

    const close = () => {
        if (!open) return;
        open.classList.remove('open');
        open.querySelector('[aria-expanded]')?.setAttribute('aria-expanded', 'false');
        open = null;
    };
    const show = (item) => {
        if (open === item) return;
        close();
        item.classList.add('open');
        item.querySelector('[aria-expanded]')?.setAttribute('aria-expanded', 'true');
        open = item;
    };

    items.forEach((item) => {
        const top = item.querySelector('button');
        top.addEventListener('click', (e) => { e.stopPropagation(); open === item ? close() : show(item); });
        top.addEventListener('mouseenter', () => { if (open && open !== item) show(item); });
        top.addEventListener('keydown', (e) => {
            if (e.key === 'ArrowDown') { e.preventDefault(); show(item); item.querySelector('.etp-mb-drop a, .etp-mb-drop button')?.focus(); }
        });
        item.querySelector('.etp-mb-drop')?.addEventListener('keydown', (e) => {
            const links = [...item.querySelectorAll('.etp-mb-drop a, .etp-mb-drop button')];
            const i = links.indexOf(document.activeElement);
            if (e.key === 'ArrowDown') { e.preventDefault(); links[(i + 1) % links.length]?.focus(); }
            if (e.key === 'ArrowUp') { e.preventDefault(); links[(i - 1 + links.length) % links.length]?.focus(); }
        });
    });
    document.addEventListener('click', (e) => { if (open && !open.contains(e.target)) close(); });
    document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && open) { const top = open.querySelector('button'); close(); top?.focus(); } });
}

/* ── "Go to…": type a few letters of a page or a name. ── */
function initPalette() {
    const box = document.getElementById('etp-palette');
    if (!box) return;
    const input = box.querySelector('input');
    const list = box.querySelector('ul');
    let all = [];
    try { all = JSON.parse(document.getElementById('etp-destinations')?.textContent || '[]'); } catch (e) { all = []; }
    let shown = [];
    let at = 0;

    const fold = (s) => s.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
    const render = () => {
        const q = fold(input.value.trim());
        const terms = q.split(/\s+/).filter(Boolean);
        shown = all.filter((d) => { const t = fold(d.label + ' ' + d.hint); return terms.every((w) => t.includes(w)); }).slice(0, 40);
        at = Math.min(at, Math.max(shown.length - 1, 0));
        list.innerHTML = '';
        if (!shown.length) {
            const li = document.createElement('li');
            li.className = 'etp-pal-empty';
            li.textContent = words.nothing || 'Nothing by that name.';
            list.appendChild(li);
            return;
        }
        shown.forEach((d, i) => {
            const li = document.createElement('li');
            li.setAttribute('role', 'option');
            if (i === at) { li.className = 'on'; li.setAttribute('aria-selected', 'true'); }
            const label = document.createElement('span');
            label.textContent = d.label;
            const hint = document.createElement('small');
            hint.textContent = d.hint;
            li.append(label, hint);
            li.addEventListener('mousemove', () => { if (at !== i) { at = i; render(); } });
            li.addEventListener('click', () => go(d));
            list.appendChild(li);
        });
        list.querySelector('li.on')?.scrollIntoView({block: 'nearest'});
    };
    const go = (d) => { window.location.href = d.url; };
    const openBox = () => { box.hidden = false; input.value = ''; at = 0; render(); input.focus(); };
    const closeBox = () => { box.hidden = true; };

    document.querySelectorAll('[data-etp-goto]').forEach((b) => b.addEventListener('click', openBox));
    document.addEventListener('keydown', (e) => {
        if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') { e.preventDefault(); box.hidden ? openBox() : closeBox(); }
    });
    box.addEventListener('click', (e) => { if (e.target === box) closeBox(); });
    input.addEventListener('input', () => { at = 0; render(); });
    input.addEventListener('keydown', (e) => {
        if (e.key === 'ArrowDown') { e.preventDefault(); at = Math.min(at + 1, shown.length - 1); render(); }
        else if (e.key === 'ArrowUp') { e.preventDefault(); at = Math.max(at - 1, 0); render(); }
        else if (e.key === 'Enter') { e.preventDefault(); if (shown[at]) go(shown[at]); }
        else if (e.key === 'Escape') { closeBox(); }
    });
}

/* ── Status bar: the time, and whether the console can be reached. ── */
function initStatus() {
    const clock = document.getElementById('etp-clock');
    if (clock) {
        const fmt = new Intl.DateTimeFormat(clock.dataset.locale || undefined, {weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit'});
        const tick = () => { clock.textContent = fmt.format(new Date()); };
        tick();
        setInterval(tick, 15000);
    }

    const conn = document.getElementById('etp-conn');
    if (!conn) return;
    const text = conn.querySelector('[data-conn-text]');
    const set = (online) => {
        conn.dataset.state = online ? 'online' : 'offline';
        text.textContent = online ? text.dataset.online : text.dataset.offline;
    };
    const check = () => {
        if (!navigator.onLine) { set(false); return; }
        fetch('/up', {method: 'HEAD', cache: 'no-store'}).then((r) => set(r.ok)).catch(() => set(false));
    };
    window.addEventListener('online', check);
    window.addEventListener('offline', () => set(false));
    setInterval(check, 60000);
}

/* ── The question before an action that cannot be taken back ──
 * <form data-confirm="What happens" data-confirm-title="…" data-confirm-ok="…" data-confirm-danger>
 * Falls back to the browser's own question where <dialog> is missing. */
function initConfirm() {
    const dialog = document.getElementById('etp-confirm');

    document.addEventListener('submit', (event) => {
        const form = event.target;
        const message = form.dataset?.confirm;
        if (!message || form.dataset.confirmed === '1') return;
        event.preventDefault();

        if (!dialog || typeof dialog.showModal !== 'function') {
            if (window.confirm(message)) { form.dataset.confirmed = '1'; form.requestSubmit(event.submitter || undefined); }
            return;
        }

        const danger = form.hasAttribute('data-confirm-danger');
        dialog.classList.toggle('is-danger', danger);
        dialog.querySelector('[data-title]').textContent = form.dataset.confirmTitle || words.confirm || 'Are you sure?';
        dialog.querySelector('[data-text]').textContent = message;
        const ok = dialog.querySelector('[data-ok]');
        ok.textContent = form.dataset.confirmOk || words.ok || 'Yes, go ahead';
        ok.className = 'etp-btn ' + (danger ? 'danger' : 'primary');
        dialog.querySelector('[data-cancel]').textContent = words.cancel || 'Cancel';

        dialog.returnValue = '';
        dialog.addEventListener('close', function done() {
            dialog.removeEventListener('close', done);
            if (dialog.returnValue === 'ok') {
                form.dataset.confirmed = '1';
                form.requestSubmit(event.submitter || undefined);
            }
        });
        dialog.showModal();
        dialog.querySelector('[data-cancel]').focus();
    });
}

/* ── Month and range pickers: one open at a time, closed by a click away or Escape, kept on screen. ── */
function initPickers() {
    const pickers = [...document.querySelectorAll('details[data-etp-pick]')];
    if (!pickers.length) return;

    pickers.forEach((pick) => pick.addEventListener('toggle', () => {
        if (!pick.open) return;
        pickers.forEach((other) => { if (other !== pick) other.open = false; });
        const drop = pick.querySelector('.etp-pick-drop');
        if (!drop) return;
        drop.style.left = drop.style.right = drop.style.width = '';
        const room = document.documentElement.clientWidth - 16;
        if (drop.offsetWidth > room) drop.style.width = room + 'px';
        const box = drop.getBoundingClientRect();
        const at = Math.min(Math.max(box.left, 8), 8 + room - box.width);
        if (at !== box.left) {
            drop.style.right = 'auto';
            drop.style.left = (at - pick.getBoundingClientRect().left) + 'px';
        }
        drop.querySelector('.on, a')?.scrollIntoView({block: 'nearest'});
    }));
    document.addEventListener('click', (e) => pickers.forEach((pick) => { if (pick.open && !pick.contains(e.target)) pick.open = false; }));
    document.addEventListener('keydown', (e) => {
        if (e.key !== 'Escape') return;
        pickers.forEach((pick) => { if (pick.open) { pick.open = false; pick.querySelector('summary')?.focus(); } });
    });
}

initMenus();
initPalette();
initStatus();
initConfirm();
initPickers();

/**
 * The activity bubble: what needs you now, what is not finished, what came in
 * today. Polls body.live at the pace the server asks; a new serious alert
 * rings once (unless the sound is off) and shows for a few seconds.
 */
function initActivity() {
    const root = document.getElementById('etp-act');
    if (!root) return;
    const words = JSON.parse(document.getElementById('etp-act-words').textContent);
    const btn = document.getElementById('etp-act-btn');
    const badge = document.getElementById('etp-act-badge');
    const label = document.getElementById('etp-act-label');
    const panel = document.getElementById('etp-act-panel');
    const list = document.getElementById('etp-act-list');
    const foot = document.getElementById('etp-act-foot');
    const peek = document.getElementById('etp-act-peek');
    const sound = document.getElementById('etp-act-sound');
    const locale = root.dataset.locale || undefined;
    const SEEN = 'etp-act-seen', MUTE = 'etp-act-mute', OPEN = 'etp-act-open';

    let data = JSON.parse(document.getElementById('etp-act-first').textContent);
    let pollMs = (data.poll || 60) * 1000, failures = 0, next = Date.now() + pollMs, busy = false, peekTimer = null;
    let seen = new Set(JSON.parse(localStorage.getItem(SEEN) || '[]'));
    let fresh = new Set();

    const el = (tag, cls, text) => { const n = document.createElement(tag); if (cls) n.className = cls; if (text != null) n.textContent = text; return n; };
    const when = (iso) => {
        if (!iso) return '';
        const d = new Date(iso), today = new Date();
        const opts = d.toDateString() === today.toDateString() ? { hour: '2-digit', minute: '2-digit' } : { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' };
        return d.toLocaleString(locale, opts);
    };

    function render() {
        const needs = data.needs || 0, total = data.total || 0;
        badge.hidden = total === 0;
        badge.textContent = needs > 0 ? (needs > 99 ? '99+' : needs) : total;
        badge.dataset.calm = needs > 0 ? '0' : '1';
        label.textContent = words.open.replace(':n', needs);

        list.replaceChildren();
        if (!data.items.length) list.append(el('p', 'etp-act-empty', words.empty));
        for (const group of ['now', 'unfinished', 'progress']) {
            const rows = data.items.filter(i => i.group === group);
            if (!rows.length) continue;
            list.append(el('h3', null, words[group]));
            for (const item of rows) {
                const a = el('a', 'etp-act-row'); a.href = item.url; a.dataset.tone = item.tone;
                const main = el('span', 'etp-act-main');
                const title = el('strong', null, item.title);
                if (fresh.has(item.id)) title.append(el('span', 'etp-act-new', words.new));
                main.append(title);
                if (item.text) main.append(el('span', null, item.text));
                if (item.at) { const t = el('time', null, when(item.at)); t.dateTime = item.at; main.append(t); }
                a.append(el('span', 'etp-act-dot'), main, el('span', 'etp-act-go', item.action));
                list.append(a);
            }
        }
        foot.dataset.state = failures ? 'error' : '';
        foot.textContent = failures ? words.offline : words.updated.replace(':time', when(data.at));
        sound.textContent = muted() ? words.unmute : words.mute;
        sound.setAttribute('aria-pressed', String(muted()));
    }

    const muted = () => localStorage.getItem(MUTE) === '1';

    function chime() {
        if (muted()) return;
        try {
            const ctx = new (window.AudioContext || window.webkitAudioContext)();
            [880, 660].forEach((f, i) => {
                const o = ctx.createOscillator(), g = ctx.createGain();
                o.frequency.value = f; o.connect(g); g.connect(ctx.destination);
                const t = ctx.currentTime + i * 0.18;
                g.gain.setValueAtTime(0.0001, t); g.gain.exponentialRampToValueAtTime(0.15, t + 0.02); g.gain.exponentialRampToValueAtTime(0.0001, t + 0.35);
                o.start(t); o.stop(t + 0.4);
            });
            setTimeout(() => ctx.close(), 1200);
        } catch (e) { /* no sound on this browser */ }
    }

    // A serious alert not shown before: ring once, show it for a few seconds.
    function announce(first) {
        const news = data.items.filter(i => i.group === 'now' && !seen.has(i.id));
        news.forEach(i => { seen.add(i.id); fresh.add(i.id); });
        localStorage.setItem(SEEN, JSON.stringify([...seen].slice(-300)));
        if (!news.length || first) return;
        chime();
        btn.dataset.alert = '1'; setTimeout(() => { btn.dataset.alert = '0'; }, 4000);
        if (panel.hidden) {
            peek.replaceChildren(el('strong', null, news[0].title), el('span', null, news.length > 1 ? news[0].text + ' (+' + (news.length - 1) + ')' : news[0].text));
            peek.hidden = false; peek.onclick = () => { peek.hidden = true; toggle(true); };
            clearTimeout(peekTimer); peekTimer = setTimeout(() => { peek.hidden = true; }, 6000);
        }
    }

    async function refresh() {
        if (busy) return;
        busy = true;
        const ctl = new AbortController(); const timer = setTimeout(() => ctl.abort(), 20000);
        try {
            const res = await fetch(root.dataset.url, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin', signal: ctl.signal });
            if (res.status === 401 || res.status === 419 || res.redirected) { failures = 0; next = Infinity; return; }
            if (!res.ok) throw new Error(res.status);
            data = await res.json(); failures = 0; pollMs = (data.poll || 60) * 1000;
            announce(false); render();
        } catch (e) {
            failures++; render();
        } finally {
            clearTimeout(timer); busy = false;
            next = next === Infinity ? Infinity : Date.now() + (failures ? Math.min(60000, 5000 * 2 ** failures) : pollMs);
        }
    }

    function toggle(open, focus = true) {
        const show = open ?? panel.hidden;
        panel.hidden = !show; peek.hidden = true;
        btn.setAttribute('aria-expanded', String(show));
        sessionStorage.setItem(OPEN, show ? '1' : '0');
        if (show && focus) { list.querySelector('a')?.focus({ preventScroll: true }); }
        else { fresh.clear(); render(); }
    }

    btn.addEventListener('click', () => toggle());
    document.getElementById('etp-act-close').addEventListener('click', () => { toggle(false); btn.focus(); });
    sound.addEventListener('click', () => { localStorage.setItem(MUTE, muted() ? '0' : '1'); render(); });
    document.addEventListener('keydown', e => { if (e.key === 'Escape' && !panel.hidden) { toggle(false); btn.focus(); } });
    document.addEventListener('click', e => { if (!panel.hidden && !root.contains(e.target)) toggle(false); });
    document.addEventListener('visibilitychange', () => { if (!document.hidden) { next = Date.now(); } });
    setInterval(() => { if (!document.hidden && Date.now() >= next) refresh(); }, 1000);
    window.etpActivityRefresh = () => { next = Date.now(); };

    announce(true); render();
    if (sessionStorage.getItem(OPEN) === '1') toggle(true, false);
}

initActivity();
