// Chart widgets (monitoring, overview sparklines) draw with Chart.js, which
// wire-core does not ship on its own.
import Chart from 'chart.js/auto';

window.Chart = Chart;

// The file manager's editor (CodeMirror 6, Prettier on demand).
import './code-ide';

// The browser tab names the page ("Weby · WSPanel"), not just the panel: the
// pages set their heading, and the layout has no other way to learn it.
const brand = document.title || 'WSPanel';
const nameTab = () => {
    const heading = document.querySelector('main h1');
    const text = heading ? heading.textContent.replace(/\s+/g, ' ').trim() : '';
    document.title = text && text !== brand ? `${text} · ${brand}` : brand;
};
document.addEventListener('DOMContentLoaded', nameTab);
document.addEventListener('livewire:navigated', nameTab);

// A tag field (addresses, domains, witnesses) keeps only what Enter or a comma
// turned into a tag: text typed and left there was dropped on save without a
// word, and a pasted list became one tag. Leaving the field or Enter makes a
// tag of each value; none of the panel's tags holds a space or a comma.
const keepTyped = (input) => {
    const field = input.closest?.('[x-data^="wireTagsInput"]');
    if (! field || ! input.matches('input[x-model="input"]')) return false;
    const values = input.value.split(/[\s,;]+/).filter(Boolean);
    const tags = window.Alpine?.$data(field);
    // While suggestions are offered, the click that leaves the field may be
    // choosing one of them.
    if (! tags || ! values.length || tags.showDropdown) return false;
    values.forEach((value) => tags.addTag(value));
    return true;
};
document.addEventListener('focusout', (event) => keepTyped(event.target));
document.addEventListener('keydown', (event) => {
    if (event.key === 'Enter' && keepTyped(event.target)) {
        event.preventDefault();
        event.stopPropagation();
    }
}, true);

// While the server is restarting or the mirror takes over, the proxy answers
// with an empty 502: Livewire would open an empty window for each of them. A
// failed request is told in a sentence instead, once for a burst of them.
// (With debugging on, Laravel's own error page is still shown.)
let failureTold = 0;
document.addEventListener('livewire:init', () => {
    window.Livewire.interceptRequest(({ onError }) => {
        onError(({ response, preventDefault }) => {
            const texts = document.getElementById('wspanel-request-failed')?.dataset;
            if (response.status < 500 || ! texts || ! window.wireToast) return;
            const away = [502, 503, 504].includes(response.status);
            if (! away && texts.debug === '1') return;
            preventDefault();
            if (Date.now() - failureTold < 10000) return;
            failureTold = Date.now();
            window.wireToast[away ? 'warning' : 'error'](away ? texts.away : texts.error);
        });
    });
});

// The page follows the server by itself: components with StaysCurrent (and the
// lists) read their state again. Not while somebody works in it: a dialog is
// open, a field has the focus, text is selected, or nobody looks at the tab.
const EVERY = 20000;
let lastTick = Date.now();
const busy = () => document.hidden
    || [...document.querySelectorAll('[role="dialog"]')].some((dialog) => dialog.checkVisibility())
    || document.activeElement?.matches('input:not([type=checkbox]):not([type=radio]), textarea, select, [contenteditable="true"]')
    || String(window.getSelection?.() ?? '') !== '';
const tick = () => {
    if (! window.Livewire || Date.now() - lastTick < EVERY || busy()) return;
    lastTick = Date.now();
    window.Livewire.dispatch('page-tick');
};
setInterval(tick, 2000);
document.addEventListener('visibilitychange', tick);
document.addEventListener('livewire:navigated', () => { lastTick = Date.now(); });

// What somebody unfolded stays unfolded when the page is drawn anew.
document.addEventListener('livewire:init', () => {
    window.Livewire.hook('morph.updating', ({ el, toEl }) => {
        if (el.tagName === 'DETAILS' && toEl.tagName === 'DETAILS') toEl.toggleAttribute('open', el.open);
    });
});

// A row of tabs wider than the page (app.css draws no scrollbar for it): the
// open tab is scrolled into sight, and a mouse wheel moves the row sideways
// until its end, then the page again.
const TABS = 'nav.overflow-x-auto, [role="tablist"].overflow-x-auto';
const showOpenTab = () => document.querySelectorAll(TABS).forEach((row) => {
    const tab = row.querySelector('[aria-current], [aria-selected="true"]');
    if (! tab || row.scrollWidth <= row.clientWidth) return;
    const [r, t] = [row.getBoundingClientRect(), tab.getBoundingClientRect()];
    if (t.left < r.left + 32 || t.right > r.right - 32) row.scrollLeft += t.left + t.width / 2 - r.left - r.width / 2;
});
document.addEventListener('DOMContentLoaded', showOpenTab);
document.addEventListener('livewire:navigated', showOpenTab);
document.addEventListener('wheel', (event) => {
    const row = event.target.closest?.(TABS);
    if (! row || event.ctrlKey || event.shiftKey || Math.abs(event.deltaX) > Math.abs(event.deltaY)) return;
    const was = row.scrollLeft;
    row.scrollLeft += event.deltaMode === 1 ? event.deltaY * 16 : event.deltaY;
    if (row.scrollLeft !== was) event.preventDefault();
}, { passive: false });
