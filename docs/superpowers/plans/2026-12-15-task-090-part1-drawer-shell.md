# TASK-090 part 1: drawer shell, single width, own identity — implementation plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** The detail drawer always has one width, and its header, flow bar and tabs take the identity of ADR-0024, under a new ADR-0032.

**Architecture:**
- A new stylesheet, `asset/css/oer-drawer.css`, owns the drawer.
  - It declares the width.
  - It declares the ADR-0024 tokens and fonts once, for both `#oer-detail-sidebar` and `.oer-align-editor`.
  - It restyles the header, the flow bar and the tabs.
- The `oer-editing` widening goes.
- Markup only gains two classes in `drawer-details.phtml`.
- No PHP logic, endpoint or JS behaviour changes.

**Tech stack:**
- Omeka S 4.2 admin views (PHTML);
- plain CSS;
- ES modules in `asset/js`;
- `node --test` for JS and CSS checks (`make test-js`);
- PHPUnit (`make test`) and PHPCS (`make lint`).

**Spec:** `docs/superpowers/specs/2026-12-15-task-090-drawer-redesign-design.md`, section «Part 1». It was approved by the owner on 2026-12-15 together with the prototype <https://claude.ai/artifact/Qhq4aK1dFmQ5VAT88bUfwD>.

**Scope:** part 1 only. Parts 2, 3 and 4 get their own plans after this part merges.

## Global constraints

- Minimum PHP 8.2 (ADR-0030).
- Keep the owner's Makefile unchanged.
- No PHPStan or Psalm, no new dependencies, no CDN: fonts stay bundled under `asset/fonts/`.
- UI strings in Spanish. Code comments, docs, commits and the PR in English.
- Commit messages end with the line `Written with Claude Opus 5.5.` and carry no `Co-Authored-By`.
- The panel stays in the native sidebar (ADR-0017).
- The master view, `#oer-batch-sidebar` and the rest of the admin keep ADR-0014.
- One width for `#oer-detail-sidebar`: `clamp(36rem, 76vw, 82rem)`.
- Token values are exactly those of ADR-0024, with no new colours. Every text pair stays ≥ 4.5:1 and every control boundary ≥ 3:1 (WCAG 2.2 AA).
- Behaviour of «Confirmar y publicar», «Rechazar…», «Descartar…», «Despublicar…» and «Reabrir» (`workflowDrawer.js`) is unchanged.
- Container harnesses stay read-only. The browser check uses the logged-in container and writes nothing.

## Review focus

1. **Viewport narrower than 36rem (576 px).**
   - Expected: the drawer never overflows the window. Its `max-width` is `100vw`.
   - Pinned in Task 1.
2. **«Mis propuestas» opens the same drawer.**
   - Expected: it loads `oer-drawer.css` too, or the proposer sees the old look and the old width.
   - Pinned in Task 1, through `panelStylesheets.test.js`.
3. **The batch sidebar.**
   - Expected: `#oer-batch-sidebar` keeps `clamp(26rem, 40vw, 44rem)` and its admin look.
   - Pinned in Task 1.
4. **A reason form is open** (after clicking «Rechazar…»).
   - Expected: the quiet toggle still shows it is the open one (`aria-expanded="true"` styled).
   - Pinned in Task 3.
5. **The editor's own tokens.**
   - Expected: removing the token block from `oer-alignment-editor.css` must not leave the editor unstyled. The tokens are declared once, for both roots.
   - Pinned in Task 2.

---

### Task 1: one drawer width

**Files:**
- Create: `asset/css/oer-drawer.css`
- Create: `test/js/drawerShell.test.js`
- Modify: `asset/css/oer-master-view.css:1542-1545` (selector) and `:2133-2138` (delete the `oer-editing` rule)
- Modify: `asset/js/ui/drawerDetails.js:265-273` and `:283-287` (delete the `oer-editing` class handling)
- Modify: `view/oer-manager/admin/index/index.phtml:27` and `view/oer-manager/admin/index/my-proposals.phtml:27` (load the new sheet)
- Modify: `test/js/panelStylesheets.test.js:12`

