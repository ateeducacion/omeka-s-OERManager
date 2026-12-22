# TASK-090 part 2b: the LOMLOE-style selector — implementation plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** The editor's navigator is replaced by the selector the owner approved, after eXeLearning's LOMLOE iDevice:
- Etapa and Curso bars;
- a column of subjects with a filter;
- the focused subject's criteria (in competence cards) and knowledge;
- a «Seleccionados» panel.

Checking a leaf derives its course and subject (part 2a).

**Architecture:**
- **A pure model, `asset/js/core/selectorModel.js`.** It turns the cached browse lists and the alignment state into rows for the bars, the subject column and the «Seleccionados» panel, and picks the starting point. Tested with `node --test`.
- **`asset/js/ui/alignmentEditor.js` keeps its exported API.** That is `buildAlignmentEditor`, `openAlignmentEditor`, `proposeIntoEditor`, `showReview`, `showEdit`, `editorPairs` and `editorState`, and `recatalog.js` and `aiPropose.js` are untouched.
- **What is rebuilt:** the navigation part (bars, column, panel) and the leaf checks. Checks now go through `checkLeaf` and `uncheckLeaf`, and «Quitar materia» through `dropSubject`.
- **Unchanged:** the detail tree, the review step, «Sin encajar» and the AI parts.
- **The lists come from the existing `search-terms?browse=1` endpoint.** It serves stages, the courses of a stage (`etapa`) and the subjects of a course (`level`). Each list is cached per panel.

**Tech stack:** jQuery DOM building (as today), ES modules, `node --test`, and CSS in `oer-alignment-editor.css` (ADR-0024 tokens, now declared in `oer-drawer.css`).

**Spec:** `docs/superpowers/specs/2026-12-15-task-090-drawer-redesign-design.md`, Part 2, «Edit mode: the selector». Prototype: <https://claude.ai/artifact/Qhq4aK1dFmQ5VAT88bUfwD>.

## Global constraints

- The RDF shape and the `recatalog-*` contracts are unchanged. The review step, «Confirmar re-catalogación», the audit and undo are unchanged.
- The stage is navigation only and is never written (ADR-0022). A course chosen in the bar only navigates.
- The curriculum is read only. No new endpoint.
- UI strings in Spanish. Code and docs in English.
- Accessibility (NFR-006):
  - native buttons and labelled checkboxes;
  - `aria-pressed` on bar buttons and `aria-current` on the focused subject;
  - counts in a polite live region;
  - visible focus.
- Commits end with `Written with Claude Opus 5.5.` and carry no Co-Authored-By. Never `git push --force`.
- The browser check uses the logged-in container. It may open and cancel the editor, but **it never confirms a re-cataloguing**.

## Rulings carried into this plan

- **R1: «Detener la propuesta» keeps its name.** The spec said to rename it «Quitar propuesta IA» because «it only drops the AI proposal». Reading `aiPropose.js:223` shows it cancels the running AI job. The real fault is that it shows when no job runs, and then does nothing. So it keeps its name and action, and CSS shows it only while «Proponer con IA» is disabled, that is, while a job runs.
- **R2: «Quitar materia» waits for pending trees.** From the 2a review: `dropSubject` can drop a course while a sibling subject's tree is loading. The button is disabled while `placement(state).pending > 0`.
- **R3: dead navigator CSS stays.** The `.oer-ae-nav`, course and browse rules are left in place and listed as a deferred cleanup, to keep this diff about the selector.

## Review focus

1. **An REA with courses in two stages** (e.g. 6º Primaria and 1º ESO). Expected: both stage buttons carry the dot, and choosing either shows its courses with their dots. Pinned in Task 1 (`markedStages`).
2. **A subject chosen in the column that the REA does not have.** Expected: its tree loads and checking a leaf adds it with its course; nothing is added by just looking at it. Pinned in Task 1 (`subjectRows`) and Task 3.
3. **Filtering subjects with accents and case** («matematicas» finds «Matemáticas»). Pinned in Task 1.
4. **The editor opened on an REA with no curricular values and no AI proposal.** Expected: no stage chosen, and an invitation to pick one; no request loops. Pinned in Task 1 (`startPoint`).
5. **«Seleccionados» with a subject that has no leaves** (added on its own). Expected: it is listed with «Solo la materia». Pinned in Task 1 (`selectedGroups`).

---

### Task 1: the selector's pure model

**Files:**
- Create: `asset/js/core/selectorModel.js`
- Test: `test/js/selectorModel.test.js`

**Interfaces:**
- **Consumes:** `COURSE`, `SUBJECT`, `LEAF_TERMS`, `TEACHES`, `ASSESSES` and `subjectName` from `core/alignmentTree.js`; `STAGE` and `browseKey` from `core/curriculumBrowse.js`; `normalizeFilterText` from `core/leafTreeModel.js`.
- **Produces:**
  - `listResults(lists, dimension, parentId) → list<result>`;
  - `stageOfCourse(lists, courseId) → string|null`;
  - `markedStages(lists, state) → Set<string>`;
  - `startPoint(state, lists) → {stage, course}`;
  - `barRows(results, currentId, marked) → [{id, name, on, marked, result}]`;
  - `subjectRows(results, state, currentId, filter) → [{id, name, title, on, count, ai, chosen, result}]`;
  - `selectedGroups(layout) → [{id, title, subjects: [{id, name, only, ai, leaves: [{term, kind, id, title, ai}]}]}]`;
  - `selectedCount(state) → number`.

- [ ] **Step 1: Write the failing test**

`test/js/selectorModel.test.js`:

```js
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { COURSE, SUBJECT, TEACHES, ASSESSES, createState, learnTrees, placement, checkLeaf, addSubjectOnly } from '../../asset/js/core/alignmentTree.js';
import { STAGE, browseKey } from '../../asset/js/core/curriculumBrowse.js';
import {
    listResults, stageOfCourse, markedStages, startPoint, barRows, subjectRows, selectedGroups, selectedCount
} from '../../asset/js/core/selectorModel.js';

const lists = {
    [browseKey(STAGE, '')]: { status: 'loaded', results: [{ id: 1, title: 'Educación Primaria' }, { id: 2, title: 'Educación Secundaria Obligatoria' }] },
    [browseKey(COURSE, '1')]: { status: 'loaded', results: [{ id: 15, title: '5º Primaria', parentId: 1 }, { id: 16, title: '6º Primaria', parentId: 1 }] },
    [browseKey(COURSE, '2')]: { status: 'loaded', results: [{ id: 21, title: '1º ESO', parentId: 2 }] },
    [browseKey(SUBJECT, '15')]: { status: 'loaded', results: [
        { id: 150, title: 'Matemáticas · 5º Primaria', parentId: 15, parentTitle: '5º Primaria' },
        { id: 151, title: 'Conocimiento del Medio · 5º Primaria', parentId: 15, parentTitle: '5º Primaria' }
    ] }
};

const leaf = (id, subjectId, courseId) => ({ id, title: 'L' + id, subjectId, subjectTitle: 'S', courseId, courseTitle: 'C' });

test('las listas cacheadas se leen por dimensión y padre', () => {
    assert.equal(listResults(lists, COURSE, '1').length, 2);
    assert.deepEqual(listResults(lists, SUBJECT, '99'), []);
});

test('la etapa de un curso sale de las listas de cursos', () => {
    assert.equal(stageOfCourse(lists, '16'), '1');
    assert.equal(stageOfCourse(lists, '21'), '2');
    assert.equal(stageOfCourse(lists, '99'), null);
});

/** Review Focus 1. */
test('las etapas con algo del REA llevan marca', () => {
    let state = checkLeaf(createState({}), ASSESSES, leaf(500, '160', '16'));
    state = checkLeaf(state, ASSESSES, leaf(600, '210', '21'));
    assert.deepEqual([...markedStages(lists, state)].sort(), ['1', '2']);
});

/** Review Focus 4. */
test('el punto de partida: primer curso del REA, o nada', () => {
    assert.deepEqual(startPoint(createState({}), lists), { stage: null, course: null });
    const state = createState({ [COURSE]: [{ id: 21, title: '1º ESO' }, { id: 15, title: '5º Primaria' }] });
    assert.deepEqual(startPoint(state, lists), { stage: '2', course: '21' });
});

test('los botones de barra marcan el actual y los que tienen algo', () => {
    const rows = barRows(listResults(lists, COURSE, '1'), '15', new Set(['16']));
    assert.deepEqual(rows.map((r) => [r.id, r.name, r.on, r.marked]), [['15', '5º Primaria', true, false], ['16', '6º Primaria', false, true]]);
});

/** Review Focus 2 and 3. */
test('la columna de materias: nombre corto, contador, IA, elegida y filtro sin acentos', () => {
    let state = learnTrees(createState({}), { trees: [] });
    state = checkLeaf(state, ASSESSES, leaf(500, '151', '15'), { ai: true });
    const rows = subjectRows(listResults(lists, SUBJECT, '15'), state, '150', '');
    assert.deepEqual(rows.map((r) => [r.id, r.name, r.on, r.count, r.ai, r.chosen]), [
        ['150', 'Matemáticas', true, 0, false, false],
        ['151', 'Conocimiento del Medio', false, 1, true, true]
    ]);
    assert.deepEqual(subjectRows(listResults(lists, SUBJECT, '15'), state, null, 'matematicas').map((r) => r.id), ['150']);
});

/** Review Focus 5. */
test('«Seleccionados» agrupa curso → materia → hojas, con la materia sin hojas', () => {
    let state = checkLeaf(createState({}), ASSESSES, leaf(500, '151', '15'));
    state = checkLeaf(state, TEACHES, leaf(501, '151', '15'));
    state = addSubjectOnly(state, { id: 150, title: 'Matemáticas · 5º Primaria' }, { id: 15, title: '5º Primaria' });
    const loaded = { ...state, loaded: { 150: true, 151: true } };
    const groups = selectedGroups(placement(loaded));
    assert.equal(groups.length, 1);
    assert.equal(groups[0].title, 'C');
    const [medio, mates] = groups[0].subjects;
    assert.deepEqual(medio.leaves.map((l) => [l.kind, l.id]), [['C', '500'], ['S', '501']]);
    assert.equal(mates.only, true);
    assert.equal(selectedCount(loaded), 3);
});
```

- [ ] **Step 2: Run it to verify it fails**

Run: `node --test test/js/selectorModel.test.js`
Expected: FAIL with «Cannot find module …/selectorModel.js».

- [ ] **Step 3: Implement**

`asset/js/core/selectorModel.js`:

```js
/**
 * The curricular selector's rows (TASK-090 part 2b, spec «Edit mode: the
 * selector»), after eXeLearning's LOMLOE iDevice: Etapa and Curso bars, a
 * column of subjects, and the «Seleccionados» panel. Pure: no DOM, no jQuery.
 *
 * `lists` is the panel's cache of `search-terms?browse=1` answers, keyed by
 * browseKey(dimension, parentId): {status, results}. The stage is navigation
 * only (ADR-0022): nothing here writes a value.
 */
import { COURSE, SUBJECT, TEACHES, LEAF_TERMS, subjectName } from './alignmentTree.js';
import { STAGE, browseKey } from './curriculumBrowse.js';
import { normalizeFilterText } from './leafTreeModel.js';

const ID = /^[1-9]\d*$/;

const id = (value) => String(value == null ? '' : value);

export function listResults(lists, dimension, parentId) {
    const entry = lists && lists[browseKey(dimension, parentId == null ? '' : parentId)];
    return ((entry && entry.results) || []).filter((result) => result && ID.test(id(result.id)));
}

/** The stage whose course list holds this course, or null while unknown. */
export function stageOfCourse(lists, courseId) {
    const target = id(courseId);
    const stage = listResults(lists, STAGE, '').find((one) => listResults(lists, COURSE, id(one.id))
        .some((course) => id(course.id) === target));
    return stage ? id(stage.id) : null;
}

/** Stages where the REA has a course (Review Focus 1). */
export function markedStages(lists, state) {
    const marked = new Set();
    state.values[COURSE].forEach((course) => {
        const stage = stageOfCourse(lists, course.id);
        if (stage) {
            marked.add(stage);
        }
    });
    return marked;
}

/** Where the selector opens: the REA's first course whose stage is known. */
export function startPoint(state, lists) {
    for (const course of state.values[COURSE]) {
        const stage = stageOfCourse(lists, course.id);
        if (stage) {
            return { stage, course: id(course.id) };
        }
    }
    return { stage: null, course: null };
}

export function barRows(results, currentId, marked) {
    return (results || []).map((result) => ({
        id: id(result.id),
        name: String(result.title || ''),
        on: id(result.id) === id(currentId),
        marked: !!(marked && marked.has(id(result.id))),
        result
    }));
}

function leavesOf(state, subjectId) {
    return LEAF_TERMS.flatMap((term) => state.values[term].filter((leaf) => state.subjectOf[leaf.id] === subjectId));
}

/** The focused course's subjects; the filter ignores case and accents (Review Focus 3). */
export function subjectRows(results, state, currentId, filter) {
    const query = normalizeFilterText(filter || '');
    const chosen = new Map(state.values[SUBJECT].map((subject) => [subject.id, subject]));
    return (results || [])
        .map((result) => {
            const subjectId = id(result.id);
            const leaves = leavesOf(state, subjectId);
            const value = chosen.get(subjectId);
            return {
                id: subjectId,
                name: subjectName(result.title, result.parentTitle),
                title: String(result.title || ''),
                on: subjectId === id(currentId),
                count: leaves.length,
                ai: leaves.some((leaf) => leaf.ai) || !!(value && value.ai),
                chosen: !!value,
                result
            };
        })
        .filter((row) => !query || normalizeFilterText(row.name).includes(query));
}

/** «Seleccionados»: placement's courses, each subject with its leaves (C first). */
export function selectedGroups(layout) {
    return layout.courses.map((course) => ({
        id: course.id,
        title: course.title,
        subjects: course.subjects.map((subject) => {
            const leaves = [...LEAF_TERMS].reverse().flatMap((term) => subject[term].map((leaf) => ({
                term, kind: TEACHES === term ? 'S' : 'C', id: leaf.id, title: leaf.title, ai: leaf.ai
            })));
            return { id: subject.id, name: subject.name, only: !leaves.length, ai: subject.ai, leaves };
        })
    }));
}

/** Leaves plus subjects chosen on their own: what the panel's counter shows. */
export function selectedCount(state) {
    const leaves = LEAF_TERMS.reduce((sum, term) => sum + state.values[term].length, 0);
    const alone = state.values[SUBJECT].filter((subject) => !leavesOf(state, subject.id).length).length;
    return leaves + alone;
}
```

- [ ] **Step 4: Run it to verify it passes**

Run: `node --test test/js/selectorModel.test.js`
Expected: PASS, 7 tests.

- [ ] **Step 5: Commit**

```bash
git add asset/js/core/selectorModel.js test/js/selectorModel.test.js
git commit -m "feat: TASK-090 the curricular selector's pure model

Written with Claude Opus 5.5."
```

---

### Task 2: bars, subject column and «Seleccionados» in the editor

**Files:**
- Modify: `asset/js/ui/alignmentEditor.js`
- Modify: `asset/js/ui/drawerDetails.js:270` (the focus target)
- Test: `test/js/editorMarkup.test.js` (append)

**Interfaces:**
- **Consumes:**
  - from Task 1: `listResults`, `stageOfCourse`, `markedStages`, `startPoint`, `barRows`, `subjectRows`, `selectedGroups` and `selectedCount`;
  - from part 2a: `checkLeaf`, `uncheckLeaf`, `addSubjectOnly` and `dropSubject`;
  - `browseRequest` and `browseKey` from `curriculumBrowse.js`.
- **Produces these DOM classes**, which Task 3's CSS and the browser check rely on:
  - `.oer-ae-selector`, `.oer-ae-bars`, `.oer-ae-bar[data-dimension]`, `.oer-ae-pill` (`aria-pressed`, `.is-marked`);
  - `.oer-ae-columns`, `.oer-ae-subjects-col`, `.oer-ae-subject-filter`, `.oer-ae-subj` (`aria-current`, `data-id`);
  - `.oer-ae-detail` (kept);
  - `.oer-ae-selected`, `.oer-ae-selected-count`, `.oer-ae-sel-subject`, `.oer-ae-sel-leaf`, `.oer-align-add-only`.

- [ ] **Step 1: Write the failing test**

Append to `test/js/editorMarkup.test.js`:

```js
const editorJs = readFileSync(new URL('../../asset/js/ui/alignmentEditor.js', import.meta.url), 'utf8');

/** TASK-090 part 2b: the navigator is the LOMLOE-style selector. */
test('el editor construye barras, columna de materias y «Seleccionados»', () => {
    ['oer-ae-bars', 'oer-ae-subjects-col', 'oer-ae-selected', 'oer-ae-subject-filter', 'oer-align-add-only']
        .forEach((cls) => assert.ok(editorJs.includes(`'${cls}'`) || editorJs.includes(` ${cls}`) || editorJs.includes(`${cls} `), cls));
    assert.ok(!editorJs.includes('oer-align-course-search'), 'no course search box any more');
});

test('marcar y desmarcar pasan por la derivación', () => {
    assert.match(editorJs, /checkLeaf\(/);
    assert.match(editorJs, /uncheckLeaf\(/);
    assert.match(editorJs, /dropSubject\(/);
    assert.ok(!/setLeaf\(/.test(editorJs), 'the editor no longer calls setLeaf directly');
});
```

- [ ] **Step 2: Run it to verify it fails**

Run: `node --test test/js/editorMarkup.test.js`
Expected: FAIL on both new tests.

- [ ] **Step 3: Rewrite the navigation part of `asset/js/ui/alignmentEditor.js`**

Make these edits, in order.

1. **Imports.** Replace the first three import statements (from `core/alignmentTree.js`, `core/leafTreeModel.js` and `core/curriculumBrowse.js`) and the `./curriculumBrowser.js` import with:

```js
import {
    COURSE, SUBJECT, TEACHES, ASSESSES, LEAF_TERMS, RELATION, TERM_LABELS,
    createState, learnTrees, placement, treeBatches,
    addCourse, removeValue, removeCourse, checkLeaf, uncheckLeaf, addSubjectOnly, dropSubject,
    alignmentPairs, mergeProposal, changeCounts, aiCount, setDelta, diffCounts, subjectName
} from '../core/alignmentTree.js';
import { treeViews, filterTrees, filterStatus, retiredById, selectableIds, twistyNote } from '../core/leafTreeModel.js';
import { STAGE, browseKey, browseRequest } from '../core/curriculumBrowse.js';
import {
    listResults, stageOfCourse, markedStages, startPoint, barRows, subjectRows, selectedGroups, selectedCount
} from '../core/selectorModel.js';
```

