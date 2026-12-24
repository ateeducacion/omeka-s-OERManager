import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

/**
 * TASK-096: contracts of the advanced search page. The real page, with the real
 * vocabularies, is rendered by test/container/advanced-search-check.php.
 */
const read = (path) => readFileSync(new URL(`../../${path}`, import.meta.url), 'utf8');
const form = read('view/oer-manager/admin/index/search.phtml');
const bar = read('view/oer-manager/admin/index/index.phtml');

/** Filter names the page can send: `name="x"` or the first argument of `$select('x', …)`. */
const sent = new Set([...form.matchAll(/(?:name="|\$(?:select|text)\(\s*')([a-z_]+)/g)].map((match) => match[1]));

test('cada filtro de la barra rápida está también en la búsqueda avanzada', () => {
    const quick = [...bar.matchAll(/<(?:input|select) [^\n]*? name="([a-z_]+)"/g)].map((match) => match[1]);
    assert.ok(quick.includes('integrity') && quick.includes('title'));
    // Otherwise opening the advanced search and sending it drops the filter.
    assert.deepEqual(quick.filter((name) => !sent.has(name)), []);
});

test('los filtros que la barra rápida lleva ocultos se pueden editar en la avanzada', () => {
    const carried = bar.match(/\$carried = \[([^\]]+)\]/)[1].match(/[a-z_]+/g)
        .filter((name) => !name.startsWith('sort_'));
    assert.deepEqual(carried.filter((name) => !sent.has(name)), []);
});

test('no usa el marcado de Chosen: su campo mide 25px sin el JavaScript de Chosen', () => {
    assert.doesNotMatch(form, /chosen-(?:container|choices|search|drop)|oer-term-search/);
});
