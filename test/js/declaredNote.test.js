import { test } from 'node:test';
import assert from 'node:assert/strict';
import { declaredNote, DECLARED_TEXT } from '../../asset/js/core/declaredNote.js';

test('no declared origin, no note (an old or a model-only proposal)', () => {
  assert.equal(declaredNote(undefined), null);
  assert.equal(declaredNote(null), null);
  assert.equal(declaredNote({}), null);
  assert.equal(declaredNote({ source: 'model' }), null);
});

test('a package proposal says so, with nothing unresolved', () => {
  assert.deepEqual(declaredNote({ source: 'package', unresolved: [] }), { text: DECLARED_TEXT, unresolved: [] });
  assert.equal(DECLARED_TEXT, 'Anclaje curricular tomado del paquete eXeLearning (iDevice LOMLOE); no se ha usado IA para él.');
});

test('unresolved codes are grouped by kind, in a fixed order, translated', () => {
  const note = declaredNote({
    source: 'package',
    unresolved: [
      { kind: 'criterion', value: 'C2' },
      { kind: 'knowledge', value: 'K1' },
      { kind: 'criterion', value: 'C1' },
      { kind: 'course', value: '7º ESO' },
      { kind: 'unknown', value: 'X' },
      { kind: 'knowledge', value: 42 },
    ],
  }, (text) => `[${text}]`);
  assert.equal(note.text, `[${DECLARED_TEXT}]`);
  assert.deepEqual(note.unresolved, [
    { kindLabel: '[Curso]', values: ['7º ESO'] },
    { kindLabel: '[Saberes básicos]', values: ['K1'] },
    { kindLabel: '[Criterios de evaluación]', values: ['C2', 'C1'] },
  ]);
});
