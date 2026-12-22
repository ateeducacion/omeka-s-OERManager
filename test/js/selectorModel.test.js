import { test } from 'node:test';
import assert from 'node:assert/strict';
import { COURSE, SUBJECT, TEACHES, ASSESSES, createState, learnTrees, placement, checkLeaf, addSubjectOnly } from '../../asset/js/core/alignmentTree.js';
import { STAGE, browseKey } from '../../asset/js/core/curriculumBrowse.js';
import {
    listResults, stageOfCourse, markedStages, startPoint, barRows, subjectRows, selectedGroups, selectedCount
} from '../../asset/js/core/selectorModel.js';

const lists = {
    [browseKey(STAGE, '')]: { status: 'loaded', results: [{ id: 1, title: 'Educación Primaria' }, { id: 2, title: 'Educación Secundaria Obligatoria' }] },
    [browseKey(COURSE, '1')]: { status: 'loaded', results: [{ id: 15, title: '5º Primaria', parentId: 1 }, { id: 16, title: '6º Primaria', parentId: 1 }] },
    [browseKey(COURSE, '2')]: { status: 'loaded', results: [{ id: 21, title: '1º ESO', parentId: 2 }] },
    [browseKey(SUBJECT, '15')]: { status: 'loaded', results: [
        { id: 150, title: 'Matemáticas · 5º Primaria', parentId: 15, parentTitle: '5º Primaria' },
        { id: 151, title: 'Conocimiento del Medio · 5º Primaria', parentId: 15, parentTitle: '5º Primaria' }
    ] }
};

const leaf = (id, subjectId, courseId) => ({ id, title: 'L' + id, subjectId, subjectTitle: 'S', courseId, courseTitle: 'C' });

test('las listas cacheadas se leen por dimensión y padre', () => {
    assert.equal(listResults(lists, COURSE, '1').length, 2);
    assert.deepEqual(listResults(lists, SUBJECT, '99'), []);
});

test('la etapa de un curso sale de las listas de cursos', () => {
    assert.equal(stageOfCourse(lists, '16'), '1');
    assert.equal(stageOfCourse(lists, '21'), '2');
    assert.equal(stageOfCourse(lists, '99'), null);
});

/** Review Focus 1. */
test('las etapas con algo del REA llevan marca', () => {
    let state = checkLeaf(createState({}), ASSESSES, leaf(500, '160', '16'));
    state = checkLeaf(state, ASSESSES, leaf(600, '210', '21'));
    assert.deepEqual([...markedStages(lists, state)].sort(), ['1', '2']);
});

/** Review Focus 4. */
test('el punto de partida: primer curso del REA, o nada', () => {
    assert.deepEqual(startPoint(createState({}), lists), { stage: null, course: null });
    const state = createState({ [COURSE]: [{ id: 21, title: '1º ESO' }, { id: 15, title: '5º Primaria' }] });
    assert.deepEqual(startPoint(state, lists), { stage: '2', course: '21' });
});

test('los botones de barra marcan el actual y los que tienen algo', () => {
    const rows = barRows(listResults(lists, COURSE, '1'), '15', new Set(['16']));
    assert.deepEqual(rows.map((r) => [r.id, r.name, r.on, r.marked]), [['15', '5º Primaria', true, false], ['16', '6º Primaria', false, true]]);
});

/** Review Focus 2 and 3. */
test('la columna de materias: nombre corto, contador, IA, elegida y filtro sin acentos', () => {
    let state = learnTrees(createState({}), { trees: [] });
    state = checkLeaf(state, ASSESSES, leaf(500, '151', '15'), { ai: true });
    const rows = subjectRows(listResults(lists, SUBJECT, '15'), state, '150', '');
    assert.deepEqual(rows.map((r) => [r.id, r.name, r.on, r.count, r.ai, r.chosen]), [
        ['150', 'Matemáticas', true, 0, false, false],
        ['151', 'Conocimiento del Medio', false, 1, true, true]
    ]);
    assert.deepEqual(subjectRows(listResults(lists, SUBJECT, '15'), state, null, 'matematicas').map((r) => r.id), ['150']);
});

/** Review Focus 5. */
test('«Seleccionados» agrupa curso → materia → hojas, con la materia sin hojas', () => {
    let state = checkLeaf(createState({}), ASSESSES, leaf(500, '151', '15'));
    state = checkLeaf(state, TEACHES, leaf(501, '151', '15'));
    state = addSubjectOnly(state, { id: 150, title: 'Matemáticas · 5º Primaria' }, { id: 15, title: '5º Primaria' });
    const loaded = { ...state, loaded: { 150: true, 151: true } };
    const groups = selectedGroups(placement(loaded));
    assert.equal(groups.length, 1);
    assert.equal(groups[0].title, 'C');
    const [medio, mates] = groups[0].subjects;
    assert.deepEqual(medio.leaves.map((l) => [l.kind, l.id]), [['C', '500'], ['S', '501']]);
    assert.equal(mates.only, true);
    assert.equal(selectedCount(loaded), 3);
});

/** Final review of 2b, I3: an empty list says why. */
test('una lista vacía dice si carga, falla, no tiene nada o el filtro no encuentra', async () => {
    const { listMessage } = await import('../../asset/js/core/selectorModel.js');
    assert.equal(listMessage(undefined, 0, ''), 'Cargando…');
    assert.equal(listMessage({ status: 'loading', results: [] }, 0, ''), 'Cargando…');
    assert.equal(listMessage({ status: 'error', results: [] }, 0, ''), 'No se pudo cargar.');
    assert.equal(listMessage({ status: 'loaded', results: [] }, 0, ''), 'Sin elementos.');
    assert.equal(listMessage({ status: 'loaded', results: [{ id: 1 }] }, 0, 'xyz'), 'Ninguna coincide con el filtro.');
    assert.equal(listMessage({ status: 'loaded', results: [{ id: 1 }] }, 1, ''), '');
});