**Interfaces:**
- **Produces:** `asset/css/oer-drawer.css`, loaded by every view that opens the detail panel. Tasks 2 and 3 append to it.

- [ ] **Step 1: Write the failing test**

`test/js/drawerShell.test.js`:

```js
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
```

Then add the new sheet to `test/js/panelStylesheets.test.js` line 12:

```js
const PANEL_STYLESHEETS = ['css/oer-master-view.css', 'css/oer-alignment-editor.css', 'css/oer-drawer.css'];
```

- [ ] **Step 2: Run the tests to verify they fail**

Run: `node --test test/js/drawerShell.test.js test/js/panelStylesheets.test.js`
Expected: FAIL. `drawerShell.test.js` throws ENOENT on `asset/css/oer-drawer.css`, and `panelStylesheets` fails with «index.phtml loads css/oer-drawer.css».

- [ ] **Step 3: Create the stylesheet with the width**

`asset/css/oer-drawer.css`:

```css
/*
 * The detail drawer's own look (TASK-090, ADR-0032, which extends ADR-0024
 * from the alignment editor to the whole drawer). Scope: every rule hangs
 * from #oer-detail-sidebar or .oer-align-editor; the master view and the
 * batch sidebar keep ADR-0014 (oer-master-view.css).
 */

/* One width in every tab and mode (spec «Part 1»): the cataloguing editor's
   width, so switching tab or opening the editor never makes the panel jump.
   `max-width` keeps it inside a window narrower than 36rem. The core slides
   the sidebar with `left`; oer-master-view.css pins `right: 0` when active,
   so only the width is declared here. */
#oer-detail-sidebar {
    width: clamp(36rem, 76vw, 82rem);
    max-width: 100vw;
}
```

- [ ] **Step 4: Stop the master view sheet from sizing the detail drawer**

In `asset/css/oer-master-view.css`, replace lines 1542-1545:

```css
#oer-detail-sidebar,
#oer-batch-sidebar {
    width: clamp(26rem, 40vw, 44rem);
}
```

with:

```css
/* The detail drawer's width lives in oer-drawer.css (TASK-090). */
#oer-batch-sidebar {
    width: clamp(26rem, 40vw, 44rem);
}
```

Then delete the whole `oer-editing` block at lines 2133-2138:

```css
/* TASK-065 B8: the sidebar widens while editing for the master-detail editor
   (ADR-0024); any re-render brings it back. The editor's look lives in
   oer-alignment-editor.css. */
#oer-detail-sidebar.oer-editing {
    width: clamp(36rem, 76vw, 82rem);
}
```

- [ ] **Step 5: Remove the class handling from the drawer script**

In `asset/js/ui/drawerDetails.js`, delete these lines (around 268-273):

```js
        // TASK-065 part B (spec B1): the sidebar widens while editing; the
        // next render (Confirm, Cancel, undo) brings it back.
        const sidebar = document.getElementById('oer-detail-sidebar');
        if (sidebar) {
            sidebar.classList.add('oer-editing');
        }
```

and these (around 284-287):

```js
        const sidebar = document.getElementById('oer-detail-sidebar');
        if (sidebar) {
            sidebar.classList.remove('oer-editing');
        }
```

Read the surrounding function before deleting. If `sidebar` is used again later in the same function, keep the `const sidebar = …` line and delete only the `classList` call and its `if`.

- [ ] **Step 6: Load the sheet in both panel views**

In `view/oer-manager/admin/index/index.phtml` and `view/oer-manager/admin/index/my-proposals.phtml`, after the line that appends `css/oer-alignment-editor.css`, add:

```php
// TASK-090 / ADR-0032: the detail drawer's width, tokens and shell look.
$this->headLink()->appendStylesheet($this->assetUrl('css/oer-drawer.css', 'OERManager'));
```

- [ ] **Step 7: Run the tests to verify they pass**

Run: `node --test test/js/drawerShell.test.js test/js/panelStylesheets.test.js`
Expected: PASS, every test.

- [ ] **Step 8: Run the whole JS suite**

Run: `make test-js`
Expected: every test passes, the count is today's 329 plus the new ones, and there are 0 failures.

- [ ] **Step 9: Commit**

