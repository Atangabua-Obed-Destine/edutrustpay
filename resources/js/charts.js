/**
 * The hover layer of the console's charts (resources/views/components/chart.blade.php):
 * a tooltip that follows the pointer over each month or facility, and a legend
 * that hides and shows a series. The chart itself is drawn on the server, so
 * it is there, and prints, with or without this.
 */

let tip = null;

function tipEl() {
    if (!tip) {
        tip = document.createElement('div');
        tip.className = 'etp-tip';
        tip.setAttribute('role', 'tooltip');
        document.body.appendChild(tip);
    }
    return tip;
}

function place(e) {
    const t = tipEl();
    const pad = 14;
    let x = e.clientX + pad;
    let y = e.clientY + pad;
    const r = t.getBoundingClientRect();
    if (x + r.width > window.innerWidth - 8) x = e.clientX - r.width - pad;
    if (y + r.height > window.innerHeight - 8) y = e.clientY - r.height - pad;
    t.style.left = x + 'px';
    t.style.top = y + 'px';
}

function initCharts() {
    document.querySelectorAll('svg.etp-chart').forEach((svg) => {
        // The tooltip says it now: the browser's own would say it twice.
        svg.querySelectorAll('g[data-tip] > title').forEach((t) => t.remove());

        svg.addEventListener('mouseover', (e) => {
            const g = e.target.closest('g[data-tip]');
            if (!g) return;
            const t = tipEl();
            const [head, ...rest] = g.dataset.tip.split('\n');
            t.textContent = '';
            const strong = document.createElement('strong');
            strong.textContent = head;
            t.appendChild(strong);
            const hidden = new Set([...(svg.closest('[data-etp-chart]')?.querySelectorAll('.etp-legend button[aria-pressed="false"]') || [])].map((b) => b.textContent.trim()));
            rest.filter((line) => ![...hidden].some((name) => line.startsWith(name + ':'))).forEach((line) => t.appendChild(document.createTextNode('\n' + line)));
            t.classList.add('on');
            place(e);
        });
        svg.addEventListener('mousemove', (e) => { if (tip?.classList.contains('on')) place(e); });
        svg.addEventListener('mouseleave', () => tip?.classList.remove('on'));
    });

    document.querySelectorAll('[data-etp-chart] .etp-legend button').forEach((button) => {
        button.addEventListener('click', () => {
            const chart = button.closest('[data-etp-chart]');
            const on = button.getAttribute('aria-pressed') !== 'false';
            // Never hide the last one: an empty chart says nothing.
            if (on && chart.querySelectorAll('.etp-legend button[aria-pressed="true"]').length === 1) return;
            button.setAttribute('aria-pressed', on ? 'false' : 'true');
            chart.querySelectorAll(`svg [data-s="${button.dataset.s}"]`).forEach((el) => el.classList.toggle('etp-off', on));
        });
    });
}

/** Tabs over pre-drawn panels: [data-etp-tabs] > [data-tab] buttons, [data-panel] panels. */
function initTabs() {
    document.querySelectorAll('[data-etp-tabs]').forEach((box) => {
        const buttons = box.querySelectorAll('[data-tab]');
        buttons.forEach((button) => button.addEventListener('click', () => {
            buttons.forEach((b) => b.setAttribute('aria-selected', b === button ? 'true' : 'false'));
            box.querySelectorAll('[data-panel]').forEach((panel) => { panel.hidden = panel.dataset.panel !== button.dataset.tab; });
        }));
    });
}

initCharts();
initTabs();
