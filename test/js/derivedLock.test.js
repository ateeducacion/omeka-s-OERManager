import { test } from 'node:test';
import assert from 'node:assert/strict';
import { applyLocks, isReaForm, DERIVED, LOCKED, REA_CLASS } from '../../asset/js/derived-lock.js';

// Minimal doubles of Omeka's item form (see the docblock of derived-lock.js):
// no DOM in `node --test`, so each double answers only the selectors used.
function classList() {
  const set = new Set();
  return { add: (c) => set.add(c), remove: (c) => set.delete(c), contains: (c) => set.has(c) };
}

function note() {
  return { className: '', textContent: '', removed: false, remove() { this.removed = true; } };
}

function field() {
  const notes = [];
  const textarea = { readOnly: false, attrs: {}, setAttribute(k, v) { this.attrs[k] = v; }, removeAttribute(k) { delete this.attrs[k]; } };
  const inputs = {
    insertBefore(p) { notes.push(p); },
    querySelector: () => notes.find((p) => !p.removed) || null,
    firstChild: null,
  };
  const f = {
    attrs: {},
    listeners: [],
    classList: classList(),
    textarea,
    notes,
    ownerDocument: { createElement: () => note() },
    getAttribute(k) { return this.attrs[k] ?? null; },
    setAttribute(k, v) { this.attrs[k] = v; },
    addEventListener(type, fn, capture) { this.listeners.push({ type, fn, capture }); },
    querySelector: (sel) => (sel === '.inputs' ? inputs : null),
    querySelectorAll: (sel) => (sel.startsWith('textarea') ? [textarea] : notes.filter((p) => !p.removed)),
  };
  return f;
}

function form(classTerm, fields) {
  const lis = Object.fromEntries(Object.keys(DERIVED).map((term) => [term, { hidden: false }]));
  return {
    lis,
    querySelector: () => ({ selectedOptions: [{ getAttribute: () => classTerm }] }),
    querySelectorAll(sel) {
      const term = /data-property-term="([^"]+)"/.exec(sel)[1];
      if (sel.startsWith('#property-selector')) {
        return [lis[term]];
      }
      return fields[term] ? [fields[term]] : [];
    },
  };
}

test('the two derived terms are the seal and the stage subject', () => {
  assert.deepEqual(Object.keys(DERIVED), ['schema:additionalType', 'lrmi:educationalAlignment']);
  assert.equal(REA_CLASS, 'lrmi:LearningResource');
});

test('isReaForm reads the data-term of the chosen class', () => {
  assert.equal(isReaForm(form('lrmi:LearningResource', {})), true);
  assert.equal(isReaForm(form('dctype:Text', {})), false);
  assert.equal(isReaForm({ querySelector: () => null }), false);
});

test('a REA form locks both fields, explains them and hides them from the property selector', () => {
  const seal = field();
  const subject = field();
  const doc = form(REA_CLASS, { 'schema:additionalType': seal, 'lrmi:educationalAlignment': subject });
  assert.equal(applyLocks(doc, (t) => `[${t}]`), 2);
  assert.ok(seal.classList.contains(LOCKED));
  assert.equal(seal.textarea.readOnly, true);
  assert.equal(seal.notes.length, 1);
  assert.equal(seal.notes[0].textContent, `[${DERIVED['schema:additionalType']}]`);
  assert.equal(doc.lis['schema:additionalType'].hidden, true);
  assert.equal(doc.lis['lrmi:educationalAlignment'].hidden, true);
});

test('applying again changes nothing: one note, one click guard', () => {
  const seal = field();
  const doc = form(REA_CLASS, { 'schema:additionalType': seal });
  applyLocks(doc);
  applyLocks(doc);
  assert.equal(seal.notes.length, 1);
  assert.equal(seal.listeners.length, 1);
  assert.equal(seal.listeners[0].capture, true);
});

test('the click guard stops the field controls only while locked, never collapse', () => {
  const seal = field();
  applyLocks(form(REA_CLASS, { 'schema:additionalType': seal }));
  const click = (matchesCollapse) => {
    const calls = [];
    seal.listeners[0].fn({
      target: { closest: () => ({ matches: () => matchesCollapse }) },
      preventDefault: () => calls.push('prevent'),
      stopImmediatePropagation: () => calls.push('stop'),
    });
    return calls;
  };
  assert.deepEqual(click(false), ['prevent', 'stop'], 'remove, add, visibility');
  assert.deepEqual(click(true), [], 'collapse still works');
  seal.classList.remove(LOCKED);
  assert.deepEqual(click(false), [], 'unlocked');
});

test('changing the class away from REA unlocks the field', () => {
  const seal = field();
  applyLocks(form(REA_CLASS, { 'schema:additionalType': seal }));
  const other = form('dctype:Text', { 'schema:additionalType': seal });
  assert.equal(applyLocks(other), 0);
  assert.equal(seal.classList.contains(LOCKED), false);
  assert.equal(seal.textarea.readOnly, false);
  assert.equal(seal.notes.filter((p) => !p.removed).length, 0);
  assert.equal(other.lis['schema:additionalType'].hidden, false);
});