Remove `buildTermSearch` from the imports. Keep `valuesFor`, `normalizeSuggestions`, `suggestionRows`, `buildDimensionSelector`, `chipIdsByTerm`, `disableApply` and `CHIPS_CHANGED`.

2. **View state.** In `buildAlignmentEditor`, the `$panel.data(UI, {...})` object becomes:

```js
    $panel.data(UI, {
        config, subject: null, tab: ASSESSES, trees: {}, errors: {},
        retired: new Map(), filters: {}, focus: null,
        // TASK-090 part 2b: the selector's navigation (never written, ADR-0022).
        stage: null, course: null, lists: {}, subjectFilter: '', started: false,
        axisInitial: valuesFor(recatalog, RELATION).map((one) => String(one.id))
    });
```

3. **Skeleton.** Replace everything from `// Edit view: navigator + detail.` up to and including the `$editor.append($('<div>').addClass('oer-ae-body') … );` statement with:

```js
    // Edit view (TASK-090 part 2b): Etapa and Curso bars, then subjects,
    // the focused subject's criteria and knowledge, and «Seleccionados».
    const $selected = $('<aside>').addClass('oer-ae-selected').attr('aria-label', t('Seleccionados'))
        .append($('<div>').addClass('oer-ae-selected-head')
            .append($('<h5>').addClass('oer-ae-label').text(t('Seleccionados')))
            .append($('<span>').addClass('oer-ae-selected-count').attr({ role: 'status', 'aria-live': 'polite' })))
        .append($('<div>').addClass('oer-ae-unfitted-slot'))
        .append($('<div>').addClass('oer-ae-selected-list'))
        .append($('<section>').addClass('oer-ae-axis')
            .append($('<h5>').addClass('oer-ae-label').text(t(TERM_LABELS[RELATION])))
            .append($('<div>').addClass('oer-recatalog-dims')
                .append(buildDimensionSelector(RELATION, t(TERM_LABELS[RELATION]), valuesFor(recatalog, RELATION), false))));
    const filterId = domId($panel, ['subject', 'filter']);
    $editor.append($('<div>').addClass('oer-ae-body oer-ae-selector')
        .append($('<div>').addClass('oer-ae-bars')
            .append($('<div>').addClass('oer-ae-bar').attr({ 'data-dimension': STAGE, role: 'group', 'aria-label': t('Etapa') })
                .append($('<span>').addClass('oer-ae-label').text(t('Etapa')), $('<div>').addClass('oer-ae-pills')))
            .append($('<div>').addClass('oer-ae-bar').attr({ 'data-dimension': COURSE, role: 'group', 'aria-label': t('Curso') })
                .append($('<span>').addClass('oer-ae-label').text(t('Curso')), $('<div>').addClass('oer-ae-pills'))))
        .append($('<div>').addClass('oer-ae-columns')
            .append($('<nav>').addClass('oer-ae-subjects-col').attr('aria-label', t('Materias'))
                .append($('<label>').addClass('oer-ae-label').attr('for', filterId).text(t('Materias')))
                .append($('<input>').attr({ type: 'search', id: filterId, autocomplete: 'off', placeholder: t('Filtrar…') })
                    .addClass('oer-ae-subject-filter'))
                .append($('<ul>').addClass('oer-ae-subj-list')))
            .append($('<section>').addClass('oer-ae-detail'))
            .append($selected)));
```

4. **Delete** these functions, which have no caller any more: `pickCourse`, `pickSubject`, `chosenIds`, `renderCourseBrowser`, `subjectBrowser`, `counts` and `renderNav`.

5. **Add** after `loadTrees`:

```js
/** One browse list (stages, a stage's courses, a course's subjects), cached per panel. */
function fetchList($panel, dimension, parentId, then) {
    const view = ui($panel);
    const listKey = browseKey(dimension, parentId == null ? '' : parentId);
    const entry = view.lists[listKey];
    if (entry && 'error' !== entry.status) {
        if (then && 'loaded' === entry.status) {
            then();
        }
        return;
    }
    const request = browseRequest(dimension, parentId);
    if (!request) {
        return;
    }
    view.lists[listKey] = { status: 'loading', results: [] };
    $.getJSON(view.config.searchTermsUrl, request).done((response) => {
        view.lists[listKey] = { status: 'loaded', results: (response && response.results) || [] };
        if (then) {
            then();
        }
        renderEditor($panel);
    }).fail(() => {
        view.lists[listKey] = { status: 'error', results: [] };
        renderEditor($panel);
    });
}

/** Stages, then every stage's courses: enough to place the REA's courses. */
function loadStages($panel) {
    fetchList($panel, STAGE, '', () => {
        const view = ui($panel);
        const stages = listResults(view.lists, STAGE, '');
        let left = stages.length;
        stages.forEach((stage) => fetchList($panel, COURSE, String(stage.id), () => {
            left -= 1;
            if (left <= 0) {
                ensureStart($panel);
            }
        }));
    });
}

/** Opens on the REA's first course (spec), once; later the curator steers. */
function ensureStart($panel) {
    const view = ui($panel);
    if (view.started || view.course) {
        return;
    }
    const start = startPoint(editorState($panel), view.lists);
    if (!start.course) {
        return;
    }
    view.started = true;
    goTo($panel, start.stage, start.course, null);
}

/** Navigates the selector; loads what that place needs. Writes nothing. */
function goTo($panel, stage, course, subject) {
    const view = ui($panel);
    view.stage = stage ? String(stage) : null;
    view.course = course ? String(course) : null;
    view.subject = subject ? String(subject) : null;
    if (view.stage) {
        fetchList($panel, COURSE, view.stage);
    }
    if (view.course) {
        fetchList($panel, SUBJECT, view.course, () => {
            if (!view.subject) {
                const first = listResults(view.lists, SUBJECT, view.course)[0];
                const chosen = editorState($panel).values[SUBJECT]
                    .find((one) => listResults(view.lists, SUBJECT, view.course).some((r) => String(r.id) === one.id));
                const pick = chosen ? chosen.id : (first ? String(first.id) : null);
                if (pick) {
                    view.subject = pick;
                    loadTrees($panel, [pick]);
                }
            }
        });
    }
    if (view.subject) {
        loadTrees($panel, [view.subject]);
    }
    renderEditor($panel);
}

function pill(dimension, row) {
    return button('oer-ae-pill', row.name, {
        'data-dimension': dimension, 'data-id': row.id, 'aria-pressed': row.on ? 'true' : 'false'
    }).toggleClass('is-marked', row.marked)
        .append(row.marked ? $('<span>').addClass('oer-ae-dot').attr('aria-hidden', 'true') : null)
        .append(row.marked ? $('<span>').addClass('oer-visually-hidden').text(' (' + t('con selección') + ')') : null);
}

function renderBars($panel) {
    const view = ui($panel);
    const state = editorState($panel);
    const courseIds = new Set(state.values[COURSE].map((one) => one.id));
    const stages = barRows(listResults(view.lists, STAGE, ''), view.stage, markedStages(view.lists, state));
    $panel.find(`.oer-ae-bar[data-dimension="${STAGE}"] .oer-ae-pills`).empty()
        .append(stages.map((row) => pill(STAGE, { ...row, name: row.name.replace(/^Educación /, '') })));
    const courses = view.stage ? barRows(listResults(view.lists, COURSE, view.stage), view.course, courseIds) : [];
    $panel.find(`.oer-ae-bar[data-dimension="${COURSE}"] .oer-ae-pills`).empty()
        .append(courses.length ? courses.map((row) => pill(COURSE, row))
            : $('<span>').addClass('oer-ae-muted').text(view.stage ? t('Cargando…') : t('Elige una etapa.')));
}

function renderSubjects($panel) {
    const view = ui($panel);
    const rows = view.course
        ? subjectRows(listResults(view.lists, SUBJECT, view.course), editorState($panel), view.subject, view.subjectFilter)
        : [];
    const $list = $panel.find('.oer-ae-subj-list').empty();
    rows.forEach((row) => {
        const $button = button('oer-ae-subj', '', {
            id: domId($panel, ['subj', row.id]), 'data-id': row.id, 'aria-current': row.on ? 'true' : 'false'
        }).toggleClass('is-chosen', row.chosen)
            .append($('<span>').addClass('oer-ae-subj-name').text(row.name));
        const $meta = $('<span>').addClass('oer-ae-subj-meta');
        if (row.ai) {
            $meta.append($('<span>').addClass('oer-ae-ai-mark').text(t('IA')));
        }
        if (row.count) {
            $meta.append($('<span>').addClass('oer-ae-count').text(String(row.count)));
        }
        $list.append($('<li>').append($button.append($meta)));
    });
    if (!rows.length) {
        $list.append($('<li>').addClass('oer-ae-muted').text(view.course ? t('Cargando…') : t('Elige un curso.')));
    }
}

function renderSelected($panel, layout) {
    const view = ui($panel);
    const state = editorState($panel);
    $panel.find('.oer-ae-selected-count').text(String(selectedCount(state)));
    const $slot = $panel.find('.oer-ae-unfitted-slot').empty();
    const $unfitted = renderUnfitted($panel, layout.unfitted);
    if ($unfitted) {
        $slot.append($unfitted);
    }
    if (layout.pending) {
        $slot.append($('<p>').addClass('oer-ae-muted').text(t('Cargando…')));
    }
    const $list = $panel.find('.oer-ae-selected-list').empty();
    selectedGroups(layout).forEach((course) => {
        const $course = $('<section>').addClass('oer-ae-sel-course')
            .append($('<h6>').addClass('oer-ae-label').text(course.title));
        course.subjects.forEach((subject) => {
            $course.append(button('oer-ae-sel-subject', subject.name, {
                'data-course': course.id, 'data-id': subject.id
            }));
            const $leaves = $('<ul>').addClass('oer-ae-sel-leaves');
            subject.leaves.forEach((one) => {
                $leaves.append($('<li>').addClass('oer-ae-sel-leaf')
                    .append($('<span>').addClass('oer-ae-code').attr('aria-hidden', 'true').text(one.kind))
                    .append(button('oer-ae-sel-go', one.title, {
                        'data-course': course.id, 'data-subject': subject.id, 'data-term': one.term
                    }))
                    .append(one.ai ? $('<span>').addClass('oer-ae-ai-mark').text(t('IA')) : null)
                    .append(button('oer-ae-x oer-align-remove', '✕', {
                        'data-kind': one.term, 'data-id': one.id, 'data-name': one.title,
                        'aria-label': t('Quitar') + ' ' + one.title
                    })));
            });
            if (subject.only) {
                $leaves.append($('<li>').addClass('oer-ae-muted').text(t('Solo la materia, sin saberes ni criterios')));
            }
            $course.append($leaves);
        });
        $list.append($course);
    });
    if (!layout.courses.length && !$unfitted) {
        $list.append($('<p>').addClass('oer-ae-muted')
            .text(t('Aún no hay nada seleccionado. Marca saberes o criterios: su curso y su materia se añaden solos.')));
    }
    if (!view.course && !layout.courses.length) {
        $panel.find('.oer-ae-detail').attr('data-empty', 'true');
    }
}
```

6. **`openAlignmentEditor`** becomes:

```js
export function openAlignmentEditor(config, $panel) {
    const state = editorState($panel);
    if (!state) {
        return;
    }
    renderEditor($panel);
    loadTrees($panel, state.values[SUBJECT].map((subject) => subject.id));
    loadStages($panel);
}
```

7. **In `proposeIntoEditor`**, after `loadTrees(...)`, add `ensureStart($panel);`. A proposal may give an empty REA its first course.

8. **`renderEditor` and `refreshCounts`.**
   - In `renderEditor`, replace `view.subject = focusSubject(layout, view.subject); renderNav($panel, layout);` with:

     ```js
         renderBars($panel);
         renderSubjects($panel);
         renderSelected($panel, layout);
     ```

   - Delete the `typed` save and restore block that reads `.oer-ae-courses .oer-term-searchbox-input`.
   - In `refreshCounts`, replace the `view.subject = focusSubject(...)` and `renderNav($panel, layout);` lines with:

     ```js
         renderBars($panel);
         renderSubjects($panel);
         renderSelected($panel, layout);
     ```

   - In `refreshCounts`, find the subject for the tab labels by id with `detailSubject($panel, layout)` (see 9) instead of searching `layout.courses`.

