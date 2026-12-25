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

/* ── The phone's menu: slides in from the left; Escape, the backdrop or a link closes it. ── */
function initDrawer() {
    const drawer = document.getElementById('etp-drawer');
    if (!drawer) return;
    const back = document.querySelector('.etp-drawer-back');
    const opener = document.querySelector('[data-etp-drawer-open]');
    const set = (on) => {
        drawer.hidden = !on; back.hidden = !on;
        opener?.setAttribute('aria-expanded', on ? 'true' : 'false');
        document.documentElement.style.overflow = on ? 'hidden' : '';
        if (on) drawer.querySelector('a, button')?.focus(); else opener?.focus();
    };
    opener?.addEventListener('click', () => set(true));
    document.querySelectorAll('[data-etp-drawer-close]').forEach((b) => b.addEventListener('click', () => set(false)));
    drawer.addEventListener('click', (e) => { if (e.target.closest('a[href]')) set(false); });
    document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && !drawer.hidden) set(false); });
}

/* ── "How to use this page": open the first time a page is visited, then as last left. ── */
function initPageHelp() {
    const box = document.querySelector('[data-etp-help]');
    if (!box) return;
    const toggle = box.querySelector('.etp-help-toggle');
    const body = box.querySelector('.etp-help-body');
    const key = 'etp_help:' + box.getAttribute('data-etp-help');
    const set = (on, remember) => {
        body.hidden = !on;
        box.classList.toggle('is-open', on);
        toggle.setAttribute('aria-expanded', on ? 'true' : 'false');
        if (remember) { try { localStorage.setItem(key, on ? 'open' : 'closed'); } catch (e) { /* private mode */ } }
    };
    let state = null;
    try { state = localStorage.getItem(key); } catch (e) { /* private mode */ }
    if (state === null) {
        set(true, false);
        try { localStorage.setItem(key, 'seen'); } catch (e) { /* private mode */ }
    } else {
        set(state === 'open', false);
    }
    toggle.addEventListener('click', () => set(body.hidden, true));
    box.querySelector('[data-etp-help-close]')?.addEventListener('click', () => { set(false, true); toggle.focus(); });
}

/*
 * ── Presentation mode: the page full screen for a meeting. ──
 * A [data-etp-present] button (or P) hides the menus, the help and the status
 * bar and shows the page's [data-slide] sections one at a time, each scaled to
 * fill the screen; a page without slides is shown whole. ← → (or Space,
 * Page Up/Down, a click on the arrows) move between slides; Esc ends it. The
 * charts keep their tooltips and links, so a question can be answered there.
 */
