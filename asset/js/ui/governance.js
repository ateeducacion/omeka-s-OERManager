import { TERMS, buildPayload, validate, rows, sealLine, sealFixTerm } from '../core/governanceModel.js';
import { messageFor } from '../core/messages.js';
import { CURATION_SAVED, GOVERNANCE_SLOT } from './drawerDetails.js';
import { refreshIntegrity } from './panelIntegrity.js';
import {
    firstEntryRaw,
    buildVocabField,
    buildTextField,
    buildAccessibilityField,
    buildAuthorsField,
    buildResourceTypeField,
    rightsHolderInitial,
    addAuthorRow
} from './governanceFields.js';

/**
 * Licence and authorship edit form (RF-015, TASK-028 slice 3b, Task 11).
 *
 * The read view and its markup are `view/oer-manager/admin/index/drawer-details.phtml`
 * (Task 9): a `<dl>` of five rows, a notice per unconfigured vocabulary, an
 * «Editar» button and an empty `.oer-governance-form` slot, all inside
 * `.oer-area-governance`. This file fills that slot on click.
 *
 * Initialised once from `main.js`, like `ui/recatalog.js`: `initGovernance()`
 * subscribes to `GOVERNANCE_SLOT`, the event `drawerDetails.js` dispatches
 * whenever a freshly-rendered drawer contains `.oer-area-governance` (fix
 * round 1 — an earlier version had `drawerDetails.js` import and call this
 * file directly; that hardcoded the coupling in both directions, which does
 * not scale once a second editor of these same fields joins the panel).
 * `drawerDetails.js` does not know this file exists, the same way it does
 * not know `ui/recatalog.js` exists — it only announces that a slot exists.
 *
 * `GOVERNANCE_SLOT`'s detail is only `{ itemId, section }` — `section` (the
 * `.oer-area-governance` element) already carries everything the form needs
 * (current values, vocab options, notices, the default rights holder, the item
 * id and the per-render CSRF hash) as JSON in its own `data-governance`
 * attribute, server-rendered by the same authenticated request that rendered
 * the rest of the drawer. Since TASK-035 the anchor slot follows the same
 * pattern (`data-recatalog`) instead of an unauthenticated `/api` read that a
 * private item never answered. Either way, `governance.js` never receives the page-level `config`
 * object `main.js` builds for the other UI modules; everything it needs comes
 * from the DOM.
 *
 * Listeners built per slot event are bound to nodes inside that specific
 * `section` (never to `document`), so nothing accumulates across repeated
 * drawer opens: the old `section` and everything inside it, listeners
 * included, is discarded together the next time the drawer renders.
 *
 * Wire shape and error handling follow `ui/recatalog.js` (the closest
 * sibling that already posts to a curation-write endpoint with a CSRF hash
 * and repaints from the response): `governance[<term>]` for the four
 * single-valued fields, `governance[<term>][]` for the repeatable
 * `dcterms:creator`, one `governance[<term>][]=` (or `governance[<term>]=`)
 * with an empty value when a field is cleared — present but empty, which
 * `IndexController::collectGovernanceFields()` reads with
 * `array_key_exists()`, not an empty check. A field the curator never
 * touched is omitted from the payload entirely, so it stays untouched
 * server-side; only fields the current form values disagree with their
 * initial (as loaded, or as the default rights holder pre-filled) are sent.
 *
 * On success the response's own `values`/`licenceStatus` repaint the section
 * and the Licence cell of the row; the panel's integrity (summary, tab counts,
 * issues per tab) is re-read from the server by `ui/panelIntegrity.js` (TASK-065).
 * Nothing is recomputed here, per the slice's standing rule that duplicating
 * a server-side judgement in the browser only invites the two to drift.
 */

const FIELD_ERROR_TEXT = {
    'not-http-uri': 'Debe ser una URL http o https.',
    'too-many': 'Solo se admite un valor.',
    'too-long': 'El texto no puede pasar de 500 caracteres.',
    discarded: 'Un recurso descartado conserva el aviso que tiene.'
};

