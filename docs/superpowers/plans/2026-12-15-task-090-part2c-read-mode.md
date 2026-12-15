# TASK-090 part 2c: the Curriculum tab's read mode — implementation plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** The Curriculum tab, when not editing, reads as the approved prototype:
- a header with «Anclaje curricular» and «Re-catalogar» at normal size;
- the AI proposal as one violet strip with «Revisar en el editor» and «Descartar propuesta»;
- «Sin encajar» first, in amber;
- the anchoring grouped course → subject, each subject with «S n · C n», its codes, and «Ver textos»;
- the thematic axis as chips.

**Architecture:**
- **Server:** `ItemPanelData` also resolves each leaf's course subject (`cur:materiaCurso`, no new read). `CurricularGrouping` adds `subjectGroups` to each course group; the existing keys stay.
- **View:** `drawer-details.phtml` renders the new read markup.
- **JS:** `aiPropose.js` adds «Revisar en el editor», and `recatalog.js` gains a delegated handler for the fix button.
- **CSS:** scoped under `#oer-detail-sidebar .oer-area-alignment[data-mode="read"]` in `oer-drawer.css`.

**Spec:** `docs/superpowers/specs/2026-12-15-task-090-drawer-redesign-design.md`, Part 2 «Read mode».

## Global constraints

- Read only: nothing here writes the REA. The edit mode, review, audit and undo are unchanged.
- **«Nada se pierde»:** every value the REA has still shows. Orphans keep their reasons, and a leaf whose subject is not among its course's subjects shows under «Otros» in that course.
- No new reads per value. UI strings in Spanish; code and docs in English.
- Commits end with `Written with Claude Opus 5.5.` and carry no Co-Authored-By.

## Rulings

- **R1: one action for «Sin encajar».** The spec gave each unfitted value its own «Quitar» / «Añadir materia» in read mode. Those are writes, and in this module writes go through the editor's review step. So read mode shows a single «Resolver en el editor», which opens the editor, where «Sin encajar» has those actions. Cost if wrong: one extra click.

## Review focus

1. **A leaf whose subject is not declared in its course.** Expected: it shows under «Otros» of that course, never dropped. Pinned in Task 1.
2. **A course with two subjects.** Expected: two cards, each with only its leaves. Pinned in Task 1.
3. **A leaf title without « · »** (no code). Expected: the whole title is used as the code chip, with an empty text. Pinned in Task 2.
4. **No stored proposal.** Expected: no strip, and the header still shows «Re-catalogar». Checked in the browser.
5. **Edit mode.** Expected: the read header and cards are hidden while editing; `recatalogReadMode.test.js` still passes.

---

### Task 1: subject groups on the server

**Files:**
- Modify: `src/Service/ItemPanelData.php`: values carry `subjectId`.
- Modify: `src/Service/Governance/CurricularGrouping.php`: build `subjectGroups`.
- Test: `test/Service/Governance/CurricularGroupingTest.php`

- [ ] **Step 1: Failing test.** Append to `CurricularGroupingTest`:

```php
    /** TASK-090 part 2c: each course group lists its subjects with their own leaves. */
    public function testSubjectGroupsSplitACourseByItsSubjects(): void
    {
        $result = CurricularGrouping::build([
            'lrmi:educationalLevel' => [$this->value(1, '5º Primaria', 1)],
            'schema:about' => [$this->value(10, 'Medio · 5º Primaria', 1, 10), $this->value(11, 'Matemáticas · 5º Primaria', 1, 11)],
            'lrmi:teaches' => [$this->value(20, 'SB1 · Saber', 1, 10), $this->value(21, 'SB9 · Suelto', 1, 99)],
            'lrmi:assesses' => [$this->value(30, 'CE1 · Criterio', 1, 11)],
        ]);
        $groups = $result['groups'][0]['subjectGroups'];
        $this->assertSame([10, 11, null], array_column($groups, 'subjectId'));
        $this->assertSame(['SB1 · Saber'], $groups[0]['teaches']);
        $this->assertSame([], $groups[0]['assesses']);
        $this->assertSame(['CE1 · Criterio'], $groups[1]['assesses']);
        $this->assertSame('', $groups[2]['title']);
        $this->assertSame(['SB9 · Suelto'], $groups[2]['teaches']);
        // The flat lists stay for other readers.
        $this->assertSame(['SB1 · Saber', 'SB9 · Suelto'], $result['groups'][0]['teaches']);
    }
```