function initPresent() {
    const buttons = document.querySelectorAll('[data-etp-present]');
    if (!buttons.length) return;
    const root = document.documentElement;
    const main = document.querySelector('main');
    const host = main.querySelector('[data-slides]');
    const slides = host ? [...host.querySelectorAll('[data-slide]')] : [];
    const words = JSON.parse(document.getElementById('etp-present-words')?.textContent || '{}');
    let at = 0;
    let bar = null;

    const fit = () => {
        const shown = slides.length ? slides[at] : main;
        shown.style.zoom = '';
        // Fill the screen: as large as the width and the height both allow.
        const room = { w: window.innerWidth - 96, h: window.innerHeight - 140 };
        const size = { w: shown.scrollWidth || 1, h: shown.scrollHeight || 1 };
        const zoom = Math.max(0.6, Math.min(1.7, room.w / size.w, room.h / size.h));
        shown.style.zoom = String(Math.round(zoom * 100) / 100);
    };

    const show = (i) => {
        if (!slides.length) { fit(); return; }
        at = Math.max(0, Math.min(slides.length - 1, i));
        slides.forEach((s, k) => s.classList.toggle('etp-slide-on', k === at));
        bar.querySelector('[data-title]').textContent = slides[at].dataset.slideTitle || '';
        bar.querySelector('[data-count]').textContent = (at + 1) + ' / ' + slides.length;
        bar.querySelector('[data-prev]').disabled = at === 0;
        bar.querySelector('[data-next]').disabled = at === slides.length - 1;
        fit();
        window.scrollTo(0, 0);
    };

    const keys = (e) => {
        if (e.target.closest('input, select, textarea')) return;
        if (['ArrowRight', 'PageDown', ' '].includes(e.key)) { e.preventDefault(); show(at + 1); }
        else if (['ArrowLeft', 'PageUp'].includes(e.key)) { e.preventDefault(); show(at - 1); }
        else if (e.key === 'Home') { e.preventDefault(); show(0); }
        else if (e.key === 'End') { e.preventDefault(); show(slides.length - 1); }
        else if (e.key === 'Escape') { stop(); }
    };

    const start = () => {
        if (root.classList.contains('etp-present')) return;
        root.classList.add('etp-present');
        if (!slides.length) main.classList.add('etp-slide-on');
        bar = document.createElement('div');
        bar.className = 'etp-present-bar';
        bar.innerHTML = '<span class="etp-pb-where" data-where></span><strong data-title></strong><span class="etp-pb-gap"></span>'
            + '<button type="button" data-prev aria-label=""></button><span data-count></span><button type="button" data-next aria-label=""></button>'
            + '<button type="button" data-stop></button>';
        bar.querySelector('[data-where]').textContent = words.where || '';
        bar.querySelector('[data-prev]').textContent = '‹';
        bar.querySelector('[data-prev]').setAttribute('aria-label', words.prev || 'Previous');
        bar.querySelector('[data-next]').textContent = '›';
        bar.querySelector('[data-next]').setAttribute('aria-label', words.next || 'Next');
        bar.querySelector('[data-stop]').textContent = words.stop || 'Esc';
        if (!slides.length) bar.querySelectorAll('[data-prev], [data-next], [data-count]').forEach((el) => el.remove());
        bar.querySelector('[data-prev]')?.addEventListener('click', () => show(at - 1));
        bar.querySelector('[data-next]')?.addEventListener('click', () => show(at + 1));
        bar.querySelector('[data-stop]').addEventListener('click', stop);
        document.body.appendChild(bar);
        document.addEventListener('keydown', keys);
        window.addEventListener('resize', fit);
        root.requestFullscreen?.().catch(() => { /* refused: the page still fills the window */ });
        show(0);
    };

    function stop() {
        if (!root.classList.contains('etp-present')) return;
        root.classList.remove('etp-present');
        [...slides, main].forEach((s) => { s.classList.remove('etp-slide-on'); s.style.zoom = ''; });
        bar?.remove();
        bar = null;
        document.removeEventListener('keydown', keys);
        window.removeEventListener('resize', fit);
        if (document.fullscreenElement) document.exitFullscreen?.().catch(() => {});
    }

    // Leaving full screen (the browser's own Esc) ends the presentation too.
    document.addEventListener('fullscreenchange', () => { if (!document.fullscreenElement) stop(); });
    buttons.forEach((b) => b.addEventListener('click', start));
    document.addEventListener('keydown', (e) => {
        if ((e.key === 'p' || e.key === 'P') && !e.ctrlKey && !e.metaKey && !e.altKey && !e.target.closest('input, select, textarea, [contenteditable]')
            && !root.classList.contains('etp-present')) { start(); }
    });
}

initMenus();
initDrawer();
initPageHelp();
initPresent();
initPalette();
initStatus();
initConfirm();
initPickers();

/**
 * The activity bubble, PosInnova's activity widget (layouts/partials/activity):
 * a round button that floats over the page, drags anywhere and snaps to the
 * nearest side; its panel lists what needs you now, what is not finished and
 * what came in today. Polls body.live at the pace the server asks, and less
 * often after a failure. Something new that needs you: a chime (unless the
 * sound is off), vibration on a phone, the tab title flashing and a short
 * peek beside the button; a reminder every 3 minutes while it waits.
 */
