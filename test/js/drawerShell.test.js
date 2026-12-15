import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

/**
 * TASK-090 part 1 (spec «Part 1»): the detail drawer has one width in every
 * tab and mode; re-cataloguing no longer widens it.
 */
const read = (path) => readFileSync(new URL(`../../${path}`, import.meta.url), 'utf8');
const drawerCss = read('asset/css/oer-drawer.css');
const masterCss = read('asset/css/oer-master-view.css');
const drawerJs = read('asset/js/ui/drawerDetails.js');

const ruleBody = (css, selector) => {
    const at = css.indexOf(`${selector} {`);
    return -1 === at ? null : css.slice(at, css.indexOf('}', at));
};

test('el drawer declara un único ancho', () => {
    const body = ruleBody(drawerCss, '#oer-detail-sidebar');
    assert.ok(body, 'oer-drawer.css has a #oer-detail-sidebar rule');
    assert.match(body, /width:\s*clamp\(36rem,\s*76vw,\s*82rem\)/);
    assert.match(body, /max-width:\s*100vw/);
});

test('re-catalogar ya no ensancha el drawer', () => {
    assert.ok(!/oer-editing/.test(masterCss), 'no oer-editing rule in oer-master-view.css');
    assert.ok(!/oer-editing/.test(drawerJs), 'drawerDetails.js no longer toggles oer-editing');
});

test('el panel de lote conserva su ancho', () => {
    const body = ruleBody(masterCss, '#oer-batch-sidebar');
    assert.ok(body, 'oer-master-view.css keeps a #oer-batch-sidebar rule');
    assert.match(body, /width:\s*clamp\(26rem,\s*40vw,\s*44rem\)/);
    assert.ok(!/#oer-detail-sidebar,\s*\n?\s*#oer-batch-sidebar\s*\{/.test(masterCss),
        'the shared width selector no longer includes the detail sidebar');
});
