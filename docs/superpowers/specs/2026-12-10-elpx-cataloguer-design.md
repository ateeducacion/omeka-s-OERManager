# eXeLearning packages in the AI cataloguer: TASK-053 close, TASK-054, TASK-055 — design

Date: 2026-12-10. Owner decisions: 2026-10-05 (TASK-053), 2026-10-06 (TASK-055), 2026-12-10 (this spec,
[ADR-0029](../../decisions/0029-declared-anchoring-replaces-curricular-ai.md)).
Evidence: [analysis of four real packages](2026-10-06-ai-cataloguer-elpx-analysis.md),
[TASK-053 design](2026-10-05-task-053-elpx-extraction-design.md).

## 1. Problem

eXeLearning packages are a large part of the channel. Their `lomloe` iDevice records the curricular anchoring
their authors chose: stage, course, subject, and each basic knowledge and criterion with its code and
statement. TASK-057 and TASK-080 already read and resolve it (`ElpxDeclaredAlignment`,
`DeclaredAlignmentResolver`, `DeclaredAnchoring`): on the 52-package evaluation set it resolves 11/11 courses,
25/25 subjects, 129/129 knowledge and 55/55 criteria. The wizard uses it (TASK-080); the AI cataloguer does
not. It runs the model over the package text, which loses that anchoring and was wrong in course in 4 of 4
analysed packages, with 0 of 19 declared leaves proposed.

State today:

- **TASK-053** (read `.elpx`): merged. Pending only a real propose on a REA with a `.elpx` medium.
- **TASK-054** (extraction depth): the three defects of the analysis remain. The `lomloe` statements never
  reach the model, because `jsonProperties` is read only when `htmlView` is empty. Game UI strings
  («¡Genial!», «Reiniciar») are 9–25 % of the extracted text. The 24 000-character budget is split evenly per
  page and cuts the end of each page, so questions are lost and messages kept.
- **TASK-055** (use the declared anchoring): not started.

Measured on the development instance (2026-12-10, read only): 57 packages with a `content.xml`, 56 with the
iDevice, all of type `lomloe`.

## 2. Decisions

- **D1 (owner, 2026-12-10, revises the decision of 2026-10-06).** When a package declares its anchoring and it
  resolves in the catalogue's curriculum, the curricular proposal **is** the declared anchoring: course,
  course subject, basic knowledge and criteria. The curricular model is not called. It is exact and costs
  nothing. The curator still confirms (ADR-0007). See ADR-0029.
- **D2 (owner, 2026-12-10).** Partial resolution: the resolved part is proposed, without the model, and the
  review lists the codes that were not found so that the curator completes them by hand.
- **D3 (owner, 2026-10-06, stands).** Only basic knowledge and criteria; specific competences stay out.
- **D4 (owner, 2026-10-06, stands).** The review shows a «Declarado en el paquete» block when the package
  declares an anchoring.
- **D5 (owner, 2026-12-10).** The divergence warning chosen earlier the same day is no longer needed: with D1
  there is no model proposal to compare with.
- **D6 (owner, 2026-12-10).** Paid runs are authorised: the evaluation set before and after, and one real
  propose to close TASK-053, with the current AI configuration and without writing to the catalogue.
- **D7 (owner, 2026-12-10).** The iDevice is read whether its type is `lomloe` or `curriculo_lomloe`. Every
  real package seen is `lomloe`, and the upstream repository has only `lomloe`. `curriculo_lomloe` is
  accepted with the same `jsonProperties` format, but no sample has been seen.
- **D8 (owner, 2026-10-05, stands).** Package content is data, never instructions. A package uploaded as
  `.zip` or exported as SCORM or IMS counts when it carries an ODE `content.xml`.

Rulings of this spec (mine, for the owner to override):

- **R1. Thematic axes still use the model.** Packages do not declare axes, so the tags classifier runs as
  today, over the distilled fiche. The distillation therefore still runs for a declared package.
- **R2. A declaration that resolves nothing falls back to today's model path**, with the declaration given to
  the model as text (TASK-054 a). An example is a package tagged with another region's dataset, such as the
  state minimums: its codes do not exist in the Canarias curriculum.
- **R3. The evaluation set runs blind by default.** Its ground truth is the declaration itself. With D1 a
  declared package would trivially score 100 %, and with TASK-054 (a) the answer would be in the text. To
  measure the model, the harness disables both the declared shortcut and the declared text piece, unless
  `--guided` is passed. `--guided` checks that the path works end to end; it is not a measure of the model.
