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

const editorCss = read('asset/css/oer-alignment-editor.css');

test('los tokens y las fuentes se declaran una sola vez, para todo el drawer', () => {
    assert.match(drawerCss, /#oer-detail-sidebar,\s*\n\.oer-align-editor\s*\{[^}]*--ae-ink:\s*#18212F;/);
    assert.equal((drawerCss.match(/@font-face/g) || []).length, 2, 'both bundled fonts');
    assert.ok(!/@font-face/.test(editorCss), 'the editor sheet no longer declares fonts');
    assert.ok(!/--ae-ink:\s*#/.test(editorCss), 'the editor sheet no longer declares tokens');
});

test('las fuentes del drawer son las del módulo, nunca de un CDN', () => {
    const urls = drawerCss.match(/url\(([^)]+)\)/g) || [];
    assert.ok(urls.length >= 2);
    urls.forEach((u) => assert.match(u, /url\("\.\.\/fonts\/[\w.-]+\.woff2"\)/, u));
});

test('cada regla del drawer cuelga de su raíz', () => {
    const selectors = drawerCss
        .replace(/\/\*[\s\S]*?\*\//g, '')
        .replace(/@font-face\s*\{[^}]*\}/g, '')
        .match(/(^|\})\s*([^{}@]+)\{/g)
        .map((s) => s.replace(/^\}?\s*/, '').replace(/\{$/, '').trim());
    selectors.forEach((group) => group.split(',').map((s) => s.trim()).forEach((s) =>
        assert.match(s, /^(#oer-detail-sidebar|\.oer-align-editor)/, s)));
});

const partial = read('view/oer-manager/admin/index/drawer-details.phtml');

test('«Confirmar y publicar» es la única acción principal de la barra de flujo', () => {
    assert.match(partial, /<button type="submit" class="button oer-dr-primary"><\?php echo \$escape\(\$translate\('Confirmar y publicar'\)\)/);
    assert.match(partial, /class="button oer-dr-quiet oer-workflow-reason-toggle"/);
    assert.match(partial, /<button type="submit" class="button oer-dr-quiet"><\?php echo \$escape\(\$translate\('Reabrir'\)\)/);
    assert.equal((partial.match(/oer-dr-primary/g) || []).length, 1, 'one primary action');
});

test('un desplegable de motivo abierto se distingue', () => {
    assert.match(drawerCss, /#oer-detail-sidebar \.oer-dr-quiet\[aria-expanded="true"\]\s*\{/);
});

test('las pestañas del drawer subrayan la activa con el acento', () => {
    assert.match(drawerCss, /#oer-detail-sidebar \.oer-panel-tabs \[role="tab"\]\[aria-selected="true"\]\s*\{[^}]*border-bottom-color:\s*var\(--ae-accent\)/);
});
