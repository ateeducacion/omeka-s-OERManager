# TASK-090 part 3: Governance field by field — implementation plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans. Steps use checkbox (`- [ ]`) syntax.

**Goal:** Each Governance field gets a pencil that edits that field alone, in place, with its own «Guardar» and «Cancelar». The tab-wide «Editar» goes away. The seal becomes a card that can open the missing field, and the technical notices move to a quiet note at the bottom.

**Architecture:**
- **Server markup** (`drawer-details.phtml`): one row per field (`.oer-gov-row[data-term]`). Each row carries a pencil when `canEdit` is true.
- **JS** (`ui/governance.js`): `buildForm(governance, onlyTerm)` builds only that field. `collectFormState` already skips absent fields, and the apply endpoint already takes a partial payload, so **nothing changes on the server**.
- **Pure helper** `sealFixTerm()` in `core/governanceModel.js`.
- **CSS** in `oer-drawer.css`.

**Spec:** `docs/superpowers/specs/2026-12-15-task-090-drawer-redesign-design.md`, «Part 3».

## Global constraints

- The apply endpoint, its CSRF, validation, audit and undo are unchanged. Each save sends one field.
- Spanish UI strings; English code and docs. Commits end with `Written with Claude Opus 5.5.`
- The browser check **never saves**: it opens a field and cancels. The save path is the existing one.

## Rulings

- **R1: no per-field lock.** The spec asked for a lock on fields the curator cannot edit. Permission today is all-or-nothing (`canEdit`) and no per-field reason exists. Without `canEdit`, no pencil is drawn, as «Editar» was not drawn before. Cost if wrong: a later per-field rule adds the lock.
- **R2: the seal's fix button.** It opens the first missing field among licence, authorship and rights holder (`sealFixTerm`). When none is missing (for example, a rights holder that is present but not public), no button is shown; the reason stays in text.

## Review focus

1. **Opening a second pencil while one row is open.** Expected: impossible. The other pencils are disabled until Guardar or Cancelar.
2. **Esc inside the open field.** Expected: cancels, and focus returns to that field's pencil.
3. **A save that fails validation.** Expected: the error shows under that field, and the row stays open.
4. **After a successful save.** Expected: the rows re-render with their pencils, and the seal, licence cell and integrity refresh as today.
5. **Authors.** Expected: the authorship pencil opens the repeatable author rows with «Añadir autor».

### Task 1: `sealFixTerm`

- [ ] Test, appended to `test/js/governanceModel.test.js`:

```js
test('el sello abre el primer campo que le falta', () => {
    assert.equal(sealFixTerm({ values: {} }), TERMS.LICENCE);
    assert.equal(sealFixTerm({ values: { [TERMS.LICENCE]: [{ uri: 'x' }] } }), TERMS.CREATOR);
    assert.equal(sealFixTerm({ values: { [TERMS.LICENCE]: [{ uri: 'x' }], [TERMS.CREATOR]: [{ value: 'A' }] } }), TERMS.RIGHTS_HOLDER);
    assert.equal(sealFixTerm({ values: { [TERMS.LICENCE]: [{ uri: 'x' }], [TERMS.CREATOR]: [{ value: 'A' }], [TERMS.RIGHTS_HOLDER]: [{ value: 'G' }] } }), null);
});
```

- [ ] Implement, in `core/governanceModel.js`:

```js
/** TASK-090 part 3, ruling R2: the field the seal's button opens, or null. */
export function sealFixTerm(governance) {
    const missing = new Set(rows(governance).filter((row) => row.missing).map((row) => row.term));
    return [TERMS.LICENCE, TERMS.CREATOR, TERMS.RIGHTS_HOLDER].find((term) => missing.has(term)) || null;
}
```

### Task 2: rows with pencils

- In `drawer-details.phtml`, the governance `<dl>` becomes one `<div class="oer-gov-row" data-term="…">` per field, each holding `<dt>`, `<dd>` and, with `canEdit`, a pencil:

```php
<button type="button" class="oer-gov-pen" data-term="<?php echo $escape($term); ?>"
        aria-label="<?php echo $escape($translate('Editar') . ' ' . mb_strtolower($termLabels[$term])); ?>">
    <svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4Z"/></svg>
</button>
```

- The `.oer-governance-edit` button is removed.
- `renderReadRows()` in `governance.js` builds the same structure, pencil included when the section carries `data-governance`.

### Task 3: one field at a time

In `governance.js`:
- **`buildForm(governance, onlyTerm)`** builds only the field whose term is `onlyTerm`, plus the error line and the actions.
- **`mountSection`**:
  - `openField(term)` puts the form inside that row's `<dd>` and hides its value (`row.dataset.editing = 'true'`). It disables every other `.oer-gov-pen` and focuses the control.
  - `closeForm()` removes it, re-enables the pencils, and returns focus to the pencil of the term that was open.
  - Esc in the form calls `closeForm()`.
  - `submit()` is unchanged, except that it reads the form from the open row.
- **Seal card:** when `sealFixTerm()` gives a term and `canEdit` is true, the seal paragraph gets a `.oer-seal-fix` button labelled «Completar: <campo>», which calls `openField(term)`.

### Task 4: look

In `oer-drawer.css`:
- rows as a grid `200px minmax(0,1fr) 44px` with a hairline between them;
- the pencil as a 38px icon button in the accent colour, disabled at 0.45 opacity;
- missing values in italics, muted;
- the seal as a card: amber when not granted, accent when granted;
- `.oer-governance-notice` last (`order`) and quiet;
- the open row's form as a flex row with Guardar (primary) and Cancelar (quiet).

### Task 5: browser check (no save), review, PR.