function initActivity() {
    const root = document.getElementById('etp-act');
    if (!root) return;
    const $ = (id) => document.getElementById(id);
    const read = (id) => { try { return JSON.parse($(id)?.textContent || 'null'); } catch (e) { return null; } };
    const L = read('etp-act-words') || {};
    const ICONS = read('etp-act-icons') || {};
    const URL_LIST = root.dataset.url;
    const REMIND_MS = 180000, BOX = 68, PEEK_MS = 6000;
    const btn = $('etp-act-btn'), badge = $('etp-act-badge'), panel = $('etp-act-panel'), back = $('etp-act-back'), list = $('etp-act-list'), peek = $('etp-act-peek');
    const esc = (s) => { const d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; };
    const fill = (t, o) => String(t || '').replace(/:(\w+)/g, (m, k) => (o[k] !== undefined ? o[k] : m));
    const ls = { get: (k) => { try { return localStorage.getItem(k); } catch (e) { return null; } }, set: (k, v) => { try { localStorage.setItem(k, v); } catch (e) { /* private mode */ } } };
    const ss = {
        get: (k, d) => { try { const v = sessionStorage.getItem(k); return v === null ? d : JSON.parse(v); } catch (e) { return d; } },
        set: (k, v) => { try { sessionStorage.setItem(k, JSON.stringify(v)); } catch (e) { /* private mode */ } },
    };

    /* ── sound ── */
    const muted = () => ls.get('etp_act_mute') === '1';
    let audio = null, lastChime = ss.get('etp_act_chime', 0);
    function chime() {
        lastChime = Date.now(); ss.set('etp_act_chime', lastChime);
        root.setAttribute('data-chimed', String(lastChime));
        if (muted()) return;
        try {
            audio = audio || new (window.AudioContext || window.webkitAudioContext)();
            if (audio.state === 'suspended') audio.resume();
            [0, 0.35, 0.9, 1.25].forEach((at, i) => {
                const o = audio.createOscillator(), g = audio.createGain(), t = audio.currentTime + at;
                o.type = 'sine'; o.frequency.value = i % 2 ? 660 : 880;
                g.gain.setValueAtTime(0.0001, t); g.gain.exponentialRampToValueAtTime(0.6, t + 0.02); g.gain.exponentialRampToValueAtTime(0.0001, t + 0.3);
                o.connect(g); g.connect(audio.destination); o.start(t); o.stop(t + 0.32);
            });
        } catch (e) { /* no sound on this browser */ }
        try { if (navigator.vibrate && (!navigator.userActivation || navigator.userActivation.hasBeenActive)) navigator.vibrate([300, 150, 300]); } catch (e) { /* ignore */ }
    }
    ['click', 'keydown', 'touchstart'].forEach((ev) => document.addEventListener(ev, () => {
        try { audio = audio || new (window.AudioContext || window.webkitAudioContext)(); if (audio.state === 'suspended') audio.resume(); } catch (e) { /* ignore */ }
    }, { once: true, passive: true }));
    const muteLabel = () => { $('etp-act-mute').textContent = muted() ? L.sound_off : L.sound_on; };
    $('etp-act-mute').addEventListener('click', () => { ls.set('etp_act_mute', muted() ? '0' : '1'); muteLabel(); if (!muted()) chime(); });

    const baseTitle = document.title;
    let flash = null, flashN = 0;
    function titleFlash(n) {
        if (n === flashN) return;
        flashN = n; clearInterval(flash); flash = null; document.title = baseTitle;
        if (!n) return;
        let on = false; const t = fill(L.flash, { n });
        flash = setInterval(() => { on = !on; document.title = on ? t : baseTitle; }, 1000);
    }

    /* ── where it sits (drag, snap, remembered on this device) ── */
    const pos = { right: ls.get('etp_act_right') !== '0', y: parseFloat(ls.get('etp_act_y')) };
    if (!(pos.y >= 0 && pos.y <= 0.95)) pos.y = 0.72;
    const clamp = (v, a, b) => Math.min(Math.max(v, a), b);
    const screenW = () => document.documentElement.clientWidth || window.innerWidth;
    function bounds() {
        const st = document.getElementById('etp-status');
        const sh = st && st.offsetParent !== null ? st.offsetHeight : 0;
        const tb = document.getElementById('etp-titlebar');
        const th = tb && tb.offsetParent !== null ? tb.offsetHeight : 0;
        return { top: 8 + th, bottom: Math.max(8 + th, window.innerHeight - BOX - 8 - sh) };
    }
    function place() {
        const b = bounds();
        root.style.top = clamp(pos.y * window.innerHeight, b.top, b.bottom) + 'px';
        const edge = screenW() < 768 ? 4 : 18;   // off the page's scrollbar on a computer
        // The screen's width, not the page's: a page wider than the phone would put the bubble off screen.
        root.style.left = (pos.right ? screenW() - BOX - edge : edge) + 'px';
        root.style.right = 'auto';
        root.classList.toggle('etp-act-left', !pos.right);
        if (!panel.hidden) placePanel();
    }
    window.addEventListener('resize', place);

    let drag = null, dragged = false;
    btn.addEventListener('pointerdown', (e) => {
        if (e.button) return;
        drag = { x: e.clientX, y: e.clientY, l: root.offsetLeft, t: root.offsetTop, moved: false };
        try { btn.setPointerCapture(e.pointerId); } catch (er) { /* ignore */ }
    });
    btn.addEventListener('pointermove', (e) => {
        if (!drag) return;
        const dx = e.clientX - drag.x, dy = e.clientY - drag.y;
        if (!drag.moved && Math.sqrt(dx * dx + dy * dy) < 6) return;
        drag.moved = true; root.classList.add('etp-act-drag'); hidePeek();
        const b = bounds();
        root.style.left = clamp(drag.l + dx, 0, screenW() - BOX) + 'px';
        root.style.top = clamp(drag.t + dy, b.top, b.bottom) + 'px';
    });
    function endDrag() {
        if (!drag) return;
        if (drag.moved) {
            pos.right = root.offsetLeft + BOX / 2 > screenW() / 2;
            pos.y = clamp(root.offsetTop / window.innerHeight, 0, 0.95);
            ls.set('etp_act_right', pos.right ? '1' : '0'); ls.set('etp_act_y', pos.y.toFixed(4));
            dragged = true; root.classList.remove('etp-act-drag'); place();
        }
        drag = null;
    }
    btn.addEventListener('pointerup', endDrag);
    btn.addEventListener('pointercancel', endDrag);
    btn.addEventListener('click', () => {
        if (dragged) { dragged = false; return; }
        if (panel.hidden) openPanel(); else closePanel();
    });

    /* ── the panel ── */
    const phone = () => screenW() < 768;
    function placePanel() {
        if (phone()) { panel.style.left = panel.style.right = panel.style.top = panel.style.bottom = ''; return; }
        const w = Math.min(360, screenW() - 24), h = panel.offsetHeight || 420;
        const r = root.getBoundingClientRect();
        const left = clamp(pos.right ? r.left - w - 6 : r.right + 6, 12, screenW() - w - 12);
        const top = clamp(r.top + r.height / 2 - h / 2, 12, window.innerHeight - h - 12);
        panel.style.left = left + 'px'; panel.style.top = top + 'px'; panel.style.right = 'auto'; panel.style.bottom = 'auto';
    }
    function openPanel() {
        hidePeek();
        panel.hidden = false; back.hidden = !phone();
        btn.setAttribute('aria-expanded', 'true');
        muteLabel(); placePanel();
        setTimeout(() => { const f = panel.querySelector('.etp-act-go') || $('etp-act-close'); if (f) f.focus(); }, 30);
        poll(true);
    }
    function closePanel(focusBack) {
        if (panel.hidden) return;
        panel.hidden = true; back.hidden = true;
        btn.setAttribute('aria-expanded', 'false');
        if (focusBack !== false) btn.focus();
    }
    $('etp-act-close').addEventListener('click', () => closePanel());
    back.addEventListener('click', () => closePanel(false));
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && !panel.hidden && document.getElementById('etp-palette')?.hidden !== false) closePanel();
    });
    document.addEventListener('pointerdown', (e) => {
        if (panel.hidden || panel.contains(e.target) || root.contains(e.target)) return;
        if (e.target.closest && e.target.closest('#etp-palette, #etp-confirm')) return;
        closePanel(false);
    }, true);
    panel.querySelectorAll('[data-act-close]').forEach((b) => b.addEventListener('click', () => closePanel(false)));
    panel.querySelectorAll('[data-act-print]').forEach((b) => b.addEventListener('click', () => { closePanel(false); setTimeout(() => window.print(), 50); }));

    /* ── the quick actions: folded by default so the list shows first; the choice is remembered ── */
    const qa = $('etp-qa'), qaTog = $('etp-qa-tog');
    if (qa && qaTog) {
        const setOpen = (on) => {
            qa.hidden = !on; qaTog.setAttribute('aria-expanded', on ? 'true' : 'false');
            ls.set('etp_qa_open', on ? '1' : '0');
            if (!panel.hidden) placePanel();
        };
        setOpen(ls.get('etp_qa_open') === '1');
        qaTog.addEventListener('click', () => setOpen(qa.hidden));
    }

    /* ── the reports: open or closed is remembered ── */
    const rep = $('etp-act-rep');
    if (rep) {
        if (ls.get('etp_act_rep') === '1') rep.open = true;
        rep.addEventListener('toggle', () => { ls.set('etp_act_rep', rep.open ? '1' : '0'); if (!panel.hidden) placePanel(); });
    }

    /* ── the list ── */
    const GROUPS = ['now', 'unfinished', 'progress'];
    let items = [];
    function rowHtml(it) {
        if (it.more) {
            return '<a class="etp-act-more" href="' + esc(it.url) + '">' + esc(it.title) + ' →</a>';
        }
        let act = it.url ? '<a class="etp-act-go" href="' + esc(it.url) + '">' + esc(it.action) + '</a>' : '';
        if (it.snooze) {
            act = '<span class="etp-act-acts">' + act + '<button type="button" class="etp-act-later" data-later="' + esc(it.id) + '" title="' + esc(L.snooze_title) + '">' + esc(L.snooze) + '</button></span>';
        }
        const color = /^#[0-9a-f]{6}$/i.test(it.color || '') ? it.color : '#64748b';
        return '<div class="etp-act-row ' + esc(it.group) + (it.snooze ? ' snooze' : '') + '" data-key="' + esc(it.id) + '">'
            + '<span class="etp-act-ic" style="background:' + color + '22;color:' + color + '">' + (ICONS[it.icon] || ICONS['alert-triangle'] || '') + '</span>'
            + '<span class="etp-act-tx"><b>' + esc(it.title) + '</b><small>' + esc(it.text) + '</small></span>'
            + act + '</div>';
    }
    // A reminder put off until tomorrow (this device).
    const today = () => { const d = new Date(); return d.getFullYear() + '-' + (d.getMonth() + 1) + '-' + d.getDate(); };
    const snoozed = () => { try { const m = JSON.parse(ls.get('etp_act_later') || '{}'); return m && typeof m === 'object' ? m : {}; } catch (e) { return {}; } };
    let lastData = null;
    list.addEventListener('click', (e) => {
        const l = e.target.closest('button.etp-act-later');
        if (!l) return;
        const m = snoozed(), t = today();
        Object.keys(m).forEach((k) => { if (m[k] !== t) delete m[k]; });
        m[l.getAttribute('data-later')] = t;
        ls.set('etp_act_later', JSON.stringify(m));
        render(lastData);
    });

    let seen = ss.get('etp_act_seen', []), peekTimer = null;
    function hidePeek() { clearTimeout(peekTimer); peek.hidden = true; }
    function showPeek(it) {
        if (!panel.hidden) return;
        peek.querySelector('b').textContent = it.peek || L.title;
        peek.querySelector('span').textContent = it.title;
        peek.hidden = false;
        clearTimeout(peekTimer); peekTimer = setTimeout(hidePeek, PEEK_MS);
    }
    peek.addEventListener('click', () => { hidePeek(); openPanel(); });

    function render(d) {
        d = d || { items: [] };
        lastData = d;
        const later = snoozed(), t = today();
        const off = (d.items || []).filter((it) => it.snooze && later[it.id] === t);
        items = (d.items || []).filter((it) => off.indexOf(it) < 0);
        const now = items.filter((it) => it.group === 'now' && !it.more);
        // A long list comes cut: the server's own counts are the true ones, less what was put off here.
        const n = Math.max(now.length, (d.needs || 0) - off.filter((it) => it.group === 'now').length);
        const total = Math.max(items.length, (d.total || 0) - off.length);
        root.hidden = false;
        root.classList.toggle('etp-act-hot', n > 0);
        badge.hidden = total === 0;
        badge.textContent = n > 0 ? n : total;
        badge.classList.toggle('hot', n > 0);
        root.setAttribute('data-needs', String(n)); root.setAttribute('data-total', String(total));
        btn.setAttribute('aria-label', L.btn + (n > 0 ? ' · ' + fill(L.btn_needs, { n }) : (total ? ' · ' + fill(L.btn_total, { n: total }) : '')));

        if (!total) {
            list.innerHTML = '<div class="etp-act-empty">' + (ICONS['circle-check'] || '') + esc(L.empty) + '</div>';
        } else {
            let html = '';
            GROUPS.forEach((g) => {
                let rows = '';
                items.forEach((it) => { if (it.group === g) rows += rowHtml(it); });
                if (rows) html += '<div class="etp-act-g ' + g + '">' + esc(L['g_' + g]) + '</div>' + rows;
            });
            list.innerHTML = html;
        }
        if (!panel.hidden) placePanel();

        // Something new that needs you: chime and peek; a reminder while it waits.
        const keys = now.map((it) => it.id);
        const fresh = now.filter((it) => seen.indexOf(it.id) < 0);
        if (fresh.length) { chime(); showPeek(fresh[0]); }
        else if (n && Date.now() - lastChime > REMIND_MS) chime();
        seen = keys; ss.set('etp_act_seen', keys);
        titleFlash(n);
    }

    // The server says how often (30 s while something needs you, 60 s otherwise); a failed or
    // stalled request waits longer each time (up to five minutes).
    let inflight = false, lastPoll = Date.now(), every = 60000, fails = 0;
    const gap = () => (fails ? Math.min(every * Math.pow(2, fails), 300000) : every);
    function poll(force) {
        if (document.hidden || inflight) return;
        if (!force && Date.now() - lastPoll < gap()) return;
        inflight = true; lastPoll = Date.now();
        const ctrl = new AbortController();
        const timer = setTimeout(() => ctrl.abort(), 20000);
        fetch(URL_LIST, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin', signal: ctrl.signal })
            .then((r) => { if (!r.ok || !(r.headers.get('content-type') || '').includes('json')) throw new Error('status'); return r.json(); })
            .then((data) => { fails = 0; if (data && data.poll) every = Math.max(10000, data.poll * 1000); render(data); })
            .catch(() => { fails++; })
            .finally(() => { clearTimeout(timer); inflight = false; });
    }
    window.etpActivityRefresh = () => poll(true);
    window.etpActivityOpen = () => { if (panel.hidden) openPanel(); };

    const first = read('etp-act-first');
    place();
    render(first);
    if (first && first.poll) every = Math.max(10000, first.poll * 1000);
    setInterval(poll, 1000); // checks every second; asks only when gap() has passed
    document.addEventListener('visibilitychange', () => { if (!document.hidden) poll(true); });
    window.addEventListener('focus', () => poll());

    initAsk(root, panel, L);
}

