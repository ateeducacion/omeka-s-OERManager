# TASK-090 part 2a: competence descriptions and course/subject derivation — implementation plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Give the selector of part 2b the data and the model it needs:
- each criteria block in a subject's tree carries the description of its competence;
- the alignment model derives a leaf's course and subject when it is checked, and drops them when the leaf is unchecked.

**Architecture:**
- **Server, read only:** `CurModel::blockDescription()` resolves a criteria block's text. It prefers the `skos:definition` of the `cur:CompetenciaEspecifica` the block groups (`cur:agrupa`), then the block's own definition, then its `skos:scopeNote`. `ApiCurriculumTerms::courseSubjectTree()` uses it for criteria block rows.
- **Client, pure model** in `asset/js/core/alignmentTree.js`:
  - `checkLeaf` adds the leaf, plus its subject and course if missing, and marks them as derived;
  - `uncheckLeaf` removes the leaf, and a derived subject that keeps no leaf, and a derived course left with no subject;
  - `addSubjectOnly` adds a subject (and its course) with no leaves, never derived;
  - `dropSubject` removes a subject, its leaves, and its course when that course is left empty.
- Nothing in the UI uses them yet: part 2b does.

**Tech stack:**
- PHP 8.2 with PHPUnit mocks (`test/Support/RepresentationFactory.php`);
- ES modules with `node --test`.

**Spec:** `docs/superpowers/specs/2026-12-15-task-090-drawer-redesign-design.md`, sections «Derivation rule» and «Data» of Part 2.

**Delivery split (ruling, 2026-12-15):** part 2 is delivered as three PRs so each stays reviewable:
- 2a, this plan: data and model;
- 2b: the selector UI;
- 2c: the read mode.

## Global constraints

- Minimum PHP 8.2 (ADR-0030). PSR-12 (`make lint`). No PHPStan or Psalm. Keep the Makefile unchanged.
- **Curriculum items are read-only inputs.** The server change only reads.
- **The RDF does not change shape.** `alignmentPairs`, `changedTerms`, `mergeProposal` and the `recatalog-*` contracts are unchanged.
- **Values the REA already has are never dropped silently.** Derivation only removes what it added itself in this session.
- Commit messages end with `Written with Claude Opus 5.5.` and carry no Co-Authored-By. Code and docs in English, UI strings in Spanish.

## Review focus

1. **A subject the REA already had, with no leaves.** Expected: checking one of its leaves and unchecking it again keeps the subject, because it was not derived. Pinned in Task 2.
2. **Two leaves of the same derived subject.** Expected: unchecking one keeps the subject; unchecking the last removes it, and its course if empty. Pinned in Task 2.
3. **A derived course shared by a second subject.** Expected: removing one subject keeps the course. Pinned in Task 2.
4. **A leaf without a known course** (`courseId` missing). Expected: the leaf and its subject are added; no course is invented. Pinned in Task 2.
5. **A block whose `cur:agrupa` target has no definition.** Expected: fall back to the block's own definition, then its scope note, never an empty title when one of them exists. Pinned in Task 1.

---

### Task 1: the description of a criteria block

**Files:**
- Modify: `src/Service/Curriculum/CurModel.php`: add the constants `SCOPE_NOTE` and `EDGE_AGRUPA`, and the method `blockDescription()`, next to `definition()` (around line 377).
- Modify: `src/Service/Curriculum/ApiCurriculumTerms.php:121-129`: block rows of `lrmi:assesses` use `blockDescription()`.
- Test: `test/Service/Curriculum/CurModelTest.php` and `test/Service/Curriculum/ApiCurriculumTermsTest.php`.

**Interfaces:**
- **Produces:** `CurModel::blockDescription(AbstractResourceEntityRepresentation $item): string`.
  - In the `curriculum-tree` JSON, every root node of `lrmi:assesses` carries in `definition` the competence's text (or the fallback).
  - Part 2b shows it in the card header.

- [ ] **Step 1: Write the failing tests**

Append to `test/Service/Curriculum/CurModelTest.php`, inside the class:

```php
    /** TASK-090: a criteria block reads as the competence it groups. */
    public function testBlockDescriptionPrefersTheGroupedCompetence(): void
    {
        $competence = $this->curItem(9, 'cur:CompetenciaEspecifica', 'C1', [
            'skos:definition' => [$this->value('Generar ideas de proyecto')],
        ]);
        $block = $this->curItem(8, 'cur:BloqueCompetencial', 'BC1', [
            'cur:agrupa' => [$this->value('', $competence, 'resource:item')],
            'skos:scopeNote' => [$this->value('Con este bloque se comprobará…')],
        ]);
        $this->assertSame('Generar ideas de proyecto', CurModel::blockDescription($block));
    }

    public function testBlockDescriptionFallsBackToDefinitionThenScopeNote(): void
    {
        $emptyCompetence = $this->curItem(9, 'cur:CompetenciaEspecifica', 'C1', []);
        $withDefinition = $this->curItem(8, 'cur:BloqueCompetencial', 'BC1', [
            'cur:agrupa' => [$this->value('', $emptyCompetence, 'resource:item')],
            'skos:definition' => [$this->value('Definición del bloque')],
            'skos:scopeNote' => [$this->value('Nota de alcance')],
        ]);
        $this->assertSame('Definición del bloque', CurModel::blockDescription($withDefinition));

        $onlyScope = $this->curItem(7, 'cur:BloqueCompetencial', 'BC2', [
            'skos:scopeNote' => [$this->value('Nota de alcance')],
        ]);
        $this->assertSame('Nota de alcance', CurModel::blockDescription($onlyScope));
        $this->assertSame('', CurModel::blockDescription($this->curItem(6, 'cur:BloqueCompetencial', 'BC3', [])));
    }
```

Append to `test/Service/Curriculum/ApiCurriculumTermsTest.php`, after `testCourseSubjectTreeNamesTheCourseOfTheSubject`:

```php
    /** TASK-090: criteria blocks carry their competence's text; knowledge blocks keep theirs. */
    public function testCriteriaBlocksCarryTheirDescription(): void
    {
        [$terms] = $this->treeFixture();
        $tree = $terms->courseSubjectTree(500);

        // The fixture's criteria block has its own skos:definition and no cur:agrupa.
        $this->assertSame('Definición SMAT01C1', $tree['lrmi:assesses'][0]['definition']);
        $this->assertSame('Definición SMAT01SBI', $tree['lrmi:teaches'][0]['definition']);
    }
```

- [ ] **Step 2: Run the tests to verify they fail**

Run: `vendor/bin/phpunit -c test/phpunit.xml --filter 'BlockDescription|CriteriaBlocksCarry'`
Expected:
- the two `CurModelTest` tests ERROR with «Call to undefined method …CurModel::blockDescription()»;
- the `ApiCurriculumTermsTest` test PASSES already, because blocks read `definition` today. It pins that the fallback keeps that behaviour.

- [ ] **Step 3: Implement**

In `src/Service/Curriculum/CurModel.php`, add next to the other term constants (after `DEFINITION`):

```php
    public const SCOPE_NOTE = 'skos:scopeNote';
```

and next to the other edge constants (after `EDGE_BLOQUE`):

```php
    /** A `cur:BloqueCompetencial` groups one `cur:CompetenciaEspecifica` (TASK-090). */
    public const EDGE_AGRUPA = 'cur:agrupa';
```

and after `definition()`:

```php
    /**
     * The text of a criteria block (TASK-090, spec «Data»): the definition of
     * the specific competence it groups, else its own definition, else its
     * scope note. Reads the grouped competence only; writes nothing.
     */
    public static function blockDescription(AbstractResourceEntityRepresentation $item): string
    {
        $competence = self::target($item, self::EDGE_AGRUPA);
        $text = null === $competence ? '' : self::definition($competence);
        if ('' === $text) {
            $text = self::definition($item);
        }
        return '' === $text ? self::literal($item, self::SCOPE_NOTE) : $text;
    }
```

In `src/Service/Curriculum/ApiCurriculumTerms.php`, in `courseSubjectTree()`, replace:

```php
                        'definition' => CurModel::definition($item),
```

with:

```php
                        // TASK-090: a criteria block reads as its competence.
                        'definition' => !$selectable && CurModel::BLOQUE_COMPETENCIAL === $class
                            ? CurModel::blockDescription($item)
                            : CurModel::definition($item),
```

- [ ] **Step 4: Run the tests to verify they pass**

Run: `vendor/bin/phpunit -c test/phpunit.xml --filter 'CurModelTest|ApiCurriculumTermsTest'`
Expected: OK, every test.

- [ ] **Step 5: Lint and commit**

Run: `make lint`
Expected: clean.

