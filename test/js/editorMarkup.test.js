import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

/**
 * TASK-065 B8: the admin's style.css styles bare `header` (fixed 18.75%
 * sidebar, 100vh) and `footer` (18.75% left margin, right-aligned 12px), so
 * the editor must not build them: they would inherit the admin's page layout.
 */
test('el editor no crea <header> ni <footer> sueltos', () => {
    const js = readFileSync(new URL('../../asset/js/ui/alignmentEditor.js', import.meta.url), 'utf8');
    assert.ok(!/\$\('<header>'\)/.test(js), 'no $(\'<header>\')');
    assert.ok(!/\$\('<footer>'\)/.test(js), 'no $(\'<footer>\')');
});

const editorJs = readFileSync(new URL('../../asset/js/ui/alignmentEditor.js', import.meta.url), 'utf8');

/** TASK-090 part 2b: the navigator is the LOMLOE-style selector. */
test('el editor construye barras, columna de materias y «Seleccionados»', () => {
    ['oer-ae-bars', 'oer-ae-subjects-col', 'oer-ae-selected', 'oer-ae-subject-filter', 'oer-align-add-only']
        .forEach((cls) => assert.ok(editorJs.includes(`'${cls}'`) || editorJs.includes(` ${cls}`) || editorJs.includes(`${cls} `), cls));
    assert.ok(!editorJs.includes('oer-align-course-search'), 'no course search box any more');
});

test('marcar y desmarcar pasan por la derivación', () => {
    assert.match(editorJs, /checkLeaf\(/);
    assert.match(editorJs, /uncheckLeaf\(/);
    assert.match(editorJs, /dropSubject\(/);
    assert.ok(!/setLeaf\(/.test(editorJs), 'the editor no longer calls setLeaf directly');
});

/** Final review of 2b. */
test('el filtro de hojas sirve también para una materia no elegida (I1)', () => {
    const handler = editorJs.slice(editorJs.indexOf("'.oer-align-editor .oer-align-filter'"));
    assert.match(handler.slice(0, 900), /detailSubject\(/);
});

test('los botones de barra y de «Seleccionados» conservan el foco (I2)', () => {
    assert.match(editorJs, /domId\(\$panel, \['pill', dimension, row\.id\]\)/);
    assert.match(editorJs, /domId\(\$panel, \['sel', /);
});

test('el punto de partida no depende de que carguen todas las etapas (I4)', () => {
    const fn = editorJs.slice(editorJs.indexOf('function loadStages'), editorJs.indexOf('function ensureStart'));
    assert.ok(!/left/.test(fn), 'no all-or-nothing counter');
    assert.match(fn, /ensureStart\(\$panel\)/);
});

test('al abrir, el foco va a la etapa activa si la hay (M1)', () => {
    const js = readFileSync(new URL('../../asset/js/ui/drawerDetails.js', import.meta.url), 'utf8');
    assert.match(js, /querySelector\('\.oer-ae-pill\[aria-pressed="true"\]'\)\s*\|\|/);
});