9. **`renderDetail` shows the focused subject whether or not the REA has it.** Replace `renderDetail` and `tabLabel` with:

```js
/** The focused subject as the detail needs it, chosen or not (Review Focus 2). */
function detailSubject($panel, layout) {
    const view = ui($panel);
    if (!view.subject) {
        return null;
    }
    const placed = layout.courses.flatMap((course) => course.subjects).find((one) => one.id === view.subject);
    const tree = view.trees[view.subject];
    const result = listResults(view.lists, SUBJECT, view.course || '').find((one) => String(one.id) === view.subject);
    const title = (tree && tree.subject.title) || (result && result.title) || (placed && placed.title) || '';
    const courseTitle = (tree && tree.course && tree.course.title) || (result && result.parentTitle) || '';
    const state = editorState($panel);
    const view2 = { id: view.subject, title, courseTitle, name: subjectName(title, courseTitle), loaded: undefined !== tree };
    LEAF_TERMS.forEach((term) => {
        view2[term] = state.values[term].filter((leaf) => state.subjectOf[leaf.id] === view.subject);
    });
    view2.chosen = state.values[SUBJECT].some((one) => one.id === view.subject);
    return view2;
}

function tabLabel($panel, subject, term) {
    const tree = ui($panel).trees[subject.id];
    const total = tree ? selectableIds({ trees: [tree] }, term).size : 0;
    return t(TERM_LABELS[term]) + ' ' + subject[term].length + '/' + total;
}

function renderDetail($panel, layout) {
    const view = ui($panel);
    const $detail = $panel.find('.oer-ae-detail').empty().removeAttr('data-empty');
    const subject = detailSubject($panel, layout);
    if (!subject) {
        $detail.append($('<p>').addClass('oer-ae-empty').text(view.course
            ? t('← Elige una materia para ver sus criterios y saberes.')
            : t('Elige una etapa y un curso para empezar.')));
        return;
    }
    const $actions = $('<div>').addClass('oer-ae-detail-actions');
    if (subject.chosen) {
        // R2: wait for every tree, so the course is not dropped too early.
        $actions.append(button('button oer-ae-small oer-ae-danger-button oer-align-remove', t('Quitar materia'), {
            id: domId($panel, ['subject', subject.id, 'remove']), 'data-kind': 'subject', 'data-id': subject.id,
            'data-name': subject.name, 'aria-label': t('Quitar materia') + ' ' + subject.name
        }).prop('disabled', layout.pending > 0));
    } else {
        $actions.append(button('button oer-ae-small oer-align-add-only', t('Añadir solo la materia'), {
            id: domId($panel, ['subject', subject.id, 'add-only']), 'data-id': subject.id
        }));
    }
    $detail.append($('<div>').addClass('oer-ae-detail-head')
        .append($('<div>')
            .append($('<p>').addClass('oer-ae-muted oer-ae-detail-course').text(subject.courseTitle))
            .append($('<h4>').addClass('oer-ae-detail-title').text(subject.name)))
        .append($actions));
    const $tabs = $('<div>').addClass('oer-ae-tabs').attr({ role: 'tablist', 'aria-label': t('Términos de la materia') });
    const panelId = domId($panel, ['subject', subject.id, 'panel']);
    // Criteria first, as in the iDevice (spec).
    [ASSESSES, TEACHES].forEach((term) => {
        const on = term === view.tab;
        $tabs.append(button('oer-ae-tab', tabLabel($panel, subject, term), {
            role: 'tab', id: domId($panel, ['tab', term]), 'data-term': term,
            'aria-selected': on ? 'true' : 'false', 'aria-controls': panelId, tabindex: on ? '0' : '-1'
        }));
    });
    const $panelBody = $('<div>').addClass('oer-ae-tabpanel').attr({ role: 'tabpanel', id: panelId, 'aria-labelledby': domId($panel, ['tab', view.tab]) });
    if (undefined === view.trees[subject.id]) {
        $panelBody.append($('<p>').addClass('oer-ae-muted').text(t('Cargando…')));
    } else if (null === view.trees[subject.id]) {
        $panelBody.append($('<p>').addClass('oer-ae-muted').text(view.errors[subject.id]
            ? t('No se pudo cargar el árbol del currículo.')
            : t('La asignatura elegida no es una materia en curso del currículo.')));
    } else {
        $panelBody.append(renderLeaves($panel, subject, view.tab));
    }
    $detail.append($tabs, $panelBody);
}
```

`renderLeaves` keeps working unchanged: it reads `subject.id`, `subject.name` and `subject[term]`.

10. **Competence card header.** In `buildNode`, the block's title span becomes the block's description when it has one (from part 2a):

```js
            .append($('<span>').addClass('oer-ae-block-title').text(node.definition || node.title.replace(/^\S+\s·\s/, '')))
```

11. **Handlers in `initAlignmentEditor`.**
   - Delete the three `.oer-ae-browse-*` handlers, and the `.oer-ae-subject` click handler.
   - Add:

```js
    $(document).on('click', '.oer-align-editor .oer-ae-pill', function () {
        const $panel = panelOf(this);
        const view = ui($panel);
        const dimension = $(this).attr('data-dimension');
        const id = String($(this).attr('data-id'));
        view.focus = this.id || null;
        if (STAGE === dimension) {
            goTo($panel, id, null, null);
        } else {
            goTo($panel, view.stage, id, null);
        }
    });

    $(document).on('click', '.oer-align-editor .oer-ae-subj', function () {
        const $panel = panelOf(this);
        const view = ui($panel);
        view.focus = this.id;
        goTo($panel, view.stage, view.course, String($(this).attr('data-id')));
    });

    $(document).on('input', '.oer-align-editor .oer-ae-subject-filter', function () {
        const $panel = panelOf(this);
        ui($panel).subjectFilter = String($(this).val() || '');
        renderSubjects($panel);
    });

    // «Seleccionados»: a subject or a leaf takes the selector to it.
    $(document).on('click', '.oer-align-editor .oer-ae-sel-subject, .oer-align-editor .oer-ae-sel-go', function () {
        const $panel = panelOf(this);
        const view = ui($panel);
        const course = String($(this).attr('data-course'));
        const subject = String($(this).attr('data-subject') || $(this).attr('data-id'));
        const term = $(this).attr('data-term');
        if (term) {
            view.tab = term;
        }
        goTo($panel, stageOfCourse(view.lists, course), course, subject);
    });

    $(document).on('click', '.oer-align-editor .oer-align-add-only', function () {
        const $panel = panelOf(this);
        const view = ui($panel);
        const subject = detailSubject($panel, placement(editorState($panel)));
        if (!subject) {
            return;
        }
        setState($panel, addSubjectOnly(editorState($panel), { id: subject.id, title: subject.title },
            { id: view.course, title: subject.courseTitle }));
        renderEditor($panel);
        announce($panel, t('Materia añadida:') + ' ' + subject.name);
    });
```

   - In the `.oer-tree-check, .oer-ae-suggestion-check` change handler, replace the `setState($panel, setLeaf(...))` call with:

```js
        const tree = ui($panel).trees[String($check.attr('data-subject'))] || {};
        const leaf = {
            id: $check.val(), title: $check.attr('data-title'), subjectId: $check.attr('data-subject'),
            subjectTitle: (tree.subject && tree.subject.title) || '',
            courseId: tree.course ? String(tree.course.id) : '', courseTitle: (tree.course && tree.course.title) || ''
        };
        const term = $check.attr('data-term');
        setState($panel, this.checked ? checkLeaf(editorState($panel), term, leaf) : uncheckLeaf(editorState($panel), term, leaf.id));
```

   - In the `.oer-align-remove` handler, replace `removeSubject(editorState($panel), id)` with `dropSubject(editorState($panel), id)`.
   - Also replace its focus line, which pointed at the removed course search, with:

```js
        ui($panel).focus = null;
```

12. **`drawerDetails.js:270`**: the first focusable control is now the selected stage:

```js
        const first = section.querySelector('.oer-ae-pill[aria-pressed="true"], .oer-ae-pill, .oer-ae-subject-filter');
```

- [ ] **Step 4: Run the tests**

Run: `node --test test/js/editorMarkup.test.js && make test-js`
Expected: PASS, 0 failures.

If any import is reported unused or missing at run time, fix the import list only. Do not change behaviour to silence it.

- [ ] **Step 5: Commit**

```bash
git add asset/js/ui/alignmentEditor.js asset/js/ui/drawerDetails.js test/js/editorMarkup.test.js
git commit -m "feat: TASK-090 the editor navigates by stage, course and subject; checks derive

Written with Claude Opus 5.5."
```

---

### Task 3: the selector's layout and the cancel button

**Files:**
- Modify: `asset/css/oer-alignment-editor.css` (append)
- Test: `test/js/drawerShell.test.js` (append)

- [ ] **Step 1: Write the failing test**

Append to `test/js/drawerShell.test.js`:

```js
const editorSheet = read('asset/css/oer-alignment-editor.css');

test('el selector tiene tres columnas y se apila en estrecho', () => {
    assert.match(editorSheet, /\.oer-align-editor \.oer-ae-columns\s*\{[^}]*grid-template-columns:\s*236px minmax\(0, 1fr\) 300px/);
    assert.match(editorSheet, /@container \(max-width: 900px\)\s*\{[\s\S]*?\.oer-align-editor \.oer-ae-columns\s*\{[^}]*grid-template-columns:\s*minmax\(0, 1fr\)/);
});

/** R1: «Detener la propuesta» only while a proposal runs. */
test('«Detener la propuesta» solo se ve mientras la IA trabaja', () => {
    assert.match(editorSheet, /\.oer-recatalog-ai:not\(:disabled\) \+ \.oer-recatalog-ai-cancel\s*\{[^}]*display:\s*none/);
});
```

- [ ] **Step 2: Run it to verify it fails**

Run: `node --test test/js/drawerShell.test.js`
Expected: FAIL on the two new tests.

- [ ] **Step 3: Append the layout to `asset/css/oer-alignment-editor.css`**