```bash
git add src/Service/Curriculum/CurModel.php src/Service/Curriculum/ApiCurriculumTerms.php \
  test/Service/Curriculum/CurModelTest.php test/Service/Curriculum/ApiCurriculumTermsTest.php
git commit -m "feat: TASK-090 criteria blocks carry their competence's description

Written with Claude Opus 5.5."
```

---

### Task 2: course and subject derived from the checked leaves

**Files:**
- Modify: `asset/js/core/alignmentTree.js` (append the four functions, after `removeCourse`)
- Test: `test/js/alignmentTree.test.js` (append)

**Interfaces:**
- **Consumes:** the existing `addCourse`, `addSubject`, `setLeaf`, `removeValue` and `removeSubject`.
- **Produces** (part 2b calls these):
  - `checkLeaf(state, term, leaf, extra = {})`, where `leaf = {id, title, subjectId, subjectTitle, courseId, courseTitle}`. It returns the new state.
  - `uncheckLeaf(state, term, leafId)`. It returns the new state.
  - `addSubjectOnly(state, subject, course)`, where `subject = {id, title}` and `course = {id, title}`. It returns the new state.
  - `dropSubject(state, subjectId)`. It returns `{state, removed}`.
  - `state.derived`: `{subjects: {id: true}, courses: {id: true}}`. It may be absent on states built before this change.

- [ ] **Step 1: Write the failing tests**

Change the import at the top of `test/js/alignmentTree.test.js` to also import `checkLeaf, uncheckLeaf, addSubjectOnly, dropSubject`. The last import line becomes:

```js
    addCourse, addSubject, setLeaf, removeValue, removeSubject, removeCourse,
    checkLeaf, uncheckLeaf, addSubjectOnly, dropSubject
```

Append:

```js
// --- TASK-090: course and subject derived from the checked leaves ---

const leaf = (id, subjectId = '30', courseId = '3') => ({
    id, title: 'Hoja ' + id, subjectId, subjectTitle: 'Medio · 5º Primaria', courseId, courseTitle: '5º Primaria'
});

test('marcar una hoja añade su materia y su curso', () => {
    const state = checkLeaf(createState({}), ASSESSES, leaf(300));
    assert.deepEqual(state.values[ASSESSES].map((l) => l.id), ['300']);
    assert.deepEqual(state.values[SUBJECT].map((s) => s.id), ['30']);
    assert.deepEqual(state.values[COURSE].map((c) => c.id), ['3']);
    assert.equal(state.courseOf['30'], '3');
    assert.equal(state.subjectOf['300'], '30');
    assert.equal(state.courseTitles['3'], '5º Primaria');
    assert.deepEqual(state.derived, { subjects: { 30: true }, courses: { 3: true } });
});

test('la hoja de la IA marca como IA también lo que deriva', () => {
    const state = checkLeaf(createState({}), TEACHES, leaf(301), { ai: true, why: 'Jev' });
    assert.equal(state.values[TEACHES][0].ai, true);
    assert.equal(state.values[TEACHES][0].why, 'Jev');
    assert.equal(state.values[SUBJECT][0].ai, true);
    assert.equal(state.values[COURSE][0].ai, true);
});

/** Review Focus 2. */
test('desmarcar la última hoja de una materia derivada la quita, y su curso vacío', () => {
    let state = checkLeaf(createState({}), ASSESSES, leaf(300));
    state = checkLeaf(state, TEACHES, leaf(301));
    state = uncheckLeaf(state, ASSESSES, '300');
    assert.deepEqual(state.values[SUBJECT].map((s) => s.id), ['30'], 'one leaf left');
    state = uncheckLeaf(state, TEACHES, '301');
    assert.deepEqual(state.values[SUBJECT], []);
    assert.deepEqual(state.values[COURSE], []);
});

/** Review Focus 1: never drop what the REA already had. */
test('una materia que el REA ya tenía no se quita al desmarcar', () => {
    let state = createState({ [COURSE]: [{ id: 3, title: '5º Primaria' }], [SUBJECT]: [{ id: 30, title: 'Medio · 5º Primaria' }] });
    state = checkLeaf(state, ASSESSES, leaf(300));
    assert.deepEqual(state.derived, { subjects: {}, courses: {} }, 'nothing derived: both were there');
    state = uncheckLeaf(state, ASSESSES, '300');
    assert.deepEqual(state.values[SUBJECT].map((s) => s.id), ['30']);
    assert.deepEqual(state.values[COURSE].map((c) => c.id), ['3']);
});

/** Review Focus 3. */
test('un curso derivado se queda mientras tenga otra materia', () => {
    let state = checkLeaf(createState({}), ASSESSES, leaf(300, '30'));
    state = checkLeaf(state, ASSESSES, leaf(310, '31'));
    state = uncheckLeaf(state, ASSESSES, '300');
    assert.deepEqual(state.values[SUBJECT].map((s) => s.id), ['31']);
    assert.deepEqual(state.values[COURSE].map((c) => c.id), ['3']);
});

/** Review Focus 4. */
test('una hoja sin curso conocido no inventa curso', () => {
    const state = checkLeaf(createState({}), TEACHES, { id: 302, title: 'H', subjectId: '30', subjectTitle: 'M' });
    assert.deepEqual(state.values[SUBJECT].map((s) => s.id), ['30']);
    assert.deepEqual(state.values[COURSE], []);
});

test('«Añadir solo la materia» añade materia y curso, y desmarcar no la quita', () => {
    let state = addSubjectOnly(createState({}), { id: 30, title: 'Medio · 5º Primaria' }, { id: 3, title: '5º Primaria' });
    assert.deepEqual(state.values[SUBJECT].map((s) => s.id), ['30']);
    assert.deepEqual(state.values[COURSE].map((c) => c.id), ['3']);
    state = checkLeaf(state, ASSESSES, leaf(300));
    state = uncheckLeaf(state, ASSESSES, '300');
    assert.deepEqual(state.values[SUBJECT].map((s) => s.id), ['30'], 'added on its own: kept');
});

test('quitar una materia se lleva sus hojas y su curso si queda vacío', () => {
    let state = checkLeaf(createState({}), ASSESSES, leaf(300, '30'));
    state = checkLeaf(state, ASSESSES, leaf(310, '31'));
    let result = dropSubject(state, '30');
    assert.deepEqual(result.state.values[COURSE].map((c) => c.id), ['3'], 'another subject keeps it');
    assert.equal(result.removed, 2);
    result = dropSubject(result.state, '31');
    assert.deepEqual(result.state.values[COURSE], []);
    assert.deepEqual(result.state.values[ASSESSES], []);
});

test('los estados anteriores, sin «derived», siguen funcionando', () => {
    const legacy = { ...createState({}) };
    delete legacy.derived;
    const state = uncheckLeaf(checkLeaf(legacy, TEACHES, leaf(303)), TEACHES, '303');
    assert.deepEqual(state.values[SUBJECT], []);
});
```

