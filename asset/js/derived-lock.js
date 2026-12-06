/**
 * TASK-085: on Omeka's item add/edit form, the values the module derives on
 * every save (`api.hydrate.post`) are shown read only: the REA seal
 * (`schema:additionalType`, ReaSealWriter) and the stage subject
 * (`lrmi:educationalAlignment`, TASK-076 DerivedSubjectWriter). The server
 * overwrites them whatever the form sends; this only stops offering controls
 * that cannot work.
 *
 * Only while the form's class is `lrmi:LearningResource`, the one the writers
 * act on: another item may use `schema:additionalType` by hand. Omeka builds
 * the property fields client-side and rebuilds them on a template change
 * (`resource-form.js`), so the lock re-applies on every mutation of
 * `#properties` and on every class change; it is idempotent.
 *
 * Markup (Omeka 4.2, `common/resource-form-templates.phtml` and
 * `data-type-wrapper.phtml`): `.resource-property[data-property-term]` holds
 * `.inputs` > `.values` > `.value` (`.input-body`, `.input-footer .actions`)
 * and `.add-values`; `#property-selector li[data-property-term]` adds a field;
 * class options carry `data-term`.
 */
export const REA_CLASS = 'lrmi:LearningResource';

/** @type {Record<string, string>} derived term => note shown in its field */
export const DERIVED = {
  'schema:additionalType': 'Lo calcula el módulo a partir de la licencia, la autoría y el titular de derechos.',
  'lrmi:educationalAlignment': 'Lo calcula el módulo a partir de la materia (schema:about).',
};

export const LOCKED = 'oer-derived-locked';
const NOTE_CLASS = 'oer-derived-note';
const STYLE_ID = 'oer-derived-lock-style';
const STYLE = `.${LOCKED} .add-values, .${LOCKED} .input-footer .actions, .${LOCKED} .sortable-handle { display: none !important; }
.${NOTE_CLASS} { margin: 0 0 0.5em; font-style: italic; }`;

/** True when the form's chosen class is the REA class. */
export function isReaForm(doc) {
  const select = doc.querySelector('select[name="o:resource_class[o:id]"]');
  const option = select && select.selectedOptions ? select.selectedOptions[0] : null;
  return !!option && option.getAttribute('data-term') === REA_CLASS;
}

/**
 * Blocks the field's add, remove, visibility and resource-picker controls.
 * Registered once per field; it only acts while the field is locked.
 */
function blockControls(field) {
  if (field.getAttribute('data-oer-derived-guard') === '1') {
    return;
  }
  field.setAttribute('data-oer-derived-guard', '1');
  field.addEventListener('click', (event) => {
    if (!field.classList.contains(LOCKED)) {
      return;
    }
    const control = event.target && event.target.closest ? event.target.closest('a, button') : null;
    if (!control || control.matches('.collapse, .expand')) {
      return;
    }
    event.preventDefault();
    event.stopImmediatePropagation();
  }, true);
}

function inputsOf(field) {
  return Array.from(field.querySelectorAll('textarea, input:not([type="hidden"])'));
}

export function lockField(field, note, translate) {
  field.classList.add(LOCKED);
  blockControls(field);
  inputsOf(field).forEach((input) => {
    input.readOnly = true;
    input.setAttribute('aria-readonly', 'true');
  });
  const inputs = field.querySelector('.inputs');
  if (inputs && !inputs.querySelector(`.${NOTE_CLASS}`)) {
    const p = field.ownerDocument.createElement('p');
    p.className = NOTE_CLASS;
    p.textContent = translate(note);
    inputs.insertBefore(p, inputs.firstChild);
  }
}

export function unlockField(field) {
  if (!field.classList.contains(LOCKED)) {
    return;
  }
  field.classList.remove(LOCKED);
  inputsOf(field).forEach((input) => {
    input.readOnly = false;
    input.removeAttribute('aria-readonly');
  });
  field.querySelectorAll(`.${NOTE_CLASS}`).forEach((note) => note.remove());
}

/** Locks or unlocks every derived field, and its entry in the property selector. Returns how many it locked. */
export function applyLocks(doc, translate = (text) => text) {
  const rea = isReaForm(doc);
  let locked = 0;
  Object.entries(DERIVED).forEach(([term, note]) => {
    doc.querySelectorAll(`.resource-property[data-property-term="${term}"]:not(.template)`).forEach((field) => {
      if (rea) {
        lockField(field, note, translate);
        locked += 1;
      } else {
        unlockField(field);
      }
    });
    doc.querySelectorAll(`#property-selector li[data-property-term="${term}"]`).forEach((li) => {
      li.hidden = rea;
    });
  });
  return locked;
}

if (typeof document !== 'undefined') {
  const translate = (text) => (window.Omeka && Omeka.jsTranslate ? Omeka.jsTranslate(text) : text);
  const run = () => {
    if (!document.getElementById(STYLE_ID)) {
      const style = document.createElement('style');
      style.id = STYLE_ID;
      style.textContent = STYLE;
      document.head.appendChild(style);
    }
    applyLocks(document, translate);
    const select = document.querySelector('select[name="o:resource_class[o:id]"]');
    if (select) {
      select.addEventListener('change', () => applyLocks(document, translate));
    }
    const properties = document.getElementById('properties');
    if (properties) {
      new MutationObserver(() => applyLocks(document, translate))
        .observe(properties, { childList: true, subtree: true });
    }
  };
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', run);
  } else {
    run();
  }
}
