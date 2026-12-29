import { test } from 'node:test';
import assert from 'node:assert/strict';
import { heatLevel, visibleCoverage, renderHeatmap } from '../../../asset/js/stats/heatmap.js';

// Shape of CoverageMatrix::build(): columns 1º Primaria, 1º ESO, 2º ESO.
const coverage = {
    stages: [{ id: 2, label: 'Primaria', span: 1 }, { id: 3, label: 'ESO', span: 2 }],
    columns: [
        { id: 20, label: '1º Primaria', stageId: 2 },
        { id: 30, label: '1º ESO', stageId: 3 },
        { id: 31, label: '2º ESO', stageId: 3 }
    ],
    rows: [
        { label: 'Educación física', cells: [null, 0, 2] },
        { label: 'Matemáticas', cells: [7, null, 1] },
        { label: 'Solo primaria', cells: [3, null, null] }
    ],
    unplaced: 0
};

test('heatLevel: tramos fijos, iguales en toda la página (TASK-115)', () => {
    assert.equal(heatLevel(null), null);
    assert.equal(heatLevel(0), 0);
    const levels = [1, 2, 4, 5, 9, 10, 3000].map(heatLevel);
    assert.deepEqual(levels, [1, 2, 2, 3, 3, 4, 4]);
});

test('visibleCoverage sin etapa devuelve la matriz tal cual', () => {
    assert.equal(visibleCoverage(coverage, ''), coverage);
    assert.equal(visibleCoverage(coverage, null), coverage);
});

test('visibleCoverage deja las columnas de la etapa y quita las filas que quedan sin celdas', () => {
    const eso = visibleCoverage(coverage, '3');
    assert.deepEqual(eso.columns.map((c) => c.id), [30, 31]);
    assert.deepEqual(eso.rows.map((r) => r.label), ['Educación física', 'Matemáticas']);
    assert.deepEqual(eso.rows[1].cells, [null, 1]);
    assert.deepEqual(eso.stages, [{ id: 3, label: 'ESO', span: 2 }]);
});

test('renderHeatmap: cabecera de dos niveles con etapas y cursos en el orden recibido', () => {
    const html = renderHeatmap(coverage);
    assert.match(html, /colspan="2" class="oer-heat-stage">ESO</);
    assert.ok(html.indexOf('1º Primaria') < html.indexOf('1º ESO'));
    assert.ok(html.indexOf('1º ESO') < html.indexOf('2º ESO'));
});

test('renderHeatmap distingue n/a, hueco (0) y conteo sin depender del color', () => {
    const html = renderHeatmap(coverage);
    assert.match(html, /class="oer-heat-na"[^>]*><span aria-hidden="true">·<\/span><span class="oer-visually-hidden">No existe en este curso</);
    assert.match(html, /class="oer-heat-gap"[^>]*>0</);
    assert.match(html, /class="oer-heat-3" title="Matemáticas · 1º Primaria: 7 recursos educativos">7</);
    assert.match(html, /title="Matemáticas · 2º ESO: 1 recurso educativo">1</); // TASK-089: singular
});

test('renderHeatmap escapa etiquetas y no falla vacío', () => {
    const html = renderHeatmap({ ...coverage, rows: [{ label: '<script>', cells: [1, null, null] }] });
    assert.doesNotMatch(html, /<script>/);
    assert.match(renderHeatmap({ stages: [], columns: [], rows: [] }), /oer-stats-empty/);
});
