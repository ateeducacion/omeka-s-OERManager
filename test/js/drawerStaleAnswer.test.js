import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { DRAWER_RENDERED, initDrawer, reopenDrawer } from '../../asset/js/ui/drawer.js';

// The drawer never shows one REA under the id of another: what is saved there
// would be written to the wrong one (TASK-094).
const page = new EventTarget();
const handlers = {};
const loaded = [];
const announced = [];
const openers = Object.fromEntries(['7', '8'].map((itemId) => [
    itemId, { dataset: { itemId, sidebarContentUrl: `/panel?id=${itemId}` }, focus() {} }
]));
let clicked = null;
let active = false;
let rendered = null;

const content = { querySelector: () => rendered };
const panel = {
    dataset: {},
    classList: { contains: () => active },
    querySelector: (selector) => ('.sidebar-content' === selector ? content : null)
};
page.body = { classList: { add() {} } };
page.querySelector = (selector) => {
    if ('#oer-detail-sidebar' === selector) {
        return panel;
    }
    const id = selector.match(/^\.oer-open-drawer\[data-item-id="(\d+)"\]$/);
    return id ? openers[id[1]] : null;
};
page.querySelectorAll = () => [];
page.closest = (selector) => ('.oer-open-drawer' === selector ? clicked : null);
page.addEventListener(DRAWER_RENDERED, (event) => announced.push(event.detail.itemId));
globalThis.document = page;
globalThis.$ = () => ({ on: (name, handler) => { handlers[name] = handler; } });
globalThis.Omeka = { populateSidebarContent: (sidebar, url) => loaded.push(url), closeSidebar() {} };
initDrawer({});

function open(itemId) {
    clicked = openers[itemId];
    active = true;
    page.dispatchEvent(new Event('click'));
    clicked = null;
}
function answer(itemId) {
    rendered = { dataset: { integrity: 'ok', ...(itemId ? { itemId } : {}) } };
    handlers['o:sidebar-content-loaded']();
}
const taken = (list) => list.splice(0);

test('the panel is loaded again after a write in the REA it shows', () => {
    open('7');
    reopenDrawer(7);
    assert.deepEqual(taken(loaded), ['/panel?id=7']);
    answer('7');
    assert.deepEqual(taken(announced), ['7']);
});

test('a write that answers with another REA open leaves the panel alone', () => {
    open('7');
    open('8');
    reopenDrawer(7);
    assert.deepEqual(taken(loaded), []);
});

test('a write that answers with the panel closed does not load it', () => {
    open('7');
    active = false;
    reopenDrawer(7);
    assert.deepEqual(taken(loaded), []);
});

test('the late content of another REA is not announced: the right one is asked for', () => {
    open('7');
    open('8');
    answer('7');
    assert.deepEqual(taken(announced), []);
    assert.deepEqual(taken(loaded), ['/panel?id=8']);
    answer('8');
    assert.deepEqual(taken(announced), ['8']);
    assert.deepEqual(taken(loaded), []);
});

test('the server says whose panel it is', () => {
    const html = readFileSync(
        new URL('../../view/oer-manager/admin/index/drawer-details.phtml', import.meta.url),
        'utf8'
    );
    assert.match(html, /<div class="oer-detail-panel" data-item-id="/);
});