const SINGLE_FIELDS = [
    { key: 'licence', term: TERMS.LICENCE, vocabKey: 'licence' },
    { key: 'publisher', term: TERMS.PUBLISHER, vocabKey: 'publisher' },
    { key: 'rightsHolder', term: TERMS.RIGHTS_HOLDER, vocabKey: null },
    { key: 'source', term: TERMS.SOURCE, vocabKey: null },
    { key: 'accessibility', term: TERMS.ACCESSIBILITY, vocabKey: null }
];

/** @returns {object|null} the section's embedded governance data, or null if absent/malformed. */
function parseGovernance(section) {
    const raw = section.dataset.governance;
    if (!raw) {
        return null;
    }
    try {
        return JSON.parse(raw);
    } catch (error) {
        return null;
    }
}

/** TASK-090 part 3: with `onlyTerm`, only that field (the pencil's). */
function buildForm(governance, onlyTerm) {
    const formEl = document.createElement('div');
    formEl.className = 'oer-governance-edit-form';
    const initial = {};

    if (!onlyTerm || TERMS.LICENCE === onlyTerm) {
        const licence = buildVocabField(TERMS.LICENCE, 'Licencia', governance, 'licence');
        formEl.appendChild(licence.el);
        initial.licence = licence.initial;
    }

    if (!onlyTerm || TERMS.CREATOR === onlyTerm) {
        const authors = buildAuthorsField(governance);
        formEl.appendChild(authors.el);
        initial.creator = authors.initial;
    }

    if (!onlyTerm || TERMS.PUBLISHER === onlyTerm) {
        const publisher = buildVocabField(TERMS.PUBLISHER, 'Editor', governance, 'publisher');
        formEl.appendChild(publisher.el);
        initial.publisher = publisher.initial;
    }

    if (!onlyTerm || TERMS.RIGHTS_HOLDER === onlyTerm) {
        const rightsHolder = buildTextField(TERMS.RIGHTS_HOLDER, 'Titular de derechos', rightsHolderInitial(governance));
        formEl.appendChild(rightsHolder.el);
        initial.rightsHolder = rightsHolder.initial;
    }

    if (!onlyTerm || TERMS.SOURCE === onlyTerm) {
        const source = buildTextField(TERMS.SOURCE, 'Fuente', firstEntryRaw((governance.values || {})[TERMS.SOURCE]));
        formEl.appendChild(source.el);
        initial.source = source.initial;
    }

    if (!onlyTerm || TERMS.ACCESSIBILITY === onlyTerm) {
        const accessibility = buildAccessibilityField(firstEntryRaw((governance.values || {})[TERMS.ACCESSIBILITY]));
        formEl.appendChild(accessibility.el);
        initial.accessibility = accessibility.initial;
    }

    if (!onlyTerm || TERMS.RESOURCE_TYPE === onlyTerm) {
        const resourceType = buildResourceTypeField(governance);
        formEl.appendChild(resourceType.el);
        initial.resourceType = resourceType.initial;
    }

    const formError = document.createElement('p');
    formError.className = 'oer-governance-form-error';
    formError.hidden = true;
    formEl.appendChild(formError);

    const actions = document.createElement('div');
    actions.className = 'oer-governance-form-actions';
    const saveButton = document.createElement('button');
    saveButton.type = 'button';
    saveButton.className = 'button oer-governance-save';
    saveButton.textContent = Omeka.jsTranslate('Guardar');
    const cancelButton = document.createElement('button');
    cancelButton.type = 'button';
    cancelButton.className = 'oer-governance-cancel';
    cancelButton.textContent = Omeka.jsTranslate('Cancelar');
    actions.appendChild(saveButton);
    actions.appendChild(cancelButton);
    formEl.appendChild(actions);

    return { formEl, initial };
}

/**
 * Only the fields whose current form value disagrees with what the field
 * displayed when the form was built. A field the curator never touched (or
 * touched and put back exactly as it was) is left out entirely: per
 * `governanceModel.js`'s `buildPayload()`, only keys present in this object
 * reach the wire, and an absent key is "do not touch" to the endpoint. An
 * emptied field still reaches here as a present key with an empty value
 * (or an empty array for authors) — `buildPayload()` is what turns that into
 * the explicit "clear it" the server expects.
 */
