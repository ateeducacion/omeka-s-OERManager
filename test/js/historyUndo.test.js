import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

/** TASK-083 follow-up: undo from the history, and the warning in «Mis propuestas». */
const read = (path) => readFileSync(new URL(`../../${path}`, import.meta.url), 'utf8');
const partial = read('view/oer-manager/admin/index/drawer-details.phtml');
const details = read('asset/js/ui/drawerDetails.js');
const recatalog = read('asset/js/ui/recatalog.js');
const governance = read('asset/js/ui/governance.js');
const proposals = read('view/oer-manager/admin/index/my-proposals-row.phtml');

test('la pestaña «Historial» tiene hueco para deshacer', () => {
    const history = partial.slice(partial.indexOf('oer-history-box'));
    assert.match(history, /^[^]*?class="oer-recatalog-undo"[^]*?class="oer-history-body"/);
    assert.match(recatalog, /find\('\.oer-recatalog-undo'\)/);
});

test('guardar un campo de gobernanza refresca el deshacer y el historial', () => {
    assert.match(governance, /dispatchEvent\(new CustomEvent\(CURATION_SAVED\)\)/);
    assert.match(recatalog, /addEventListener\(CURATION_SAVED/);
    assert.match(details, /addEventListener\(CURATION_SAVED/);
});

test('«Mis propuestas» muestra el aviso de accesibilidad junto al estado', () => {
    assert.match(proposals, /GovernanceFields::ACCESSIBILITY/);
    assert.match(proposals, /oer-manager\/common\/accessibility-warning/);
});