- [ ] **Step 2: Run the tests to verify they fail**

Run: `node --test test/js/alignmentTree.test.js`
Expected: FAIL with «SyntaxError: The requested module … does not provide an export named 'checkLeaf'».

- [ ] **Step 3: Implement**

In `asset/js/core/alignmentTree.js`, in `createState()`, change the return so it starts with an empty derivation record:

```js
    return { values, initial, courseOf: {}, subjectOf: {}, courseTitles, loaded: {}, derived: { subjects: {}, courses: {} } };
```

Append after `removeCourse()`:

```js
/*
 * TASK-090 (spec «Derivation rule»): in the selector a curator checks leaves,
 * and their course and subject follow. Only what derivation added in this
 * session is ever taken away again; a value the REA already had, or one the
 * curator added on purpose, stays until the curator removes it.
 */

function derivedOf(state) {
    const derived = state.derived || {};
    return { subjects: { ...(derived.subjects || {}) }, courses: { ...(derived.courses || {}) } };
}

function hasValue(state, term, id) {
    return state.values[term].some((one) => one.id === key(id));
}

/** Checks a leaf found under a subject; adds that subject and its course when missing. */
export function checkLeaf(state, term, leaf, extra = {}) {
    const derived = derivedOf(state);
    const subjectId = key(leaf && leaf.subjectId);
    const courseId = key(leaf && leaf.courseId);
    let next = state;
    if (ID.test(courseId) && !hasValue(next, COURSE, courseId)) {
        next = addCourse(next, { id: courseId, title: leaf.courseTitle }, extra);
        derived.courses[courseId] = true;
    }
    if (ID.test(subjectId) && !hasValue(next, SUBJECT, subjectId)) {
        next = addSubject(next, { id: subjectId, title: leaf.subjectTitle }, courseId, extra);
        derived.subjects[subjectId] = true;
    }
    next = setLeaf(next, term, leaf, true, extra);
    return { ...next, derived };
}

function leavesOf(state, subjectId) {
    return LEAF_TERMS.reduce((sum, term) => sum + state.values[term].filter((one) => state.subjectOf[one.id] === subjectId).length, 0);
}

function subjectsOf(state, courseId) {
    return state.values[SUBJECT].filter((one) => state.courseOf[one.id] === courseId).length;
}

/** Drops a course left with no subject, if derivation added it. */
function pruneCourse(state, courseId, derived, onlyDerived) {
    if (!courseId || subjectsOf(state, courseId) || (onlyDerived && !derived.courses[courseId])) {
        return state;
    }
    delete derived.courses[courseId];
    return removeValue(state, COURSE, courseId);
}

/** Unchecks a leaf; a derived subject left with no leaf goes, and then its derived course. */
export function uncheckLeaf(state, term, leafId) {
    const derived = derivedOf(state);
    const subjectId = state.subjectOf[key(leafId)];
    let next = removeValue(state, term, leafId);
    if (subjectId && derived.subjects[subjectId] && !leavesOf(next, subjectId)) {
        const courseId = next.courseOf[subjectId];
        next = removeValue(next, SUBJECT, subjectId);
        delete derived.subjects[subjectId];
        next = pruneCourse(next, courseId, derived, true);
    }
    return { ...next, derived };
}

/** «Añadir solo la materia»: the subject and its course, chosen on purpose. */
export function addSubjectOnly(state, subject, course) {
    const derived = derivedOf(state);
    const courseId = key(course && course.id);
    let next = state;
    if (ID.test(courseId) && !hasValue(next, COURSE, courseId)) {
        next = addCourse(next, course);
    }
    next = addSubject(next, subject, courseId);
    delete derived.subjects[key(subject && subject.id)];
    delete derived.courses[courseId];
    return { ...next, derived };
}

/** «Quitar materia» in the selector: its leaves go, and its course if left empty. */
export function dropSubject(state, subjectId) {
    const derived = derivedOf(state);
    const target = key(subjectId);
    const courseId = state.courseOf[target];
    const result = removeSubject(state, target);
    delete derived.subjects[target];
    let next = pruneCourse(result.state, courseId, derived, false);
    // The subject itself, its leaves, and the course if it went with it.
    const removed = 1 + result.removed + (next.values[COURSE].length < result.state.values[COURSE].length ? 1 : 0);
    next = { ...next, derived };
    return { state: next, removed };
}
```