- **R4. The text piece of TASK-054 (a) uses the package's own statements**, labelled as the authors'
  declaration, with codes. In the D1 path, the review shows the catalogue's own titles instead, never package
  text.
- **R5. A stored batch proposal carries its origin.** `StoredProposal` keeps version 1 and gains an optional
  `declared` key: the unresolved codes and a flag saying the curricular part came from the package. Decoding
  stays tolerant: an old proposal without the key decodes as before.

## 3. Design

### 3.1 Reading the declaration once (TASK-055)

`ProposeRunner` already gets the item's files from `OmekaMediaSource`. Before calling the cataloguer, it reads
the declaration of each file:

- through `ElpxDeclaredAlignment::fromFile()`, extended to `curriculo_lomloe` (D7);
- the first file that declares is used;
- the declaration is resolved with `DeclaredAlignmentResolver::resolve()`.

It hands the result to `AiCataloguer::propose()` as a new optional argument. The result holds:
- the ids per dimension: `lrmi:educationalLevel`, `schema:about`, `lrmi:teaches`, `lrmi:assesses`;
- `unresolved`.

The wizard's `DeclaredAnchoring` keeps its own chain; nothing there changes.

### 3.2 The cataloguer with a declaration (TASK-055)

`AiCataloguer::propose(..., ?array $declared = null)`:

- **The declaration resolves at least one dimension:**
  - the curricular classifier is not called;
  - the curricular alignment is the declared ids;
  - the justification of every declared leaf is «Declarado en el paquete eXeLearning»;
  - extraction, vision, distillation and the tags classifier run as today, and the axes are merged as today.
- **The declaration resolves nothing, or there is none:** today's path, unchanged.

The result gains `declared`:
- `source: "package"`;
- `unresolved`, a list of `{kind, value}` where kind is course, subject, knowledge or criterion;
- the stage and course labels declared, for the review.

`debug` records `curricular: {skipped: "declared"}`.

### 3.3 Proposal payload and storage (TASK-055)

- `ProposeRunner::run()` passes `declared` through. Its ids are already in `alignment`, enriched with titles
  as today.
- `StoredProposal::encode()` keeps the optional `declared` key (R5). `decode()` returns it when present.
- `StoredProposalWriter` and the batch job need no other change.

### 3.4 Review (TASK-055, D4)

The recatalog panel, for a live proposal (`aiPropose.js`, `handleProposalPayload`) and a stored one (the
`aiProposal` path), shows a «Declarado en el paquete» note when `declared` is present:

- «Anclaje curricular tomado del paquete eXeLearning (iDevice LOMLOE); no se ha usado IA para él.»
- When `unresolved` is not empty: «No se encontraron en el currículo: …», listing the codes by kind, so the
  curator can complete them.

The proposed terms go into the tree like any proposal and carry the declared justification. Nothing is
written until «Confirmar», as today.

### 3.5 Extraction depth (TASK-054)

All three changes are in `ContentExtractor`'s ODE path; generic ZIP, SCORM and PDF are untouched.

- **(a) Declared piece.** The `lomloe`/`curriculo_lomloe` component is read from `jsonProperties` even when
  `htmlView` has text. It is emitted as its own piece, first, outside the per-page split, and its table is
  not emitted again inside its page. Content:
  - stage, course and subject;
  - each knowledge item as code and statement (`nombre`, `subtitulo1`, `subtitulo2`);
  - each criterion as code and statement (`codigoCriterio`, `descripcionCriterio`);
  - no competences (D3).

  The piece is labelled «Anclaje declarado por los autores del paquete». A limit, `declared_alignment_piece`
  (default `true`), turns it off; the evaluation harness turns it off when blind (R3).
- **(b) Game data by key.** `exeGameStrings()` drops known UI keys and keeps content keys. The key lists come
  from the analysed packages and are pinned by tests: `msgs`, `customMessages`, `textButtonScorm`, `typeGame`,
  ids, colours, times, and the rubric's UI are dropped. Unknown keys are kept, so the filter never loses
  content.
- **(c) Priority inside a page.** A page piece orders its lines: title, visible text, then game instructions
  and questions, then options, answers and feedback. Truncation cuts the end of each piece, so it now cuts the
  least informative text first. Raising `max_total_chars` for packages is decided only after measuring
  (NFR-008: accuracy prevails over tokens), and by the owner.

### 3.6 Safety

- No new parsing surface. The declaration reuses `ElpxDeclaredAlignment`: in memory, size cap, no network,
  `<!ENTITY>` refused.
