# eXeLearning in the AI cataloguer — implementation plan

> For agentic workers: executed inline (superpowers:executing-plans) by the session that wrote it.

**Goal:** a declared `lomloe` anchoring becomes the curricular proposal without the model (TASK-055,
ADR-0029); packages give the model better text (TASK-054); TASK-053 closes with a real run.

**Architecture:** a pure parser (`ElpxDeclaredAlignment`) is shared by the extractor (the text piece) and the
propose runner (the declaration it resolves). `AiCataloguer` skips the curricular classifier when it gets a
resolved declaration. The payload and the stored proposal carry `declared`, and the panel shows it.

**Spec:** `docs/superpowers/specs/2026-12-10-elpx-cataloguer-design.md`.

## Global constraints

- PHP 8.4 target; PHPUnit 11.
- Project rules:
  - no PHPStan or Psalm;
  - Makefile unchanged;
  - docs in English, UI in Spanish.
- Package content is data: no new parsing surface; the XML/JSON caps and the entity refusal are kept.
- No paid run in CI. Container runs only read (propose, never apply).
- **Do not edit `src/` while a container evaluation runs.** The container mounts this working tree.

## Review focus

1. **A declaration with codes from another dataset (state minimums):** nothing resolves, so the model runs as
   today (R2).
2. **A package whose `lomloe` table is in `htmlView`:** the table must not be emitted twice, once in the piece
   and once in the page.
3. **A game JSON with unknown keys:** they are kept; only the listed UI keys are dropped.
4. **An old stored proposal without `declared`:** it decodes and the panel shows no note.
5. **A declared course without leaves:** the course and subject are still proposed, and the model is not
   called.

## Task 1 — ElpxDeclaredAlignment: `curriculo_lomloe` and statements

**Files:** `src/Service/Content/ElpxDeclaredAlignment.php`, `test/Service/Content/ElpxDeclaredAlignmentTest.php`.

- `TYPE_NAMES = ['lomloe', 'curriculo_lomloe']`. The XPath matches either.
- `fromJsonProperties(string $json): ?array` becomes public static, and it is today's `fromJson`.
- The output gains:
  - `statements`: code ⇒ text. For knowledge, `subtitulo1` and `subtitulo2` joined with « — »; for criteria,
    `descripcionCriterio`.
  - `stageLabel`: the raw stage.
  - `subjectNames`.
- The existing keys are unchanged.
- **Tests:** a `curriculo_lomloe` component is read; statements per code; competences still out.

## Task 2 — ContentExtractor (TASK-054 a, b, c)

**Files:** `src/Service/Content/ContentExtractor.php`, `test/Service/Content/ContentExtractorTest.php`.

- **(a)** In the ODE path, a component whose `odeIdeviceTypeName` is in `ElpxDeclaredAlignment::TYPE_NAMES`:
  - is not emitted in its page;
  - is parsed with `fromJsonProperties()`; the first one becomes a piece placed after the metadata and before
    the pages:

    ```
    Anclaje declarado por los autores del paquete
    Etapa: …
    Curso: …
    Materia: …
    Saberes básicos:
    - CODE — statement
    Criterios de evaluación:
    - CODE — statement
    ```
  - limit `declared_alignment_piece` (default `true`); with `false` there is no piece, but the component is
    still not emitted in the page.
- **(b)** Game data. `exeGameStrings()` and `jsonStrings()` gain a keyed walk that returns
  `[primary[], secondary[]]` and drops these keys:
  - `/^msgs?$/`, `/^msg[A-Z0-9]/`, `customMessages`;
  - `/^(url|audio)/i`, `/^id$/i`, `/ID$/`, `/color$/i`;
  - `/^author/i`, `textButtonScorm`, `typeGame`, `version`, `footer`.

  Primary keys are `instructions`, `instructionsExe`, `textText`, `eText`, `question`, `quextion`, `title`,
  `definition`, `word` and `item`. Every other kept key is secondary.
- **(c)** `odePageText()` emits, per page, the title, the blocks' visible text and primary lines, then all
  secondary lines. The per-fragment dedup is unchanged.
- **Tests:**
  - the piece is first, with statements, without competences and without the table text; it is turned off
    by the limit; `curriculo_lomloe` is read;
  - `msgs`/`msgOnlySave`/`url`/`textButtonScorm` are absent, while an unknown key and `alt` are kept;
  - a question appears before its options and feedback, and with a tight `max_total_chars` the question
    survives while the feedback is cut;
  - the existing elpx tests still pass. Adapt `testElpxJsonPropertiesAreUsedOnlyWhenHtmlViewIsEmpty` only if
    the type is `lomloe`; it is `text`, so it is untouched.

## Task 3 — Declared path: runner, cataloguer, storage (TASK-055)

**Files:** `src/Service/Ai/AiCataloguer.php`, `ProposeRunner.php`, `StoredProposal.php`, the factory of
`ProposeRunner` in `config/module.config.php`, and their tests.

- **`ProposeRunner`** gets two closures:
  - `declaredReader(string $path): ?array`, which is `ElpxDeclaredAlignment::fromFile`;
  - `declaredResolver(array): array`, which is `DeclaredAlignmentResolver::resolve`.

  For each file, the first declaration that is read is resolved. If any dimension has ids, it is passed as
  `declared`: `['alignment' => dims, 'unresolved' => …, 'stage' => …, 'courses' => labels]`. It is passed
  to `propose()` and through to the payload, as `declared` (without ids) plus `alignment`.
- **`AiCataloguer::propose(..., ?array $declared = null)`.** With a non-empty `declared['alignment']`:
  - the curricular classifier is skipped;
  - `alignment` is the declared dimensions plus the tags;
  - `justifications` is «Declarado en el paquete eXeLearning» for each declared knowledge and criterion;
  - `declared` is `['source' => 'package', 'unresolved' => …]`;
  - `debug.curricular` is `['skipped' => 'declared']`.
- **`StoredProposal`:**
  - `encode` writes `declared` (`source`, `unresolved` capped at 50 entries) when present;
  - `decode` returns it, or omits it;
  - the encode input is the job's proposal: check `AiProposeJob`/`StoredProposalWriter`, which pass the
    runner payload.
- **Tests:**
  - `AiCataloguerTest`: no curricular call; the declared ids and justifications; the tags still classified;
    no declaration and an empty one take the classifier path;
  - `ProposeRunnerTest`: reader, resolver and pass-through;
  - `StoredProposalTest`: round trip and an old proposal.

## Task 4 — Review note (TASK-055, D4)

**Files:**
- `asset/js/core/declaredNote.js` (new, pure): `declaredNote(declared, t)` returns
  `{text, unresolved: [{kindLabel, values}]}`, or null.
- `asset/js/ui/aiPropose.js`: render after `.oer-recatalog-diff` for a live proposal and for a stored one.
- The CSS in `oer-master-view.css`.
- The `js_translate_strings` in `config/module.config.php`.
- **Tests:** `test/js/declaredNote.test.js`.

## Task 5 — Harness, measurements, docs

- `test/container/evaluation-set.php`:
  - blind by default: the extractor limit `declared_alignment_piece = false`, and no declared reader;
  - `--guided`: the piece and the real reader and resolver;
  - the label records the mode.
- **Runs:**
  - (2) blind, 3 runs, after Task 2;
  - (3) guided, 1 run, after Task 3;
  - (4) `propose-harness.php` on one REA with a `.elpx`.
- **Docs:** backlog (TASK-053, 054, 055), traceability, project memory, RF-020 note, and the spec's results
  section.
