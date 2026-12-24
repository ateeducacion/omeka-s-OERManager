import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createChangedRows, rowRequestUrl } from '../../asset/js/core/changedRows.js';

const read = (path) => readFileSync(new URL(`../../${path}`, import.meta.url), 'utf8');

test('nothing changed, nothing to repaint', () => {
    const rows = createChangedRows();
    rows.mark(null);
    assert.deepEqual(rows.take(), []);
});

test('a REA changed several times is repainted once, and then forgotten', () => {
    const rows = createChangedRows();
    rows.mark(7);
    rows.mark('7');
    assert.deepEqual(rows.take(), ['7']);
    assert.deepEqual(rows.take(), []);
});

test('the REA the drawer stays on waits until it is left', () => {
    const rows = createChangedRows();
    rows.mark('7');
    assert.deepEqual(rows.take(7), []);
    assert.deepEqual(rows.take('8'), ['7']);
});

test('the request carries the filters of the page, not its page number', () => {
    assert.equal(
        rowRequestUrl('/admin/oer-manager/row', '?status=queue&page=3&missing%5B%5D=licence&id=1', 7),
        '/admin/oer-manager/row?status=queue&missing%5B%5D=licence&id=7'
    );
    assert.equal(rowRequestUrl('/row', '', '7'), '/row?id=7');
});

// Every write of the drawer has to say so, or its row stays stale.
test('every module that writes from the drawer announces the change', () => {
    // The re-cataloguer writes twice: apply and undo.
    Object.entries({ recatalog: 2, governance: 1, workflowDrawer: 1, aiPropose: 1 }).forEach(([name, writes]) => {
        assert.equal(read(`asset/js/ui/${name}.js`).match(/announceChange\(/g)?.length, writes, name);
    });
});

test('both pages render their rows with the template served alone', () => {
    [['index', 'row'], ['my-proposals', 'my-proposals-row']].forEach(([page, row]) => {
        const html = read(`view/oer-manager/admin/index/${page}.phtml`);
        assert.ok(html.includes(`partial('oer-manager/admin/index/${row}'`), page);
        assert.ok(html.includes(`'rowAction' => '${row}'`), page);
    });
});