```bash
git add asset/css/oer-drawer.css asset/css/oer-master-view.css asset/js/ui/drawerDetails.js \
  view/oer-manager/admin/index/index.phtml view/oer-manager/admin/index/my-proposals.phtml \
  test/js/drawerShell.test.js test/js/panelStylesheets.test.js
git commit -m "feat: TASK-090 one detail drawer width in every tab and mode

Written with Claude Opus 5.5."
```

---

### Task 2: tokens and fonts declared once for the whole drawer

**Files:**
- Modify: `asset/css/oer-drawer.css` (append)
- Modify: `asset/css/oer-alignment-editor.css:1-55` (remove the `@font-face` rules and the token block, and update the header comment)
- Modify: `test/js/editorContrast.test.js:10` (read the tokens from `oer-drawer.css`)
- Modify: `test/js/drawerShell.test.js` (append)

**Interfaces:**
- **Consumes:** `asset/css/oer-drawer.css` from Task 1.
- **Produces:**
  - the custom properties `--ae-ground`, `--ae-surface`, `--ae-ink`, `--ae-muted`, `--ae-rule`, `--ae-control`, `--ae-accent`, `--ae-accent-ink`, `--ae-accent-soft`, `--ae-on-accent`, `--ae-ai`, `--ae-ai-soft`, `--ae-ai-line`, `--ae-unfit`, `--ae-unfit-soft`, `--ae-added`, `--ae-added-soft`, `--ae-removed`, `--ae-removed-soft`, `--ae-danger`, `--ae-sans` and `--ae-mono`;
  - defined on both `#oer-detail-sidebar` and `.oer-align-editor`;
  - Task 3 and the later parts use them.

- [ ] **Step 1: Write the failing test**

Append to `test/js/drawerShell.test.js`:

```js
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
```

Then change `test/js/editorContrast.test.js` line 10 so the measured tokens are the ones actually declared:

```js
const css = readFileSync(new URL('../../asset/css/oer-drawer.css', import.meta.url), 'utf8');
```

- [ ] **Step 2: Run the tests to verify they fail**

Run: `node --test test/js/drawerShell.test.js test/js/editorContrast.test.js`
Expected: FAIL. «los tokens y las fuentes se declaran una sola vez» fails, and `editorContrast` fails «los tokens del editor existen».

- [ ] **Step 3: Move the fonts and tokens into the drawer sheet**

Append to `asset/css/oer-drawer.css`. The values are byte-for-byte those of ADR-0024, now declared once for both roots:

```css
@font-face {
    font-family: "OER Public Sans";
    src: url("../fonts/public-sans-latin-wght-normal.woff2") format("woff2");
    font-weight: 100 900;
    font-style: normal;
    font-display: swap;
}

@font-face {
    font-family: "OER Plex Mono";
    src: url("../fonts/ibm-plex-mono-latin-500-normal.woff2") format("woff2");
    font-weight: 500;
    font-style: normal;
    font-display: swap;
}

/* ADR-0024 point 3, extended by ADR-0032: declared once, measured by
   test/js/editorContrast.test.js. The editor keeps the same names. */
#oer-detail-sidebar,
.oer-align-editor {
    --ae-ground: #F4F6F8;
    --ae-surface: #FFFFFF;
    --ae-ink: #18212F;
    --ae-muted: #5B6474;
    --ae-rule: #DCE1E8;
    --ae-control: #7C8695;
    --ae-accent: #0B6B5E;
    --ae-accent-ink: #0B6B5E;
    --ae-accent-soft: #E3F2EF;
    --ae-on-accent: #FFFFFF;
    --ae-ai: #4A3196;
    --ae-ai-soft: #EEE9FB;
    --ae-ai-line: #CFC4F2;
    --ae-unfit: #7A3A00;
    --ae-unfit-soft: #FDF0E1;
    --ae-added: #08493F;
    --ae-added-soft: #E3F2EF;
    --ae-removed: #8A2222;
    --ae-removed-soft: #FBE9E9;
    --ae-danger: #A12C2C;
    --ae-sans: "OER Public Sans", system-ui, -apple-system, "Segoe UI", sans-serif;
    --ae-mono: "OER Plex Mono", ui-monospace, "SFMono-Regular", Menlo, monospace;
}

/* The drawer's ground and type. The admin gives every `button` a shadow and
   styles bare header/footer (editorMarkup.test.js); the drawer resets the
   shadow under its own root. */
#oer-detail-sidebar {
    background: var(--ae-ground);
    color: var(--ae-ink);
    font-family: var(--ae-sans);
}

#oer-detail-sidebar button,
#oer-detail-sidebar .button {
    box-shadow: none;
}
```

