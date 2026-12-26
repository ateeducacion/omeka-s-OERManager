import { test } from 'node:test';
import assert from 'node:assert/strict';
import { start } from '../../asset/js/usage.js';

function page({ mark = { dataset: { oerUsage: '/oer-manager-usage', oerUsageId: '7' } }, prerendering = false } = {}) {
  const listeners = {};
  const sent = [];
  start(
    { prerendering, querySelector: () => mark, addEventListener: (type, fn) => { listeners[type] = fn; } },
    { navigator: { sendBeacon: (url, data) => sent.push(`${url}?${data}`) } },
  );
  return { listeners, sent };
}

const link = (href, download = false) => ({
  target: { closest: () => (href ? { hasAttribute: () => download, getAttribute: () => href } : null) },
});

test('a page with the mark counts one opening', () => {
  assert.deepEqual(page().sent, ['/oer-manager-usage?id=7&kind=o']);
  assert.deepEqual(page({ mark: null }).sent, []);
});

test('only a link to a file counts as a download', () => {
  const { listeners, sent } = page();
  listeners.click(link(null));
  listeners.click(link('/s/rea/item/8'));
  assert.equal(sent.length, 1);
  listeners.click(link('/files/original/a.pdf'));
  listeners.click(link('/files/medium/a.jpg', true));
  assert.deepEqual(sent.slice(1), Array(2).fill('/oer-manager-usage?id=7&kind=d'));
});

test('a page prepared in advance counts when it is shown', () => {
  const { listeners, sent } = page({ prerendering: true });
  assert.deepEqual(sent, []);
  listeners.prerenderingchange();
  assert.equal(sent.length, 1);
});