and change the helper to accept an optional subject id:

```php
    private function value(int $id, string $title, ?int $courseId, ?int $subjectId = null): array
    {
        return ['id' => $id, 'title' => $title, 'courseId' => $courseId, 'subjectId' => $subjectId];
    }
```

Run: `vendor/bin/phpunit -c test/phpunit.xml --filter CurricularGroupingTest`
Expected: FAIL with an undefined index `subjectGroups`.

- [ ] **Step 2: Implement.**

In `CurricularGrouping::build()`, each new group also gets `'subjectGroups' => []`. After the existing bucket loop, before `return`, add:

```php
        // TASK-090 part 2c: the read mode shows course → subject. A leaf
        // whose subject is not among its course's subjects goes to a last
        // entry with no subject («Otros»): nothing is lost.
        foreach ($groups as $courseId => $group) {
            $bySubject = [];
            foreach ($alignment[self::SUBJECT_TERM] ?? [] as $subject) {
                if ($subject['courseId'] === $courseId) {
                    $bySubject[$subject['id']] = [
                        'subjectId' => $subject['id'], 'title' => $subject['title'], 'teaches' => [], 'assesses' => [],
                    ];
                }
            }
            $rest = ['subjectId' => null, 'title' => '', 'teaches' => [], 'assesses' => []];
            foreach ([self::TEACHES_TERM => 'teaches', self::ASSESSES_TERM => 'assesses'] as $term => $bucket) {
                foreach ($alignment[$term] ?? [] as $value) {
                    if ($value['courseId'] !== $courseId) {
                        continue;
                    }
                    $subjectId = $value['subjectId'] ?? null;
                    if (null !== $subjectId && isset($bySubject[$subjectId])) {
                        $bySubject[$subjectId][$bucket][] = $value['title'];
                    } else {
                        $rest[$bucket][] = $value['title'];
                    }
                }
            }
            if ($rest['teaches'] || $rest['assesses']) {
                $bySubject[] = $rest;
            }
            $groups[$courseId]['subjectGroups'] = array_values($bySubject);
        }
```

Also update the `@param` and `@return` docblocks: `subjectId:?int` on input, and `subjectGroups:list<array{subjectId:?int, title:string, teaches:list<string>, assesses:list<string>}>` on each group.

In `ItemPanelData::alignment()`, add to each value:

```php
                    'subjectId' => $this->subjectIdFor($term, $id, $target),
```

and the method:

```php
    /**
     * TASK-090 part 2c: the course subject a value belongs to. A subject is
     * its own; a knowledge item or criterion names it (`cur:materiaCurso`),
     * read without loading its title; courses and axes have none.
     */
    private function subjectIdFor(string $term, int $id, AbstractResourceEntityRepresentation $target): ?int
    {
        if (CurricularGrouping::SUBJECT_TERM === $term) {
            return $id;
        }
        if (CurricularGrouping::TEACHES_TERM !== $term && CurricularGrouping::ASSESSES_TERM !== $term) {
            return null;
        }
        $subject = CurModel::refId($target, CurModel::EDGE_MATERIA_CURSO);
        return $subject > 0 ? $subject : null;
    }
```

Run: `vendor/bin/phpunit -c test/phpunit.xml --filter 'CurricularGroupingTest|ItemPanelData|PanelAreas'` and then `make lint`.
Expected: OK, and lint clean.

- [ ] **Step 3: Commit:** `feat: TASK-090 the panel groups each course's leaves by subject`

---

### Task 2: the read markup

**Files:**
- Modify: `view/oer-manager/admin/index/drawer-details.phtml` (the `.oer-area-alignment` section, around lines 443-485)
- Test: `test/js/drawerShell.test.js` (append)

- [ ] **Step 1: Failing test.** Append:

```js
test('el modo lectura agrupa curso → materia con códigos y «Ver textos» (2c)', () => {
    ['oer-read-head', 'oer-read-course', 'oer-read-subject', 'oer-read-codes', 'oer-read-texts', 'oer-read-fix']
        .forEach((cls) => assert.ok(partial.includes(cls), cls));
    assert.ok(partial.indexOf('oer-align-orphans') < partial.indexOf('oer-read-course'), '«Sin encajar» first');
    assert.match(partial, /\$translate\('Ver textos'\)/);
    assert.match(partial, /\$translate\('Resolver en el editor'\)/);
});
```