- [ ] **Step 4: Remove the duplicates from the editor sheet**

In `asset/css/oer-alignment-editor.css`:

1. Delete both `@font-face { … }` blocks.
2. Delete the first `.oer-align-editor { --ae-ground: … --ae-mono: …; }` block, the one that holds only custom properties.
3. Keep the second `.oer-align-editor { container-type: … }` frame rule and everything after it.
4. Replace the header comment with:

```css
/*
 * The curricular alignment editor's own look (ADR-0024, spec B8 of TASK-065).
 * Scope: every rule hangs from .oer-align-editor. Its fonts and tokens are
 * declared once in oer-drawer.css (ADR-0032), which every view that opens
 * the panel loads; their contrast is pinned by test/js/editorContrast.test.js.
 */
```

- [ ] **Step 5: Run the tests to verify they pass**

Run: `node --test test/js/drawerShell.test.js test/js/editorContrast.test.js test/js/editorMarkup.test.js`
Expected: PASS, every test.

- [ ] **Step 6: Run the whole JS suite**

Run: `make test-js`
Expected: 0 failures.

- [ ] **Step 7: Commit**

```bash
git add asset/css/oer-drawer.css asset/css/oer-alignment-editor.css \
  test/js/drawerShell.test.js test/js/editorContrast.test.js
git commit -m "refactor: TASK-090 declare the ADR-0024 tokens and fonts once for the drawer

Written with Claude Opus 5.5."
```

---

### Task 3: header, flow bar and tabs in the drawer's look

**Files:**
- Modify: `view/oer-manager/admin/index/drawer-details.phtml`:
  - around line 335: the publish button gets `oer-dr-primary`;
  - around line 341: the reopen button gets `oer-dr-quiet`;
  - around line 346: each reason toggle gets `oer-dr-quiet`.
- Modify: `asset/css/oer-drawer.css` (append)
- Modify: `test/js/drawerShell.test.js` (append)

**Interfaces:**
- **Consumes:** the tokens from Task 2.
- **Produces:**
  - the classes `oer-dr-primary` and `oer-dr-quiet`, button roles that later parts reuse;
  - the restyled `.oer-panel-title`, `.oer-panel-header`, `.oer-workflow-bar` and `.oer-panel-tabs` under `#oer-detail-sidebar`.

- [ ] **Step 1: Write the failing test**

Append to `test/js/drawerShell.test.js`:

```js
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
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `node --test test/js/drawerShell.test.js`
Expected: FAIL on the three new tests.

- [ ] **Step 3: Add the role classes to the flow bar**

In `view/oer-manager/admin/index/drawer-details.phtml`, make three changes.

The publish form's button (around line 335):

```php
                <button type="submit" class="button oer-dr-primary"><?php echo $escape($translate('Confirmar y publicar')); ?></button>
```

The reopen form's button (around line 341):

```php
                <button type="submit" class="button oer-dr-quiet"><?php echo $escape($translate('Reabrir')); ?></button>
```

The reason toggles (around line 346). Keep `oer-workflow-reason-toggle`, which `workflowDrawer.js` binds to:

```php
            <button type="button" class="button oer-dr-quiet oer-workflow-reason-toggle" aria-expanded="false"
```

- [ ] **Step 4: Style the shell**

Append to `asset/css/oer-drawer.css`:

```css
/* ---- Header: title, then thumbnail + meta on one compact row ---------- */

/* The admin paints `.sidebar h3` as a grey band; the drawer's title reads as
   the heading of a white header instead. */
