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
    selectors.forEach((group) => group.split(/,(?![^(]*\))/).map((s) => s.trim()).forEach((s) =>
        assert.match(s, /^(#oer-detail-sidebar|\.oer-align-editor|:where\(#oer-detail-sidebar\))/, s)));
});

const partial = read('view/oer-manager/admin/index/drawer-details.phtml');

test('«Confirmar y publicar» es la única acción principal de la barra de flujo', () => {
    assert.match(partial, /<button type="submit" class="button oer-dr-primary"><\?php echo \$escape\(\$translate\('Confirmar y publicar'\)\)/);
    assert.match(partial, /class="button oer-dr-quiet oer-workflow-reason-toggle"/);
    assert.match(partial, /<button type="submit" class="button oer-dr-quiet"><\?php echo \$escape\(\$translate\('Reabrir'\)\)/);
    // TASK-099: «Continuar»/«Corregir» is the owner's. Never both: it needs a private Borrador or
    // Rechazado, and publishing needs a Propuesto or a public REA (WorkflowStatus).
    assert.equal((partial.match(/oer-dr-primary/g) || []).length, 2, 'one primary action per state');
});

test('un desplegable de motivo abierto se distingue', () => {
    assert.match(drawerCss, /#oer-detail-sidebar \.oer-dr-quiet\[aria-expanded="true"\]\s*\{/);
});

test('las pestañas del drawer subrayan la activa con el acento', () => {
    assert.match(drawerCss, /#oer-detail-sidebar \.oer-panel-tabs \[role="tab"\]\[aria-selected="true"\]\s*\{[^}]*border-bottom-color:\s*var\(--ae-accent\)/);
});

test('el reset de botones no gana a los contornos del editor (revisión final I1)', () => {
    assert.ok(!/#oer-detail-sidebar button,\s*\n#oer-detail-sidebar \.button\s*\{/.test(drawerCss), 'no id-specificity button reset');
    assert.match(drawerCss, /:where\(#oer-detail-sidebar\) :is\(button, \.button\)\s*\{[^}]*box-shadow:\s*none/);
});

test('la cabecera es blanca de borde a borde, sin la banda gris del admin (revisión final I2)', () => {
    assert.match(drawerCss, /#oer-detail-sidebar \.oer-panel-title::after\s*\{[^}]*content:\s*none/);
    ['.oer-panel-header', '.oer-panel-workflow', '.oer-panel-tabs'].forEach((sel) =>
        assert.match(drawerCss, new RegExp(`#oer-detail-sidebar \\${sel}\\s*\\{[^}]*margin:\\s*0 -12px`), sel));
});

// TASK-093. What the rows measure in a browser: test/browser/drawer-header-smoke.html.
test('el título llega arriba y a los dos lados, y la barra de flujo no trae borde propio', () => {
    const title = drawerCss.match(/#oer-detail-sidebar \.oer-panel-title\s*\{([^}]*)\}/)[1];
    assert.match(title, /width:\s*auto/, 'cancels the core\'s width: 100%');
    assert.match(title, /margin:\s*-12px -12px 0/, 'covers the padding above it');
    assert.match(drawerCss, /#oer-detail-sidebar \.oer-panel-workflow\s*\{[^}]*border-left:\s*0/);
});

test('las pestañas no heredan la doble raya del .section-nav del admin (revisión final M1)', () => {
    assert.match(drawerCss, /#oer-detail-sidebar \.oer-panel-tabs::before\s*\{[^}]*content:\s*none/);
});

test('el orden del teclado coincide con el visual en la barra de flujo (revisión final M2)', () => {
    assert.ok(!/order:\s*2/.test(drawerCss), 'no CSS reordering');
    assert.ok(partial.indexOf('oer-drawer-publish-form') > partial.indexOf('oer-workflow-reason-toggle'),
        'the publish form comes after the reason toggles in the markup');
});

const editorSheet = read('asset/css/oer-alignment-editor.css');

test('el selector tiene tres columnas y se apila en estrecho', () => {
    assert.match(editorSheet, /\.oer-align-editor \.oer-ae-columns\s*\{[^}]*grid-template-columns:\s*236px minmax\(0, 1fr\) 300px/);
    assert.match(editorSheet, /@container \(max-width: 900px\)\s*\{[\s\S]*?\.oer-align-editor \.oer-ae-columns\s*\{[^}]*grid-template-columns:\s*minmax\(0, 1fr\)/);
});

/** R1: «Detener la propuesta» only while a proposal runs. */
test('«Detener la propuesta» solo se ve mientras la IA trabaja', () => {
    assert.match(editorSheet, /\.oer-recatalog-ai:not\(:disabled\) \+ \.oer-recatalog-ai-cancel\s*\{[^}]*display:\s*none/);
});

test('el modo lectura agrupa curso → materia con códigos y «Ver textos» (2c)', () => {
    ['oer-read-head', 'oer-read-course', 'oer-read-subject', 'oer-read-codes', 'oer-read-texts', 'oer-read-fix']
        .forEach((cls) => assert.ok(partial.includes(cls), cls));
    assert.ok(partial.indexOf('oer-align-orphans') < partial.indexOf('oer-read-course'), '«Sin encajar» first');
    assert.match(partial, /\$translate\('Ver textos'\)/);
    assert.match(partial, /\$translate\('Resolver en el editor'\)/);
});

test('la franja de la IA lleva «Revisar en el editor» y el modo lectura su estilo (2c)', () => {
    const ai = read('asset/js/ui/aiPropose.js');
    const rec = read('asset/js/ui/recatalog.js');
    assert.match(ai, /oer-ai-stored-review/);
    assert.match(rec, /\.oer-read-fix, \.oer-ai-stored-review/);
    assert.match(drawerCss, /#oer-detail-sidebar \.oer-area-alignment\[data-mode="read"\] \.oer-read-subject\s*\{/);
    assert.match(drawerCss, /#oer-detail-sidebar \.oer-area-alignment\[data-mode="edit"\] \.oer-read-head\s*\{[^}]*display:\s*none/);
});

test('«Deshacer» en la vista de lectura es discreto, no un bloque gris (2c)', () => {
    assert.match(drawerCss, /#oer-detail-sidebar \.oer-recatalog-undo-btn\s*\{[^}]*background:\s*var\(--ae-surface\)/);
});

/** Final review of 2c. */
test('«Resolver en el editor» solo si se puede re-catalogar (I1)', () => {
    const at = partial.indexOf('oer-read-fix');
    assert.match(partial.slice(at - 300, at), /if \(!empty\(\$recatalogData\['allowed'\]\)\): \?>/);
});

test('en edición no queda la cabecera de lectura ni su hueco (M4)', () => {
    assert.match(drawerCss, /#oer-detail-sidebar \.oer-area-alignment\[data-mode="edit"\] \.oer-read-head\s*\{[^}]*display:\s*none/);
});

test('los códigos siguen el orden de «S n · C n» y el nombre nunca es null (M3, M5)', () => {
    assert.ok(partial.indexOf("['S', $one], $subject['teaches']") < partial.indexOf("['C', $one], $subject['assesses']"));
    assert.match(partial, /\$subject\['title'\]\) \?\? \$subject\['title'\]/);
});

/** TASK-090 part 3: a pencil per governance field, no tab-wide «Editar». */
test('cada campo de gobernanza tiene su lápiz y no queda el «Editar» general', () => {
    assert.match(partial, /class="oer-gov-row" data-term=/);
    assert.match(partial, /class="oer-gov-pen" data-term=/);
    assert.ok(!partial.includes('oer-governance-edit'), 'no tab-wide edit button');
    const gov = read('asset/js/ui/governance.js');
    assert.match(gov, /oer-gov-pen/);
    assert.match(gov, /function buildForm\(governance, onlyTerm\)/);
    assert.match(gov, /'Escape' === event\.key/);
    assert.match(gov, /oer-seal-fix/);
});

test('abrir un campo de gobernanza no oculta las filas (parte 3)', () => {
    assert.ok(!/\.oer-area-governance\[data-mode="edit"\] dl/.test(masterCss), 'the old form-swap rule is gone');
});

test('Esc en un campo de gobernanza no cierra el drawer (parte 3)', () => {
    const gov = read('asset/js/ui/governance.js');
    assert.match(gov, /'Escape' === event\.key\) \{\s*event\.preventDefault\(\);\s*event\.stopPropagation\(\);/);
});

test('el lápiz va dentro del dd y los textos nuevos están registrados (revisión parte 3)', () => {
    assert.ok(!/<\/dd>\s*<\?php echo \$govPen/.test(partial), 'pen inside dd in the phtml');
    const gov = read('asset/js/ui/governance.js');
    assert.match(gov, /dd\.appendChild\(buildPen\(/);
    const config = read('config/module.config.php');
    ["'Completar'", "'Editar'", "'Resolver en el editor'", "'Revisar en el editor'"].forEach((s) => assert.ok(config.includes(s), s));
    assert.ok(!partial.includes('<div class="oer-governance-form"></div>'), 'dead slot removed');
});

test('la fila abierta no repite la etiqueta ni deja el lápiz suelto (parte 3)', () => {
    assert.match(drawerCss, /#oer-detail-sidebar \.oer-gov-row \.oer-governance-field > label\s*\{[^}]*clip/);
    assert.match(drawerCss, /#oer-detail-sidebar \.oer-gov-row\[data-editing="true"\] \.oer-gov-pen\s*\{[^}]*display:\s*none/);
});

/** TASK-090 part 4: Resource reads first, clamps long text, media as cards; history restyled. */
test('Recurso: información antes que medios, texto largo recortado y medios en tarjetas', () => {
    assert.ok(partial.indexOf('oer-area-record') < partial.indexOf('oer-area-media'), 'record first');
    ['oer-rec-row', 'oer-rec-long', 'oer-rec-toggle', 'oer-media-card', 'oer-media-badge'].forEach((cls) => assert.ok(partial.includes(cls), cls));
    assert.match(partial, /\$translate\('Ver más'\)/);
    assert.match(read('asset/js/ui/drawerDetails.js'), /oer-rec-toggle/);
    assert.match(drawerCss, /#oer-detail-sidebar \.oer-rec-long:not\(\.is-open\) \.oer-rec-text\s*\{[^}]*-webkit-line-clamp:\s*6/);
    assert.match(drawerCss, /#oer-detail-sidebar \.oer-media-list\s*\{[^}]*grid-template-columns/);
    assert.match(drawerCss, /#oer-detail-sidebar \.oer-history-entry\s*\{/);
});

// TASK-095: the warning about the type is in «Recurso», so its pencil is there too.
test('el tipo de recurso se edita en la pestaña Recurso', () => {
    const resource = partial.slice(partial.indexOf("$panelAttrs('resource')"), partial.indexOf("$panelAttrs('governance')"));
    assert.match(resource, /oer-area-governance/);
    assert.match(resource, /\$govPen\(GovernanceFields::RESOURCE_TYPE\)/);
    assert.match(drawerJs, /querySelectorAll\('\.oer-area-governance'\)/, 'every editable section is mounted');
});