function collectFormState(formEl, initial) {
    const state = {};
    SINGLE_FIELDS.forEach(({ key, term }) => {
        const fieldEl = formEl.querySelector(`.oer-governance-field[data-term="${term}"]`);
        const control = fieldEl && fieldEl.querySelector('.oer-governance-input');
        if (!control) {
            return;
        }
        if (control.value !== initial[key]) {
            state[key] = control.value;
        }
    });

    const authorsField = formEl.querySelector(`.oer-governance-field[data-term="${TERMS.CREATOR}"]`);
    if (authorsField) {
        const current = Array.from(authorsField.querySelectorAll('.oer-governance-author-input'))
            .map((input) => input.value);
        if (JSON.stringify(current) !== JSON.stringify(initial.creator)) {
            state.creator = current;
        }
    }

    const typeField = formEl.querySelector(`.oer-governance-field[data-term="${TERMS.RESOURCE_TYPE}"]`);
    if (typeField) {
        const current = Array.from(typeField.querySelectorAll('.oer-governance-input')).map((input) => input.value);
        if (JSON.stringify(current) !== JSON.stringify(initial.resourceType)) {
            state.resourceType = current;
        }
    }

    return state;
}

/**
 * `governance[<term>]` / `governance[<term>][]` pairs for `$.param()`, same
 * shape `ui/recatalog.js`'s `collectAlignmentPairs()` already uses for
 * `alignment[<term>][]`: an explicit clear is one pair with an empty value,
 * not zero pairs — `IndexController::collectGovernanceFields()` reads the
 * key with `array_key_exists()`, so the key has to arrive on the wire even
 * when there is nothing left to send for it.
 */
function buildPairs(itemId, payload, csrf) {
    const pairs = [{ name: 'id', value: itemId }];
    Object.keys(payload).forEach((term) => {
        const values = payload[term];
        const multiple = [TERMS.CREATOR, TERMS.RESOURCE_TYPE].includes(term);
        if (!values.length) {
            pairs.push({ name: multiple ? `governance[${term}][]` : `governance[${term}]`, value: '' });
            return;
        }
        if (multiple) {
            values.forEach((value) => pairs.push({ name: `governance[${term}][]`, value }));
        } else {
            pairs.push({ name: `governance[${term}]`, value: values[0] });
        }
    });
    pairs.push({ name: 'csrf', value: csrf });
    return pairs;
}

function clearFormErrors(formEl) {
    formEl.querySelectorAll('.oer-governance-field-error').forEach((box) => {
        box.hidden = true;
        box.textContent = '';
    });
    const formError = formEl.querySelector('.oer-governance-form-error');
    if (formError) {
        formError.hidden = true;
        formError.textContent = '';
    }
}

function renderFieldErrors(formEl, errors) {
    Object.keys(errors).forEach((term) => {
        const fieldEl = formEl.querySelector(`.oer-governance-field[data-term="${term}"]`);
        const box = fieldEl && fieldEl.querySelector('.oer-governance-field-error');
        if (!box) {
            return;
        }
        const code = errors[term];
        box.textContent = Omeka.jsTranslate(FIELD_ERROR_TEXT[code] || code);
        box.hidden = false;
    });
}

function showFormError(formEl, message) {
    const box = formEl.querySelector('.oer-governance-form-error');
    if (!box) {
        window.alert(message);
        return;
    }
    box.textContent = message;
    box.hidden = false;
}

/**
 * Read rows, straight from `governanceModel.js`'s `rows()` over the answer's
 * own `values`/`licenceStatus` — the same function the read view's initial
 * render is built to agree with (Task 10), so a save cannot show something
 * the phtml itself would not show for the same data.
 */
const PEN_SVG = '<svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor"'
    + ' stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20h9"/>'
    + '<path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4Z"/></svg>';