#oer-detail-sidebar .oer-panel-title {
    margin: 0;
    padding: 16px 24px 4px;
    background: var(--ae-surface);
    border: 0;
    color: var(--ae-ink);
    font-family: var(--ae-sans);
    font-size: 20px;
    font-weight: 700;
    line-height: 1.25;
    text-transform: none;
    letter-spacing: normal;
}

#oer-detail-sidebar .oer-panel-header {
    margin: 0;
    padding: 8px 24px 16px;
    gap: 16px;
    background: var(--ae-surface);
    border-bottom: 1px solid var(--ae-rule);
}

#oer-detail-sidebar .oer-panel-thumb {
    width: 48px;
    height: 48px;
    border-color: var(--ae-rule);
    border-radius: 6px;
}

#oer-detail-sidebar .oer-panel-meta {
    flex: 1;
    gap: 4px 14px;
    font-size: 13px;
    color: var(--ae-muted);
}

#oer-detail-sidebar .oer-drawer-edit-link {
    margin-left: auto;
    color: var(--ae-accent-ink);
}

/* ---- Flow bar: state left, quiet actions, one primary at the end ------- */

#oer-detail-sidebar .oer-panel-workflow {
    margin: 0;
    padding: 12px 24px;
    background: var(--ae-surface);
    border-bottom: 1px solid var(--ae-rule);
}

#oer-detail-sidebar .oer-workflow-bar {
    gap: 8px;
}

#oer-detail-sidebar .oer-workflow-state {
    margin-right: auto;
}

/* The forms are flex items of the bar; the publish form goes last. */
#oer-detail-sidebar .oer-workflow-bar > .oer-drawer-publish-form {
    order: 2;
}

#oer-detail-sidebar .oer-dr-primary,
#oer-detail-sidebar .oer-dr-quiet {
    min-height: 38px;
    padding: 0 14px;
    border-radius: 6px;
    font-family: var(--ae-sans);
    font-size: 14px;
    font-weight: 600;
    line-height: 36px;
}

#oer-detail-sidebar .oer-dr-primary {
    background: var(--ae-accent);
    border: 1px solid var(--ae-accent);
    color: var(--ae-on-accent);
}

#oer-detail-sidebar .oer-dr-primary:hover {
    background: var(--ae-added);
    border-color: var(--ae-added);
}

#oer-detail-sidebar .oer-dr-quiet {
    background: transparent;
    border: 1px solid transparent;
    color: var(--ae-muted);
}

#oer-detail-sidebar .oer-dr-quiet:hover {
    background: var(--ae-ground);
    color: var(--ae-ink);
}

/* The toggle whose reason form is open keeps a visible boundary. */
#oer-detail-sidebar .oer-dr-quiet[aria-expanded="true"] {
    border-color: var(--ae-control);
    color: var(--ae-ink);
}

#oer-detail-sidebar .oer-dr-primary:focus-visible,
#oer-detail-sidebar .oer-dr-quiet:focus-visible {
    outline: 3px solid var(--ae-accent);
    outline-offset: 2px;
}

/* ---- Tabs: underline and counts, as the editor's tabs ------------------ */

#oer-detail-sidebar .oer-panel-tabs {
    margin: 0;
    padding: 0 24px;
    background: var(--ae-surface);
    border-bottom: 1px solid var(--ae-rule);
}

#oer-detail-sidebar .oer-panel-tabs ul {
    display: flex;
    gap: 24px;
    border: 0;
}

#oer-detail-sidebar .oer-panel-tabs li,
#oer-detail-sidebar .oer-panel-tabs li.active {
    margin: 0;
    background: none;
    border: 0;
}

#oer-detail-sidebar .oer-panel-tabs [role="tab"] {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 12px 4px 9px;
    background: none;
    border: 0;
    border-bottom: 3px solid transparent;
    border-radius: 0;
    color: var(--ae-muted);
    font-family: var(--ae-sans);
    font-size: 15px;
    font-weight: 600;
    text-decoration: none;
}

#oer-detail-sidebar .oer-panel-tabs [role="tab"][aria-selected="true"] {
    color: var(--ae-ink);
    border-bottom-color: var(--ae-accent);
}

#oer-detail-sidebar .oer-panel-tabs [role="tab"]:focus-visible {
    outline: 3px solid var(--ae-accent);
    outline-offset: 2px;
}