Note on `dropSubject`: it is an explicit action by the curator, so it removes the emptied course whether derived or not (`onlyDerived` false). `uncheckLeaf` is implicit, so it only removes what derivation added (`onlyDerived` true).

- [ ] **Step 4: Run the tests to verify they pass**

Run: `node --test test/js/alignmentTree.test.js`
Expected: PASS, every test. The 26 existing tests still pass, because `createState` only gained a field none of them compare whole.

- [ ] **Step 5: Run the whole JS suite and commit**

Run: `make test-js`
Expected: 0 failures.

```bash
git add asset/js/core/alignmentTree.js test/js/alignmentTree.test.js
git commit -m "feat: TASK-090 derive a leaf's course and subject in the alignment model

Written with Claude Opus 5.5."
```

---

### Task 3: record the split and open the PR

**Files:**
- Modify: `docs/superpowers/specs/2026-12-15-task-090-drawer-redesign-design.md`: in «Delivery», split item 2 into 2a, 2b and 2c.

- [ ] **Step 1: Update the spec's delivery list**

Replace the line `2. **Part 2:** Curriculum read mode, the selector and the derivation rule.` with:

```markdown
2. **Part 2**, in three PRs (ruling 2026-12-15, so each stays reviewable):
   - **2a:** the competence descriptions and the derivation rule (data and model);
   - **2b:** the selector;
   - **2c:** the read mode.
```

- [ ] **Step 2: Run every suite**

Run: `make lint && make test && make test-js`
Expected: lint clean, PHPUnit OK, JS 0 failures.

- [ ] **Step 3: Commit, push, PR**

```bash
git add docs/superpowers/specs/2026-12-15-task-090-drawer-redesign-design.md docs/superpowers/plans/2026-12-15-task-090-part2a-derivation.md
git commit -m "docs: TASK-090 part 2 in three PRs; part 2a plan

Written with Claude Opus 5.5."
git push -u origin feature/task-090-part2-curriculum
gh pr create --base main --title "feat: TASK-090 part 2a, competence descriptions and course/subject derivation" --body "<what changes, tests, no UI yet>

🤖 Generated with [Claude Code](https://claude.com/claude-code)"
```

There is no UI change, so there is no browser check. Do not merge: the owner merges on request.