/** TASK-090 part 3: the pencil of one field (static SVG, no data in it). */
function buildPen(term, label) {
    const pen = document.createElement('button');
    pen.type = 'button';
    pen.className = 'oer-gov-pen';
    pen.dataset.term = term;
    const name = Omeka.jsTranslate('Editar') + ' ' + Omeka.jsTranslate(label).toLowerCase();
    pen.setAttribute('aria-label', name);
    pen.title = name;
    pen.innerHTML = PEN_SVG;
    return pen;
}

function renderReadRows(section, governanceAnswer) {
    const dl = section.querySelector('dl');
    if (!dl) {
        return;
    }
    const editable = !!section.dataset.governance;
    // TASK-095: two tabs have an editable section; each repaints only its own rows.
    const own = new Set(Array.from(dl.querySelectorAll('.oer-gov-row')).map((row) => row.dataset.term));
    dl.textContent = '';
    rows(governanceAnswer).filter((row) => own.has(row.term)).forEach((row) => {
        const wrap = document.createElement('div');
        wrap.className = 'oer-gov-row';
        wrap.dataset.term = row.term;
        const dt = document.createElement('dt');
        dt.textContent = Omeka.jsTranslate(row.label);
        wrap.appendChild(dt);

        const dd = document.createElement('dd');
        const span = document.createElement('span');
        if (row.missing) {
            span.className = 'oer-value-missing';
            span.textContent = Omeka.jsTranslate(row.missingText);
        } else {
            span.className = 'oer-value';
            span.textContent = row.text;
        }
        dd.appendChild(span);
        if (row.warning) {
            const warn = document.createElement('span');
            warn.className = 'oer-governance-warning';
            warn.textContent = Omeka.jsTranslate('No está en la lista de licencias aprobadas');
            dd.appendChild(warn);
        }
        if (editable) {
            dd.appendChild(buildPen(row.term, row.label));
        }
        wrap.appendChild(dd);
        dl.appendChild(wrap);
    });
}

/**
 * TASK-085: the seal line after a save, from the answer's `seal` (the server
 * derived it in the same flush). Same text as the phtml, via `sealLine()`.
 */
function renderSeal(section, seal) {
    const line = sealLine(seal, (text) => Omeka.jsTranslate(text));
    // The header's icon follows what is stored, as the public site shows it.
    const panel = section.closest('.oer-detail-panel');
    const icon = panel ? panel.querySelector('.oer-panel-meta .oer-seal-icon') : null;
    if (icon && seal) {
        icon.hidden = !seal.stored;
    }
    const el = section.querySelector('.oer-seal');
    if (!line || !el) {
        return;
    }
    el.dataset.state = line.state;
    const text = el.querySelector('.oer-seal-text');
    if (text) {
        text.textContent = line.text;
    }
}

/**
 * The row's Licence cell in the master table (`ColumnType\Licence`, class
 * `oerLicence` — `.column-oerLicence`), same markup convention
 * `GovernanceValue::renderContent()` renders server-side and `ui/visibility.js`'s
 * `paintUpdated()` already follows for the visibility column: create the
 * `.oer-value`/`.oer-value-missing` span if the curator never added this
 * column, otherwise update it in place. A no-op if the column is not shown —
 * a curator can remove it from their own column selection.
 */
function updateLicenceCell(itemId, governanceAnswer) {
    const table = document.getElementById('oer-master-view-table');
    if (!table) {
        return;
    }
    const cell = table.querySelector(`tr[data-resource-id="${itemId}"] .column-oerLicence`);
    if (!cell) {
        return;
    }
    const licenceRow = rows(governanceAnswer).find((row) => TERMS.LICENCE === row.term);
    if (!licenceRow) {
        return;
    }
    let mark = cell.querySelector('.oer-value, .oer-value-missing');
    if (!mark) {
        mark = document.createElement('span');
        cell.textContent = '';
        cell.appendChild(mark);
    }
    mark.className = licenceRow.missing ? 'oer-value-missing' : 'oer-value';
    mark.textContent = licenceRow.missing ? Omeka.jsTranslate(licenceRow.missingText) : licenceRow.text;
    updateSealIcon(cell, governanceAnswer.seal);
}