#oer-detail-sidebar .oer-panel-tabpanel {
    padding: 20px 24px;
}
```

- [ ] **Step 5: Run the tests to verify they pass**

Run: `node --test test/js/drawerShell.test.js`
Expected: PASS, every test.

- [ ] **Step 6: Run every suite and the linter**

Run: `make lint && make test && make test-js`
Expected: lint clean. PHPUnit passes, 1387 tests or more, with 0 failures. JS suite has 0 failures.

- [ ] **Step 7: Commit**

```bash
git add view/oer-manager/admin/index/drawer-details.phtml asset/css/oer-drawer.css test/js/drawerShell.test.js
git commit -m "feat: TASK-090 header, flow bar and tabs in the drawer's own look

Written with Claude Opus 5.5."
```

---

### Task 4: ADR-0032 and the governance records

**Files:**
- Create: `docs/decisions/0032-drawer-own-identity.md`
- Modify: `docs/decisions/0024-*.md` (status line)
- Modify: `docs/backlog.md` (TASK-090 row: status `en curso`, with a progress note)
- Modify: `docs/project-memory.md` (append one entry)

**Interfaces:**
- **Consumes:** nothing from earlier tasks.
- **Produces:** ADR-0032, which later parts cite.

- [ ] **Step 1: Write ADR-0032**

`docs/decisions/0032-drawer-own-identity.md`:

```markdown
# ADR-0032: The detail drawer takes the alignment editor's own identity

## Estado

**Aceptado (2026-12-15)** by the owner, with the TASK-090 spec and its prototype
(<https://claude.ai/artifact/Qhq4aK1dFmQ5VAT88bUfwD>). It extends ADR-0024 from the alignment
editor to the whole detail drawer (`#oer-detail-sidebar`). It is a further, scoped exception to
ADR-0014 rule 1, and it replaces no ADR.

## Contexto

ADR-0024 gave the curricular alignment editor its own type, palette and components, and kept the rest
of the drawer in the admin's style (ADR-0014). On 2026-12-15 the owner reviewed the drawer:

- every switch between reading and editing made the panel jump in width;
- the drawer then read as two products, grey admin chrome around a styled editor.

The owner asked for a redesign of every tab, and chose the editor's identity for the whole drawer.

## Alternativas consideradas

- **A) Keep ADR-0014 outside the editor.** It needs no decision, but the visual jump between tabs and
  editor stays, and the owner rejected it.
- **B) Own identity for the whole module.** The master view and the batch sidebar would stop reading
  as part of the admin. ADR-0014 avoided exactly that risk, for screens that work as they are.
- **C) Own identity for the detail drawer only.** It is scoped to one surface that is already a
  deliberate workspace.

## Decisión

**Option C**, with the limits of ADR-0024, now applied to `#oer-detail-sidebar`:

1. **Scope.** The rules live in `asset/css/oer-drawer.css`, every selector under `#oer-detail-sidebar`
   or `.oer-align-editor`. A test pins that. The master view, the batch sidebar and the rest of the
   admin keep ADR-0014.
2. **Fonts.** Public Sans and IBM Plex Mono, bundled and declared once. Never from a CDN.
3. **Palette.** The ADR-0024 tokens, declared once for both roots. Every text pair is measured at
   4.5:1 and every control boundary at 3:1 by `test/js/editorContrast.test.js`.
4. **ADR-0014 rules 2–4 still hold:** shape as well as colour for states the curator acts on, no admin
   red for links, and severity named in text.
5. **Native controls stay native.**
6. **One width.** The drawer measures `clamp(36rem, 76vw, 82rem)`, at most `100vw`, in every tab and
   mode. It no longer widens while editing.

## Consecuencias

- The drawer reads as one tool. A curator no longer sees it change size or style when re-cataloguing.
- The drawer covers most of the master table while open, as the editor already did.
- Parts 2–4 of TASK-090 (Curriculum, Governance, Resource and History) build on these tokens and on
  the button roles `oer-dr-primary` and `oer-dr-quiet`.
