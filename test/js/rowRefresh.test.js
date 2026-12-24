import { test } from 'node:test';
import assert from 'node:assert/strict';
import { announceChange, initRowRefresh } from '../../asset/js/ui/rowRefresh.js';

// The least of a page that initRowRefresh() touches: which rows it asks for, and when.
const requested = [];
const page = new EventTarget();
const panel = {};
const row = {
    classList: { add() {} },
    querySelector: () => null,
    querySelectorAll: () => []
};
let closePanel = null;
let clicked = null;

page.getElementById = () => panel;
page.querySelector = () => row;
page.createElement = () => ({ content: { querySelector: () => null } });
page.closest = () => clicked;
globalThis.document = page;
globalThis.window = { location: { search: '' } };
globalThis.Omeka = { jsTranslate: (text) => text };
globalThis.$ = () => ({ on: (name, handler) => { closePanel = handler; } });
globalThis.fetch = (url) => {
    requested.push(new URL(url, 'http://localhost').searchParams.get('id'));
    return Promise.resolve({ ok: false });
};
initRowRefresh({ rowUrl: '/row' });

function open(itemId) {
    clicked = { dataset: { itemId } };
    page.dispatchEvent(new Event('click'));
}
const taken = () => requested.splice(0);

test('a change waits while the drawer stays on its REA, and is asked for once', () => {
    open('7');
    announceChange(7);
    assert.deepEqual(taken(), []);
    closePanel();
    assert.deepEqual(taken(), ['7']);
    closePanel();
    assert.deepEqual(taken(), []);
});

test('an answer that arrives after the drawer closed refreshes the row at once', () => {
    open('7');
    closePanel();
    announceChange(7);
    assert.deepEqual(taken(), ['7']);
});

test('an answer that arrives with another REA open refreshes the row at once', () => {
    open('7');
    open('8');
    announceChange(7);
    assert.deepEqual(taken(), ['7']);
    announceChange(8);
    assert.deepEqual(taken(), []);
    closePanel();
    assert.deepEqual(taken(), ['8']);
});
