import { test } from 'node:test';
import assert from 'node:assert/strict';
import { normalizeSuggestions, suggestionRows, MAX_SUGGESTIONS } from '../../asset/js/core/aiSuggestions.js';

test('suggestions are knowledge and criteria ids, as strings, unique, at most 10', () => {
  assert.deepEqual(normalizeSuggestions(undefined), {});
  assert.deepEqual(normalizeSuggestions(null), {});
  assert.deepEqual(normalizeSuggestions({
    'lrmi:teaches': [7, '8', 7, 0, -3, 'x', null],
    'lrmi:assesses': 'nope',
    'schema:about': [5],
  }), { 'lrmi:teaches': ['7', '8'] });
  const many = normalizeSuggestions({ 'lrmi:assesses': Array.from({ length: 15 }, (_, i) => i + 1) });
  assert.equal(MAX_SUGGESTIONS, 10);
  assert.deepEqual(many['lrmi:assesses'], ['1', '2', '3', '4', '5', '6', '7', '8', '9', '10']);
});

const nodes = [
  { id: '1', notation: 'A', title: 'Bloque A', definition: '', selectable: false, checked: false, children: [
    { id: '11', notation: 'A.1', title: 'Saber uno', definition: 'Definición uno', selectable: true, checked: false, children: [
      { id: '111', notation: 'A.1.1', title: 'Saber hondo', definition: '', selectable: true, checked: true, children: [] },
    ] },
    { id: '12', notation: 'A.2', title: 'Saber dos', definition: '', selectable: true, checked: false, children: [] },
  ] },
];

test('rows keep the suggestion order, only for leaves of this tree, with their check state', () => {
  assert.deepEqual(suggestionRows(nodes, ['12', '999', '111', '11', '1']), [
    { id: '12', title: 'Saber dos', notation: 'A.2', text: 'Saber dos', checked: false },
    { id: '111', title: 'Saber hondo', notation: 'A.1.1', text: 'Saber hondo', checked: true },
    { id: '11', title: 'Saber uno', notation: 'A.1', text: 'Definición uno', checked: false },
  ]);
});

test('no suggestions or no tree, no rows', () => {
  assert.deepEqual(suggestionRows(nodes, []), []);
  assert.deepEqual(suggestionRows([], ['11']), []);
  assert.deepEqual(suggestionRows(undefined, undefined), []);
});