/**
 * TASK-085: the seal icon of the row's Licence cell (`ColumnType\Licence`),
 * after a save, from the answer's `seal.stored`. The server renders it from
 * `common/rea-seal-icon.phtml`; a row that had none gets a copy of the
 * drawer header's icon (same partial), without its label.
 */
function updateSealIcon(cell, seal) {
    if (!seal) {
        return;
    }
    let icon = cell.querySelector('.oer-seal-icon');
    if (!icon && seal.stored) {
        const source = document.querySelector('.oer-detail-panel .oer-panel-meta .oer-seal-icon');
        if (!source) {
            return;
        }
        icon = source.cloneNode(true);
        icon.classList.remove('oer-seal-icon-labelled');
        icon.querySelectorAll('.oer-seal-icon-text').forEach((text) => text.remove());
        icon.setAttribute('role', 'img');
        icon.setAttribute('aria-label', icon.getAttribute('title') || '');
        cell.appendChild(document.createTextNode(' '));
        cell.appendChild(icon);
    }
    if (icon) {
        icon.hidden = !seal.stored;
    }
}

/**
 * Wires one governance area, freshly rendered. Called from the `GOVERNANCE_SLOT`
 * listener `initGovernance()` sets up below, once per slot event — i.e. once
 * per drawer render, same cadence as the direct call this replaced in fix
 * round 1 (see the file docblock). `section` is the exact `.oer-area-governance`
 * element the event handed over, not re-queried from a wider root.
 * @param {Element} section
 */
/**
 * TASK-090 part 3, ruling R2: the seal, when not granted, offers the first
 * field it misses. Only when the curator can edit (`data-governance`).
 */
function addSealFix(section) {
    const seal = section.querySelector('.oer-seal');
    const old = seal ? seal.querySelector('.oer-seal-fix') : null;
    if (old) {
        old.remove();
    }
    const governance = parseGovernance(section);
    if (!seal || !governance || 'granted' === seal.dataset.state) {
        return;
    }
    const term = sealFixTerm(governance);
    if (!term) {
        return;
    }
    const label = (rows(governance).find((row) => row.term === term) || {}).label || '';
    const fix = document.createElement('button');
    fix.type = 'button';
    fix.className = 'button oer-seal-fix';
    fix.dataset.term = term;
    fix.textContent = Omeka.jsTranslate('Completar') + ': ' + Omeka.jsTranslate(label).toLowerCase();
    seal.appendChild(fix);
}