```css
/* ---- TASK-090 part 2b: the LOMLOE-style selector ---------------------- */

/* R1: the cancel button stops a running AI job; with none, it is hidden. */
.oer-align-editor .oer-recatalog-ai:not(:disabled) + .oer-recatalog-ai-cancel {
    display: none;
}

.oer-align-editor .oer-ae-selector {
    display: flex;
    flex-direction: column;
    height: min(72vh, 820px);
}

.oer-align-editor .oer-ae-bars {
    display: flex;
    flex-direction: column;
    gap: 8px;
    padding: 12px 18px;
    background: var(--ae-surface);
    border-bottom: 1px solid var(--ae-rule);
}

.oer-align-editor .oer-ae-bar {
    display: flex;
    align-items: center;
    gap: 10px;
}

.oer-align-editor .oer-ae-bar > .oer-ae-label {
    flex: 0 0 52px;
    margin: 0;
}

.oer-align-editor .oer-ae-pills {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
}

.oer-align-editor .oer-ae-pill {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    min-height: 32px;
    padding: 0 12px;
    border-radius: 999px;
    background: var(--ae-surface);
    box-shadow: 0 0 0 1px var(--ae-control) inset;
    color: var(--ae-ink);
    font: 500 13px/1 var(--ae-sans);
    cursor: pointer;
}

.oer-align-editor .oer-ae-pill[aria-pressed="true"] {
    background: var(--ae-accent);
    box-shadow: none;
    color: var(--ae-on-accent);
}

.oer-align-editor .oer-ae-dot {
    width: 7px;
    height: 7px;
    border-radius: 50%;
    background: var(--ae-accent);
}

.oer-align-editor .oer-ae-pill[aria-pressed="true"] .oer-ae-dot {
    background: var(--ae-on-accent);
}

.oer-align-editor .oer-ae-columns {
    display: grid;
    grid-template-columns: 236px minmax(0, 1fr) 300px;
    flex: 1;
    min-height: 0;
}

.oer-align-editor .oer-ae-subjects-col,
.oer-align-editor .oer-ae-selected {
    display: flex;
    flex-direction: column;
    gap: 8px;
    min-height: 0;
    padding: 12px;
    overflow-y: auto;
    background: var(--ae-ground);
}

.oer-align-editor .oer-ae-subjects-col {
    border-right: 1px solid var(--ae-rule);
}

.oer-align-editor .oer-ae-selected {
    border-left: 1px solid var(--ae-rule);
}

.oer-align-editor .oer-ae-subj-list,
.oer-align-editor .oer-ae-sel-leaves {
    list-style: none;
    margin: 0;
    padding: 0;
}

.oer-align-editor .oer-ae-subj {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 8px;
    width: 100%;
    padding: 8px 10px;
    border: 1px solid transparent;
    border-radius: 6px;
    background: transparent;
    color: var(--ae-ink);
    font: 400 13.5px/1.35 var(--ae-sans);
    text-align: left;
    cursor: pointer;
}

.oer-align-editor .oer-ae-subj:hover {
    background: var(--ae-surface);
}

.oer-align-editor .oer-ae-subj[aria-current="true"] {
    background: var(--ae-accent-soft);
    border-color: var(--ae-accent);
}

.oer-align-editor .oer-ae-subj.is-chosen .oer-ae-subj-name {
    font-weight: 600;
}

.oer-align-editor .oer-ae-subj-meta {
    display: inline-flex;
    gap: 4px;
    align-items: center;
}

.oer-align-editor .oer-ae-count {
    padding: 2px 7px;
    border-radius: 999px;
    background: var(--ae-accent-soft);
    color: var(--ae-accent-ink);
    font: 500 12px/1.2 var(--ae-mono);
}

.oer-align-editor .oer-ae-columns .oer-ae-detail {
    display: flex;
    flex-direction: column;
    min-height: 0;
    overflow: hidden;
    background: var(--ae-surface);
}

.oer-align-editor .oer-ae-detail-actions {
    display: flex;
    gap: 8px;
}

.oer-align-editor .oer-ae-block-title {
    white-space: pre-line;
}

.oer-align-editor .oer-ae-selected-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
}

.oer-align-editor .oer-ae-selected-count {
    padding: 2px 8px;
    border-radius: 999px;
    background: var(--ae-accent-soft);
    color: var(--ae-accent-ink);
    font: 500 12px/1.2 var(--ae-mono);
}

.oer-align-editor .oer-ae-sel-course {
    display: flex;
    flex-direction: column;
    gap: 2px;
}

.oer-align-editor .oer-ae-sel-subject,
.oer-align-editor .oer-ae-sel-go {
    padding: 4px 6px;
    border: 0;
    border-radius: 4px;
    background: transparent;
    color: var(--ae-ink);
    font: 600 13px/1.3 var(--ae-sans);
    text-align: left;
    cursor: pointer;
}

.oer-align-editor .oer-ae-sel-go {
    flex: 1;
    min-width: 0;
    overflow: hidden;
    font-weight: 400;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.oer-align-editor .oer-ae-sel-subject:hover,
.oer-align-editor .oer-ae-sel-go:hover {
    background: var(--ae-surface);
}

.oer-align-editor .oer-ae-sel-leaf {
    display: flex;
    align-items: center;
    gap: 6px;
    padding-left: 6px;
}

.oer-align-editor .oer-ae-x {
    width: 26px;
    height: 26px;
    border: 0;
    border-radius: 4px;
    background: transparent;
    color: var(--ae-muted);
    cursor: pointer;
}

.oer-align-editor .oer-ae-x:hover {
    background: var(--ae-removed-soft);
    color: var(--ae-removed);
}

.oer-align-editor .oer-ae-pill:focus-visible,
.oer-align-editor .oer-ae-subj:focus-visible,
.oer-align-editor .oer-ae-sel-subject:focus-visible,
.oer-align-editor .oer-ae-sel-go:focus-visible,
.oer-align-editor .oer-ae-x:focus-visible {
    outline: 3px solid var(--ae-accent);
    outline-offset: 2px;
}

@container (max-width: 900px) {
    .oer-align-editor .oer-ae-selector {
        height: auto;
    }

    .oer-align-editor .oer-ae-columns {
        grid-template-columns: minmax(0, 1fr);
    }

    .oer-align-editor .oer-ae-subjects-col,
    .oer-align-editor .oer-ae-selected {
        max-height: 40vh;
        border: 0;
        border-bottom: 1px solid var(--ae-rule);
    }
}
```

- [ ] **Step 4: Run every suite**

Run: `make lint && make test && make test-js`
Expected: lint clean, PHPUnit OK, JS 0 failures. The contrast test still passes, because no new colour is introduced.

- [ ] **Step 5: Commit**

```bash
git add asset/css/oer-alignment-editor.css test/js/drawerShell.test.js
git commit -m "feat: TASK-090 the selector's layout; the AI cancel only while a job runs

Written with Claude Opus 5.5."
```

---

### Task 4: browser check, review and PR

- [ ] **Step 1: Hard reload the admin** (stylesheet URLs carry no hash), open the drawer of item 63458, and click «Re-catalogar». **Never confirm.**
- [ ] **Step 2: Check the starting point and the bars.**
  - It opens on Primaria → 5º Primaria, the REA's first course.
  - The Primaria button and the 5º and 6º buttons carry the dot.
  - The subject column lists the 10 subjects of 5º Primaria.
- [ ] **Step 3: Check the content and the derivation.**
  - Open «Conocimiento del Medio». Its «Criterios de evaluación» tab shows cards titled with the competence text («Resolver problemas a través de proyectos de diseño…»).
  - Check one criterion: the subject and the course appear in «Seleccionados» and the 5º «Sin encajar» line goes.
  - Uncheck it: they go again, and «Sin encajar» returns.
  - Click a code in «Seleccionados»: the selector goes to it.
- [ ] **Step 4: Check the other cases.**
  - Change the stage to ESO: its courses show and no value changes. The footer still says «Sin cambios» if nothing was checked.
  - «Detener la propuesta» is not visible while no AI job runs.
  - The drawer width stays the same throughout.
  - At 860 px the columns stack.
  - Press «Cancelar».
- [ ] **Step 5: Final whole-branch review** with a fresh reviewer, given this plan's Review focus.
- [ ] **Step 6: Push and open the PR.** Do not merge.