/**
 * "Ask about your …": the AI assistant's chat in the bubble (POST body.ask).
 * The conversation is kept for this tab. window.etpAsk(question) opens it and asks;
 * a button with data-etp-ask="question" anywhere on a page does the same.
 */
function initAsk(root, panel, L) {
    const URL_ASK = root.dataset.ask;
    const view = document.getElementById('etp-ai-view');
    if (!URL_ASK || !view) return;
    const msgs = document.getElementById('etp-ai-msgs'), form = document.getElementById('etp-ai-form');
    const q = document.getElementById('etp-ai-q'), send = document.getElementById('etp-ai-send');
    const KEY = 'etp_ai_chat';
    let busy = false, chat = [];
    try { chat = JSON.parse(sessionStorage.getItem(KEY) || '[]') || []; } catch (e) { chat = []; }
    const save = () => { try { sessionStorage.setItem(KEY, JSON.stringify(chat.slice(-20))); } catch (e) { /* private mode */ } };
    const esc = (s) => { const d = document.createElement('div'); d.textContent = s; return d.innerHTML; };
    const scroll = () => { msgs.scrollTop = msgs.scrollHeight; };
    function bubble(m) {
        const el = document.createElement('div');
        el.className = 'etp-ai-m ' + m.role + (m.err ? ' err' : '');
        // The server's answer is escaped there and carries only <p>, <ul>, <li>, <strong>.
        if (m.role === 'me' || m.err) el.textContent = m.text; else el.innerHTML = m.html;
        if (m.links && m.links.length) {
            const ln = document.createElement('div'); ln.className = 'etp-ai-links';
            m.links.forEach((l) => {
                if (!/^(https?:)?\//.test(l[1] || '')) return;
                const a = document.createElement('a'); a.href = l[1]; a.textContent = l[0] + ' →'; ln.appendChild(a);
            });
            el.appendChild(ln);
        }
        msgs.appendChild(el);
        if (m.follow && m.follow.length) {
            const f = document.createElement('div'); f.className = 'etp-ai-sugg etp-ai-follow';
            m.follow.forEach((t) => { const b = document.createElement('button'); b.type = 'button'; b.className = 'etp-ai-chip'; b.textContent = t; f.appendChild(b); });
            msgs.appendChild(f);
        }
    }
    function draw() {
        msgs.querySelectorAll('.etp-ai-m, .etp-ai-follow').forEach((x) => x.remove());
        document.getElementById('etp-ai-sugg').hidden = chat.length > 0;
        msgs.querySelector('.etp-ai-intro').hidden = chat.length > 0;
        chat.forEach(bubble);
        scroll();
    }
    const title = document.getElementById('etp-act-title'), title0 = title.textContent;
    function show() {
        panel.classList.add('etp-ai-on'); view.hidden = false; title.textContent = L.chat_title;
        draw(); setTimeout(() => q.focus(), 30);
    }
    function hide() { panel.classList.remove('etp-ai-on'); view.hidden = true; title.textContent = title0; }
    const setLeft = (n) => { if (typeof n === 'number') document.getElementById('etp-ai-left').textContent = String(L.left).replace(':n', n); };
    function ask(text) {
        text = (text || '').trim();
        if (!text || busy) return;
        busy = true; send.disabled = true;
        chat.push({ role: 'me', text }); save(); draw();
        const wait = document.createElement('div'); wait.className = 'etp-ai-m ai etp-ai-wait';
        wait.innerHTML = '<span class="etp-ai-dots"><i></i><i></i><i></i></span> ' + esc(L.thinking);
        msgs.appendChild(wait); scroll();
        // The last three exchanges, and the page the question is asked from.
        const history = [];
        for (let k = 0; k < chat.length - 1; k++) {
            if (chat[k].role === 'me' && chat[k + 1] && chat[k + 1].role === 'ai' && !chat[k + 1].err) history.push({ q: chat[k].text, a: chat[k + 1].text });
        }
        const done = (r) => {
            busy = false; send.disabled = false;
            wait.remove();
            if (r && r.ok) chat.push({ role: 'ai', html: r.html, text: r.text, links: r.links || [], follow: r.follow_up || [] });
            else chat.push({ role: 'ai', err: true, text: (r && r.message) || L.network });
            if (r) setLeft(r.left);
            save(); draw();
        };
        const ctrl = new AbortController();
        const timer = setTimeout(() => ctrl.abort(), 60000);
        fetch(URL_ASK, {
            method: 'POST',
            credentials: 'same-origin',
            signal: ctrl.signal,
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '' },
            body: JSON.stringify({ question: text, page: document.title, url: location.pathname + location.search, history: history.slice(-3) }),
        }).then((r) => r.json().catch(() => null)).then(done).catch(() => done(null)).finally(() => clearTimeout(timer));
    }
    document.getElementById('etp-ai-open').addEventListener('click', show);
    document.getElementById('etp-ai-back').addEventListener('click', hide);
    document.getElementById('etp-ai-new').addEventListener('click', () => { chat = []; save(); draw(); q.focus(); });
    form.addEventListener('submit', (e) => { e.preventDefault(); const t = q.value; q.value = ''; ask(t); });
    q.addEventListener('keydown', (e) => { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); form.requestSubmit(); } });
    msgs.addEventListener('click', (e) => { const c = e.target.closest && e.target.closest('.etp-ai-chip'); if (c) ask(c.textContent); });
    window.etpAsk = (text) => { if (window.etpActivityOpen) window.etpActivityOpen(); show(); if (text) ask(text); };
    document.addEventListener('click', (e) => {
        const b = e.target.closest && e.target.closest('[data-etp-ask]');
        if (b) { e.preventDefault(); window.etpAsk(b.getAttribute('data-etp-ask')); }
    });
}

initActivity();
