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
// word. Leaving the field makes it a tag. Not while suggestions are offered:
// the click that leaves the field may be choosing one of them.
document.addEventListener('focusout', (event) => {
    const field = event.target.closest?.('[x-data^="wireTagsInput"]');
    if (! field || ! event.target.matches('input[x-model="input"]') || ! event.target.value.trim()) return;
    const tags = window.Alpine?.$data(field);
    if (tags && ! tags.showDropdown) tags.addTag(tags.input);
});