- Unresolved codes are shown as text, escaped.
- The model never receives the declared piece as an instruction; it stays inside the content block, as every
  extracted piece does (ADR-0011).

## 4. Testing and measurement

**TDD on the host, seen red first:**
- `ElpxDeclaredAlignmentTest`: `curriculo_lomloe`.
- `ContentExtractorTest`: the declared piece first, with statements and without competences; the piece can be
  turned off; game keys dropped and kept; the line order inside a page.
- `AiCataloguerTest`: with a declaration the curricular classifier is never called, the alignment equals the
  declared ids, justifications and `declared` are set, and the axes are still classified. A partial
  declaration proposes only what resolved. One that resolves nothing calls the classifier.
- `ProposeRunnerTest`: the first declaring file is used.
- `StoredProposalTest`: `declared` round trip, and an old proposal still decodes.
- JS tests of the review note (`aiPropose` model function).
- Synthetic fixtures only; no catalogue content is committed.

**Container, paid, read only (D6):**
- (1) Blind baseline of the evaluation set on `main`: 52 REA × 3 runs, label «elpx baseline 2026-12».
- (2) Blind after TASK-054, same set and runs: compares the model's own accuracy.
- (3) `--guided`, 1 run: course, subject, knowledge and criteria agree with the declaration, and the
  curricular step makes no model call (sanity of D1).
- (4) TASK-053: one `propose-harness.php` run on a REA whose only medium is a `.elpx`.

At about $0.005 per REA, the total stays under $2. The reports stay in `/tmp` and their figures go into the
backlog.

## 5. Out of scope

- The wizard (TASK-080, done).
- Raising `max_total_chars` (owner, after measurement 2).
- Classifying axes from the package (TASK-086 redefines them).
- The legacy `.elp` format.

## 6. Delivery

One branch, three commits plus docs:
- TASK-054 extraction;
- TASK-055 cataloguer, payload and storage;
- TASK-055 review;
- measurements and docs.

Closing:
- TASK-053 after run 4;
- TASK-054 after run 2, with the budget question left to the owner;
- TASK-055 after run 3.

## 7. Results (2026-12-10, container, read only; evaluation set of 54 REA)

| Run | Mode | Knowledge F1 (micro) | Criteria F1 (micro) | Leaves hit | Course exact | Cost per proposal |
| --- | --- | --- | --- | --- | --- | --- |
| `main` | «blind», but leaking | 0.39 | 0.38 | 358/762 | 52/162 | $0.0049 |
| Fair baseline: `main` without the `lomloe` table | blind | 0.27 | 0.28 | 258/762 | 54/162 | $0.0050 |
| After TASK-054 | blind | 0.26 | 0.27 | 246/762 | 51/162 | $0.0048 |
| After TASK-055 | guided, 1 run | 1.00 | 1.00 | 254/254 | 54/54 | $0.0029 |

The «blind» runs are 3 runs each; the guided run is 1.

Findings:

- **The baselines were not blind.** The `lomloe` table was emitted as page text, and its `htmlView` carries
  every declared code: 257/257 codes in 55 of 56 packages, without statements. The classifier sees its
  candidates with their codes, so it matched the answer. Every earlier figure on this set includes that leak,
  among them October's TASK-062 runs and today's first run. The fair baseline replaces it. It was run as `main`'s
  extractor with only that table skipped, applied temporarily and never committed.
- **TASK-054 (b, c) do not move accuracy.** They are inside the run-to-run noise, and they save about 4 % of
  input tokens. They stay: they remove interface text and do no harm. Raising `max_total_chars` is not
  supported by these figures. No declared leaf was lost to the budget (cut 0); the losses are «shown not
  chosen».
- **TASK-055 is exact.** Courses, subjects, knowledge and criteria all match. There is no curricular model call
  (2 calls per proposal: the fiche and the axes). Latency falls from 10.1 s to 5.7 s and cost by 40 %.
- **TASK-053:** a real `ProposeRunner::run()` on «La vivienda inteligente» (#41433, only a `.elpx`) proposed
  4º ESO, Tecnología · 4º ESO, two knowledge items and one criterion. They match the package exactly. There
  were no curricular calls and it took 4.8 s. In October this REA got the course wrong and 0/3 leaves right.

Total cost of the runs: about $2.52. The owner authorised going past the first $2 estimate for the fair
baseline.

Reproducibility record (commands, code, settings, data, per-run metrics and costs):
[docs/evaluations/2026-12-10](../../evaluations/2026-12-10/README.md).