function mountSection(section) {
    const panelEl = section.closest('.oer-detail-panel');
    if (!panelEl) {
        return;
    }

    let governance = null;
    let initial = null;

    let openTerm = null;

    function pens() {
        return Array.from(section.querySelectorAll('.oer-gov-pen'));
    }

    function closeForm() {
        const row = openTerm ? section.querySelector(`.oer-gov-row[data-term="${openTerm}"]`) : null;
        const form = section.querySelector('.oer-governance-edit-form');
        if (form) {
            form.remove();
        }
        if (row) {
            delete row.dataset.editing;
        }
        section.dataset.mode = 'read';
        pens().forEach((pen) => {
            pen.disabled = false;
        });
        const back = openTerm ? section.querySelector(`.oer-gov-pen[data-term="${openTerm}"]`) : null;
        governance = null;
        initial = null;
        openTerm = null;
        if (back) {
            back.focus();
        }
        addSealFix(section);
    }

    /** TASK-090 part 3: one field opens in its own row; the other pencils wait. */
    function openField(term) {
        governance = parseGovernance(section);
        const row = section.querySelector(`.oer-gov-row[data-term="${term}"]`);
        if (!governance || !row || openTerm) {
            return;
        }
        const built = buildForm(governance, term);
        initial = built.initial;
        openTerm = term;
        row.dataset.editing = 'true';
        row.querySelector('dd').appendChild(built.formEl);
        section.dataset.mode = 'edit';
        pens().forEach((pen) => {
            pen.disabled = true;
        });
        const fix = section.querySelector('.oer-seal-fix');
        if (fix) {
            fix.remove();
        }
        const first = built.formEl.querySelector('select, input');
        if (first) {
            first.focus();
        }
    }

    function submit() {
        const formEl = section.querySelector('.oer-governance-edit-form');
        if (!formEl || !governance) {
            return;
        }
        clearFormErrors(formEl);
        const state = collectFormState(formEl, initial);
        if (!Object.keys(state).length) {
            // Nothing the curator actually changed: same outcome as Cancel,
            // no round trip to a server that would answer `unchanged` anyway.
            closeForm();
            return;
        }
        const clientErrors = validate(state);
        if (Object.keys(clientErrors).length) {
            renderFieldErrors(formEl, clientErrors);
            return;
        }

        const pairs = buildPairs(governance.id, buildPayload(state), governance.csrf);
        const saveButton = formEl.querySelector('.oer-governance-save');
        if (saveButton) {
            saveButton.disabled = true;
        }
        $.post(section.dataset.governanceApplyUrl, $.param(pairs))
            .done((response) => {
                if (!response.updated) {
                    if (response.errors) {
                        renderFieldErrors(formEl, response.errors);
                        return;
                    }
                    const code = response.error || (response.unchanged ? 'unchanged' : 'unexpected');
                    showFormError(formEl, messageFor(
                        code,
                        Omeka.jsTranslate('Error inesperado; inténtalo de nuevo.')
                    ));
                    return;
                }

                const itemId = governance.id;
                const csrf = governance.csrf;
                renderReadRows(section, response);
                renderSeal(section, response.seal);
                updateLicenceCell(itemId, response);
                // TASK-065 (spec A6): the server places and words the issues;
                // only the integrity pieces of the panel are swapped.
                refreshIntegrity(panelEl, itemId);
                panelEl.dispatchEvent(new CustomEvent(CURATION_SAVED));
                // Refresh the embedded snapshot so a second «Editar» starts
                // from what was just saved, not the page's original load —
                // the CSRF hash is not part of the answer, so it is carried
                // over from what this same load already minted.
                section.dataset.governance = JSON.stringify({
                    id: itemId,
                    values: response.values,
                    licenceStatus: response.licenceStatus,
                    options: response.options,
                    notices: response.notices,
                    defaultRightsHolder: response.defaultRightsHolder,
                    csrf
                });
                closeForm();
            })
            .fail(() => {
                showFormError(formEl, Omeka.jsTranslate('No se pudo guardar.'));
            })
            .always(() => {
                if (saveButton) {
                    saveButton.disabled = false;
                }
            });
    }

    $(section).on('click', '.oer-gov-pen', function () {
        openField(this.dataset.term);
    });
    $(section).on('click', '.oer-seal-fix', function () {
        openField(this.dataset.term);
    });
    $(section).on('click', '.oer-governance-add-author', () => addAuthorRow(section.querySelector('.oer-governance-edit-form')));
    $(section).on('click', '.oer-governance-remove-author', function () {
        $(this).closest('.oer-governance-author-row').remove();
    });
    $(section).on('click', '.oer-governance-cancel', closeForm);
    $(section).on('click', '.oer-governance-save', submit);
    // Esc cancels the open field (review focus 2).
    $(section).on('keydown', '.oer-governance-edit-form', (event) => {
        // Only the field closes, not the drawer behind it (drawer.js listens on document).
        if ('Escape' === event.key) {
            event.preventDefault();
            event.stopPropagation();
            closeForm();
        }
    });
    addSealFix(section);
}

/**
 * Entry point, called once from `main.js` — same call shape as
 * `initRecatalog(config)` and the rest of the UI modules `main.js` bootstraps.
 * No `config` parameter: unlike those, nothing here reads the page-level
 * config object (see the file docblock for where its data comes from
 * instead), so there is nothing to pass — the same shape `initWorkflowDrawer()`
 * and `initSearchForm()` already use for the same reason.
 */
export function initGovernance() {
    document.addEventListener(GOVERNANCE_SLOT, (event) => {
        mountSection(event.detail.section);
    });
}