- [ ] **Step 2: Implement.** Replace the section's inner markup, from `<div class="oer-anchor-read">` to the closing of `<div class="oer-anchor-bar"></div>`, with:

```php
            <?php
            // TASK-090 part 2c: a title «CODE · text» splits into its code chip and text.
            $split = static function (string $title): array {
                $at = strpos($title, ' · ');
                return false === $at ? [$title, ''] : [substr($title, 0, $at), substr($title, $at + strlen(' · '))];
            };
            ?>
            <div class="oer-read-head">
                <h4 class="oer-read-title"><?php echo $escape($translate('Anclaje curricular')); ?></h4>
                <div class="oer-anchor-bar"></div>
            </div>
            <div class="oer-anchor-read">
                <?php if (PanelAreas::STATE_EMPTY === $anchor['state']): ?>
                <p class="oer-drawer-empty">
                    <?php echo $escape($translate(PanelAreas::ALIGNMENT_EMPTY_TEXT)); ?>
                </p>
                <?php else: ?>
                <?php if ($anchor['alignment']['orphans']): ?>
                <div class="oer-align-orphans">
                    <h5><?php echo $escape($translate('Sin encajar')); ?> · <?php echo count($anchor['alignment']['orphans']); ?></h5>
                    <?php foreach ($anchor['alignment']['orphans'] as $orphan): ?>
                    <p class="oer-align-orphan"><?php
                        $label = $termLabels[$orphan['term']] ?? $orphan['term'];
                        $reason = $orphanReasons[$orphan['reason']] ?? null;
                        echo $escape($reason
                            ? sprintf('%s: %s (%s)', $label, $orphan['title'], $reason)
                            : sprintf('%s: %s', $label, $orphan['title']));
                    ?></p>
                    <?php endforeach; ?>
                    <?php // Ruling R1: the fix is a write, so it goes through the editor's review. ?>
                    <button type="button" class="button oer-read-fix"><?php echo $escape($translate('Resolver en el editor')); ?></button>
                </div>
                <?php endif; ?>
                <?php foreach ($anchor['alignment']['groups'] as $group): ?>
                <section class="oer-read-course">
                    <h5 class="oer-read-course-title"><?php echo $escape($group['courseTitle']); ?></h5>
                    <?php foreach ($group['subjectGroups'] ?? [] as $subject): ?>
                    <?php
                    $name = '' === $subject['title']
                        ? $translate('Otros')
                        : preg_replace('/ · ' . preg_quote($group['courseTitle'], '/') . '$/u', '', $subject['title']);
                    $leaves = array_merge(
                        array_map(static fn (string $one): array => ['C', $one], $subject['assesses']),
                        array_map(static fn (string $one): array => ['S', $one], $subject['teaches'])
                    );
                    ?>
                    <div class="oer-read-subject">
                        <div class="oer-read-subject-head">
                            <span class="oer-read-subject-name"><?php echo $escape($name); ?></span>
                            <span class="oer-read-counts"><?php echo $escape(sprintf('S %d · C %d', count($subject['teaches']), count($subject['assesses']))); ?></span>
                        </div>
                        <?php if ($leaves): ?>
                        <p class="oer-read-codes">
                            <?php foreach ($leaves as [$kind, $title]): ?>
                            <span class="oer-read-code"><?php echo $escape($kind . ' ' . $split($title)[0]); ?></span>
                            <?php endforeach; ?>
                        </p>
                        <details class="oer-read-texts">
                            <summary><?php echo $escape($translate('Ver textos')); ?></summary>
                            <ul>
                                <?php foreach ($leaves as [$kind, $title]): ?>
                                <?php [$code, $text] = $split($title); ?>
                                <li><span class="oer-read-code"><?php echo $escape($kind . ' ' . $code); ?></span> <?php echo $escape($text); ?></li>
                                <?php endforeach; ?>
                            </ul>
                        </details>
                        <?php else: ?>
                        <p class="oer-read-only"><?php echo $escape($translate('Solo la materia, sin saberes ni criterios')); ?></p>
                        <?php endif; ?>
                    </div>
                    <?php endforeach; ?>
                </section>
                <?php endforeach; ?>
                <?php if ($anchor['alignment']['axes']): ?>
                <div class="oer-align-axes">
                    <h5><?php echo $escape($termLabels['dcterms:relation']); ?></h5>
                    <p><?php foreach ($anchor['alignment']['axes'] as $axis): ?><span class="oer-read-chip"><?php echo $escape($axis); ?></span> <?php endforeach; ?></p>
                </div>
                <?php endif; ?>
                <?php endif; ?>
            </div>
            <div class="oer-anchor-slot" data-recatalog="<?php echo $recatalogAttr; ?>"></div>
```

