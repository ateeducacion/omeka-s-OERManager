import { test } from 'node:test';
import assert from 'node:assert/strict';
import { start } from '../../asset/js/statsMain.js';

function select(value, values = []) {
    const listeners = [];
    return {
        value,
        options: values.map((v) => ({ value: v, disabled: false })),
        addEventListener: (type, fn) => listeners.push(fn),
        change(next) { this.value = next; listeners.forEach((fn) => fn()); }
    };
}
const page = (elements, current = null) => ({ getElementById: (id) => elements[id] ?? null, querySelector: () => current });

test('en una pantalla estrecha se ve la pestaña abierta', () => {
    let shown = 0;
    start(page({}, { scrollIntoView: () => { shown += 1; } }));
    assert.equal(shown, 1);
});

test('elegir un año envía el formulario', () => {
    const year = select('');
    let sent = 0;
    year.form = { submit: () => { sent += 1; } };
    start(page({ 'oer-stats-year': year }));
    year.change('2026');
    assert.equal(sent, 1);
});

test('un dato no se puede cruzar consigo mismo', () => {
    const a = select('materia', ['etapa', 'materia', 'licencia']);
    const b = select('licencia', ['etapa', 'materia', 'licencia']);
    start(page({ 'oer-stats-cross-a': a, 'oer-stats-cross-b': b }));
    const off = (s) => s.options.filter((o) => o.disabled).map((o) => o.value);
    assert.deepEqual([off(a), off(b)], [['licencia'], ['materia']]);
    a.change('etapa');
    assert.deepEqual(off(b), ['etapa']);
});