- A later change to the palette is measured once and applies to the whole drawer.
```

- [ ] **Step 2: Mark ADR-0024 as extended**

In `docs/decisions/0024-*.md`, append this paragraph after the first paragraph under `## Estado`:

```markdown
**Extended by [ADR-0032](0032-drawer-own-identity.md) (2026-12-15):** the identity now covers the whole
detail drawer, and its fonts and tokens are declared once in `asset/css/oer-drawer.css`.
```

- [ ] **Step 3: Update the backlog row and the project memory**

In `docs/backlog.md`, in the TASK-090 row:

- change the status cell from `pendiente` to `en curso`;
- add `ADR-0032` to its linked IDs;
- append this sentence to its description:

```
**2026-12-15:** spec and prototype approved; part 1 (one width, shell, ADR-0032) delivered.
```

Append to `docs/project-memory.md`:

```markdown
- **ADR-0032, TASK-090 part 1 (2026-12-15): the detail drawer has one width and the editor's identity.**
  The owner approved the drawer redesign spec and its prototype. The drawer measures
  `clamp(36rem, 76vw, 82rem)` in every tab and mode, so the `oer-editing` widening is gone. The
  ADR-0024 fonts and tokens are declared once in `oer-drawer.css` for `#oer-detail-sidebar` and
  `.oer-align-editor`, and their contrast is still measured by test. The header, flow bar (one primary
  action) and tabs take the editor's look. Parts 2–4 (Curriculum selector after eXeLearning's LOMLOE
  iDevice, Governance field by field, Resource and History) follow, each with its own plan.
```

- [ ] **Step 4: Commit**

```bash
git add docs/decisions/0032-drawer-own-identity.md docs/decisions/0024-*.md docs/backlog.md docs/project-memory.md
git commit -m "docs: ADR-0032, the detail drawer takes the editor's identity (TASK-090 part 1)

Written with Claude Opus 5.5."
```

---

### Task 5: browser check and PR

**Files:** none changed, unless the check finds a fault. A fault goes back to the task that owns it, with a failing test first.

- [ ] **Step 1: Serve the branch in the container**

The container mounts the main working tree, which is already on this branch, so nothing to switch.

Run: `git branch --show-current`
Expected: `feature/task-090-drawer-redesign`

- [ ] **Step 2: Check at 1440 × 900 in a logged-in admin**

- Open `http://localhost:8080/admin/oer-manager` and the drawer of item 63458.
- Measure `#oer-detail-sidebar` with `getBoundingClientRect().width`. It should be 1094 px in Currículo, Gobernanza, Recurso and Historial.
- Open «Re-catalogar»: still 1094 px. Press «Cancelar»: still 1094 px. Do not confirm anything.
- Check that the title, a 48 px thumbnail and the meta are on one row, with «Abrir en el editor de Omeka» at the end.
- Check the flow bar: «Propuesto», then «Rechazar…» and «Descartar…» quiet, then «Confirmar y publicar» as the only green button.
- Click «Rechazar…»: the form opens and the toggle shows a boundary. Press «Cancelar»; submit nothing.
- Check that the tabs are underlined in green on the active one, and that the Currículo count is still visible.
- Move between the tabs with the arrow keys: focus is visible and the panel switches.

- [ ] **Step 3: Check at 860 × 900 and at 520 × 900**

- At 860 px: the drawer is 653.6 px (76vw), with no horizontal page scroll.
- At 520 px: the drawer is at most 520 px (100vw) and does not overflow.

- [ ] **Step 4: Check «Mis propuestas»**

Open `http://localhost:8080/admin/oer-manager/my-proposals` and a drawer there. It should have the same width and look.

- [ ] **Step 5: Push and open the PR**

```bash
git push -u origin feature/task-090-drawer-redesign
gh pr create --base main --title "feat: TASK-090 part 1, one drawer width and the editor's identity (ADR-0032)" --body "<summary of Tasks 1-4, the test counts, and the browser check at 1440, 860 and 520 px>

🤖 Generated with [Claude Code](https://claude.com/claude-code)"
```

The PR body lists:
- what changed;
- ADR-0032;
- `make lint`, `make test` and `make test-js` results;
- the browser measurements from steps 2–4.

Do not merge: the owner merges on request.