The `.oer-anchor-bar` moves into the head; `drawerDetails.js` finds it with `content.querySelector`, so the move is safe.

Run: `node --test test/js/drawerShell.test.js test/js/recatalogReadMode.test.js` and `make test`.
Expected: PASS. If a PHPUnit view test asserts the old `oer-align-group` markup, update that assertion to the new classes and record a ruling.

- [ ] **Step 3: Commit:** `feat: TASK-090 the Curriculum read mode groups course → subject`

---

### Task 3: AI strip, fix button and read-mode style

**Files:**
- Modify: `asset/js/ui/aiPropose.js` (`prefillStoredProposal`): add «Revisar en el editor».
- Modify: `asset/js/ui/recatalog.js` (`initRecatalog` or the module's delegated handlers): a `.oer-read-fix, .oer-ai-stored-review` click triggers the section's `.oer-anchor-edit`.
- Modify: `asset/css/oer-drawer.css` (append)
- Test: `test/js/drawerShell.test.js` (append)

- [ ] **Step 1: Failing test.** Append:

```js
test('la franja de la IA lleva «Revisar en el editor» y el modo lectura su estilo (2c)', () => {
    const ai = read('asset/js/ui/aiPropose.js');
    const rec = read('asset/js/ui/recatalog.js');
    assert.match(ai, /oer-ai-stored-review/);
    assert.match(rec, /\.oer-read-fix, \.oer-ai-stored-review/);
    assert.match(drawerCss, /#oer-detail-sidebar \.oer-area-alignment\[data-mode="read"\] \.oer-read-subject\s*\{/);
    assert.match(drawerCss, /#oer-detail-sidebar \.oer-area-alignment\[data-mode="edit"\] \.oer-read-title\s*\{[^}]*display:\s*none/);
});
```

- [ ] **Step 2: Implement.**

In `prefillStoredProposal`, after `$discard` is built:

```js
    const $review = $('<button>').attr('type', 'button').addClass('button oer-ai-stored-review')
        .text(Omeka.jsTranslate('Revisar en el editor'));
```

and the box becomes `.append($notice, $discard, $review)`.

In `recatalog.js`, next to the other delegated handlers:

```js
    // TASK-090 part 2c: the read mode's ways into the editor.
    $(document).on('click', '.oer-read-fix, .oer-ai-stored-review', function () {
        $(this).closest('.oer-area-alignment').find('.oer-anchor-edit').trigger('click');
    });
```

Append to `asset/css/oer-drawer.css`:

```css
/* ---- TASK-090 part 2c: the Curriculum tab's read mode ------------------ */

#oer-detail-sidebar .oer-read-head {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 10px 12px;
    margin-bottom: 16px;
}

#oer-detail-sidebar .oer-area-alignment[data-mode="edit"] .oer-read-title {
    display: none;
}

#oer-detail-sidebar .oer-read-title {
    flex: 1;
    margin: 0;
    color: var(--ae-ink);
    font: 700 18px/1.3 var(--ae-sans);
}

/* The bar's buttons join the head row; the AI strip takes its own line. */
#oer-detail-sidebar .oer-area-alignment[data-mode="read"] .oer-anchor-bar {
    display: contents;
}

#oer-detail-sidebar .oer-anchor-edit {
    min-height: 38px;
    padding: 0 14px;
    border: 1px solid var(--ae-accent);
    border-radius: 6px;
    background: var(--ae-accent);
    color: var(--ae-on-accent);
    font: 600 14px/36px var(--ae-sans);
}

#oer-detail-sidebar .oer-ai-stored-box {
    order: 3;
    flex: 1 1 100%;
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px 12px;
    padding: 12px 16px;
    border: 1px solid var(--ae-ai);
    border-radius: 8px;
    background: var(--ae-ai-soft);
}

#oer-detail-sidebar .oer-ai-stored {
    flex: 1;
    margin: 0;
    color: var(--ae-ink);
}

#oer-detail-sidebar .oer-ai-stored-box .button {
    min-height: 32px;
    border-radius: 6px;
    background: var(--ae-surface);
    box-shadow: 0 0 0 1px var(--ae-ai) inset;
    color: var(--ae-ai);
    font: 600 13px/1 var(--ae-sans);
}

#oer-detail-sidebar .oer-area-alignment[data-mode="read"] .oer-align-orphans {
    display: flex;
    flex-direction: column;
    gap: 6px;
    margin-bottom: 16px;
    padding: 12px 16px;
    border: 1px solid var(--ae-unfit);
    border-radius: 8px;
    background: var(--ae-unfit-soft);
}

#oer-detail-sidebar .oer-align-orphans h5 {
    margin: 0;
    color: var(--ae-unfit);
    font: 700 14px/1.3 var(--ae-sans);
}

#oer-detail-sidebar .oer-align-orphan {
    margin: 0;
    color: var(--ae-ink);
}

#oer-detail-sidebar .oer-read-fix {
    align-self: flex-start;
    background: var(--ae-surface);
    box-shadow: 0 0 0 1px var(--ae-unfit) inset;
    color: var(--ae-unfit);
}

#oer-detail-sidebar .oer-read-course {
    display: flex;
    flex-direction: column;
    gap: 10px;
    margin-bottom: 18px;
}

#oer-detail-sidebar .oer-read-course-title,
#oer-detail-sidebar .oer-align-axes h5 {
    margin: 0;
    color: var(--ae-muted);
    font: 700 12px/1.2 var(--ae-sans);
    letter-spacing: 0.06em;
    text-transform: uppercase;
}

#oer-detail-sidebar .oer-area-alignment[data-mode="read"] .oer-read-subject {
    display: flex;
    flex-direction: column;
    gap: 8px;
    padding: 14px 16px;
    border: 1px solid var(--ae-rule);
    border-radius: 8px;
    background: var(--ae-surface);
}

#oer-detail-sidebar .oer-read-subject-head {
    display: flex;
    align-items: center;
    gap: 12px;
}

#oer-detail-sidebar .oer-read-subject-name {
    flex: 1;
    font: 600 15px/1.3 var(--ae-sans);
}

#oer-detail-sidebar .oer-read-counts,
#oer-detail-sidebar .oer-read-code {
    color: var(--ae-muted);
    font: 500 12.5px/1.3 var(--ae-mono);
}

#oer-detail-sidebar .oer-read-codes {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    margin: 0;
}

#oer-detail-sidebar .oer-read-codes .oer-read-code,
#oer-detail-sidebar .oer-read-chip {
    display: inline-block;
    padding: 3px 9px;
    border: 1px solid var(--ae-rule);
    border-radius: 999px;
    background: var(--ae-surface);
}

#oer-detail-sidebar .oer-read-texts summary {
    color: var(--ae-accent-ink);
    font-weight: 600;
    cursor: pointer;
}

#oer-detail-sidebar .oer-read-texts ul {
    margin: 8px 0 0;
    padding: 0;
    list-style: none;
}

#oer-detail-sidebar .oer-read-texts li {
    margin: 0 0 6px;
    line-height: 1.45;
}

#oer-detail-sidebar .oer-read-only {
    margin: 0;
    color: var(--ae-muted);
}
```

Run: `make lint && make test && make test-js`
Expected: all green.

- [ ] **Step 3: Commit:** `feat: TASK-090 Curriculum read mode: AI strip, fix button and look`

---

### Task 4: browser check, review and PR

- Hard reload the page and open the drawer of item 63458:
  - check the header row, the violet strip with three buttons, and the amber «Sin encajar» with «Resolver en el editor»;
  - check that «Revisar en el editor» opens the editor; then «Cancelar», without confirming;
  - check that the same width is kept.
- Open the drawer of an item with an anchoring, for example 63460: check the course → subject cards, the counts, the codes and «Ver textos».
- Run a fresh whole-branch review, then push and open the PR. Do not merge.
