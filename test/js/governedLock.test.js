import { test } from 'node:test';
import assert from 'node:assert/strict';
import { lockVisibility, NOTE } from '../../asset/js/governed-lock.js';

// Mirrors Omeka's markup (spec §17.4): the toggle anchor is the previous
// sibling of the hidden o:is_public input.
function element(name, extra = {}) {
  return {
    name,
    attrs: {},
    listeners: [],
    setAttribute(k, v) { this.attrs[k] = v; },
    addEventListener(type, fn, capture) { this.listeners.push({ type, fn, capture }); },
    ...extra,
  };
}

test('locks the item and media visibility controls of a governed REA', () => {
  const toggle = element('a');
  const itemInput = element('o:is_public', { previousElementSibling: toggle });
  const mediaInput = element('o:media[0][o:is_public]', { previousElementSibling: null });
  const root = { querySelectorAll: () => [itemInput, mediaInput] };

  assert.equal(lockVisibility(root), 2);
  assert.equal(itemInput.attrs['aria-disabled'], 'true');
  assert.equal(mediaInput.attrs['aria-disabled'], 'true');
  assert.equal(toggle.attrs['aria-disabled'], 'true');
  assert.equal(toggle.attrs.title, NOTE);
  assert.equal(NOTE, 'La visibilidad la decide el flujo de curación.');
  assert.equal(toggle.listeners.length, 1);
  assert.equal(toggle.listeners[0].type, 'click');
  assert.equal(toggle.listeners[0].capture, true);
});

test('the click handler stops Omeka\'s own toggle handler', () => {
  const toggle = element('a');
  const input = element('o:is_public', { previousElementSibling: toggle });
  lockVisibility({ querySelectorAll: () => [input] });
  const calls = [];
  toggle.listeners[0].fn({
    preventDefault: () => calls.push('prevent'),
    stopImmediatePropagation: () => calls.push('stop'),
  });
  assert.deepEqual(calls, ['prevent', 'stop']);
});

test('does nothing on a page without visibility controls', () => {
  assert.equal(lockVisibility({ querySelectorAll: () => [] }), 0);
});
