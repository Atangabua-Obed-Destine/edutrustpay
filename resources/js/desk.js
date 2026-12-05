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
