import test from 'node:test';
import assert from 'node:assert/strict';
import { pendingAxes, subjectsKey } from '../../asset/js/core/axisSuggestions.js';

const rows = [{ id: 5, title: 'Ciencias' }, { id: 6, title: 'Artes' }];

test('an axis already chosen is not suggested, whatever the type of its id', () => {
  assert.deepEqual(pendingAxes(rows, ['5']).map((a) => a.id), [6]);
  assert.deepEqual(pendingAxes(rows, [5, 6]), []);
});

test('with three axes chosen nothing is suggested: it could not be added', () => {
  assert.deepEqual(pendingAxes(rows, [1, 2, 3]), []);
});

test('no answer yet suggests nothing', () => {
  assert.deepEqual(pendingAxes(null, []), []);
});

test('the same subjects in another order are the same question', () => {
  assert.equal(subjectsKey(['81', 80, 80]), subjectsKey([80, 81]));
  assert.equal(subjectsKey([]), '');
});
