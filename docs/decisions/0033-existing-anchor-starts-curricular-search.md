# ADR-0033: The REA's own course and subject start the AI's curricular search, once a blind choice confirms them

## Estado

**Aceptado (2026-12-16)**, by the owner: option B on 2026-12-16, then option 1 (strict fallback) after the first
measurement. It adds a starting point to the curricular classifier of ADR-0021 and ADR-0031. It does not touch
the declared anchoring of ADR-0029, which skips the classifier.

## Contexto

The classifier searches blind. It chooses stage, subject and course, and then knowledge and criteria inside them.
Many REA reach «Proponer con IA» with a course and a subject already written (`lrmi:educationalLevel`,
`schema:about`), by a person or by an earlier reviewed proposal. The blind search ignored them. Its errors on the
blind set start in that delimitation: knowledge F1 ≈ 0.34 and subject F1 ≈ 0.68 with Jev and the gemini reranker
(ADR-0031).

Option B was implemented first. `ProposeRunner` passes the REA's course and course-subject ids as a hint (ids
only, never text). The classifier resolves them in the curriculum, read only (`CurModel::anchorHint`). With
subjects, it searches knowledge and criteria inside them and skips the stage and subject steps. With only courses,
it chooses the subject among those courses' subjects. If nothing is found inside, it searches blind.

It was measured on 13 REA × 3 runs, read only, with production settings
([record of 2026-12-16](../evaluations/2026-12-16/README.md)):
- blind;
- the true hint (the REA's declared course and subject), which is the ceiling;
- a wrong hint: another subject of the same course, to test the fallback.

The true hint raised knowledge F1 from 0.371 to 0.502. The wrong hint dropped it to 0.163, and subject F1 dropped
from 0.750 to 0.304. A wrong subject still finds knowledge and criteria inside itself, so «nothing found» never
triggered the fallback.

## Alternativas consideradas

- **A. Blind, as before.** Ignores what the REA already says.
- **B. Trust the hint; fall back only when nothing is found inside.** Measured: a wrong hint is kept almost
  always and makes everything worse than blind.
- **C. Hint off by default, opt in per installation.** Safe, but it gives up the gain on the REA whose course
  and subject are right, which are the usual case.
- **D. Confirm the hinted subject with the blind subject choice before using it (strict fallback).** One more
  call. Chosen.

## Decisión

1. **Starting point.** When the AI proposes for an existing REA, `ProposeRunner` passes the course and
   course-subject resources of `lrmi:educationalLevel` and `schema:about` as a hint. Literals are ignored. The
   hint only bounds the search: course and subject are still derived from the proposed leaves (ADR-0016,
   fix of 2026-12-14).
2. **Confirmation.** With subjects in the hint, the classifier first makes the usual blind subject choice among
   every subject of the hint's stages, without being told the hint. The hint is used only when that choice
   includes a hinted subject. Otherwise the classifier runs the whole blind path. A hint with only courses is not
   checked: the subject is chosen among those courses' subjects, as before.
3. **Fallback.** A confirmed hint that finds no knowledge or criteria inside also falls back to the blind path.
4. **Setting.** `oermanager_ai_use_existing_anchor`: absent or `1` = on (the default), `0` = blind as before.
   It is a stored setting, with no field in the configuration form.
5. **Trace.** The classifier's trace keeps a `hint` step with `confirmed` (true, false, or null when nothing was
   checked) and `fallback`. The evaluation set keeps it per run as `hint_step`.

## Consecuencias

Strict fallback against blind, 13 REA × 3, paired bootstrap over REA:

| | Blind | True hint | Wrong hint |
| --- | --- | --- | --- |
| Knowledge F1 | 0.371 | 0.510, +0.139 [+0.073, +0.208] | 0.328, −0.043 [−0.130, +0.018] |
| Criteria F1 | 0.459 | 0.568, +0.109 [+0.006, +0.214] | 0.392, −0.066 [−0.154, −0.007] |
| Subject F1 | 0.750 | 1.000 | 0.653, −0.097 [−0.247, −0.007] |
| Course F1 | 0.765 | 1.000 | 0.776, +0.011 |
| Hint confirmed | — | 39 of 39 | 7 of 38 |
| LLM calls / cost per proposal | 9.3 / $0.0166 | 7.0 / $0.0150 | 8.8 / $0.0154 |
| Median latency | 17.5 s | 15.2 s | 18.9 s |

- **True hint:** the strict check keeps all the gain of option B (knowledge 0.510 against 0.502). It is cheaper
  and faster than blind, because the stage step is skipped.
- **Wrong hint:** 31 of 38 runs reject the hint. Subject loses 0.10 against blind, instead of 0.45. What remains
  is concentrated in two REA whose content plausibly fits the wrong subject too, where the blind choice of
  several subjects includes it.
- **Course and subject are perfect with the true hint by construction.** The hint gives them and the leaves are
  searched inside. The gain to read is in knowledge and criteria, which are what the curator reviews.
- The gain depends on the REA's own anchoring being right. Its source is people and reviewed proposals. A REA
  with a wrong subject that the blind choice accepts will get a proposal inside that subject. The curator still
  reviews every proposal, and nothing is written without confirmation.
- 13 REA is a small sample. The intervals of knowledge and criteria with the true hint exclude zero. The losses
  with a wrong hint are small but real.
- The two failed runs (one per wrong-hint arm) are the provider's 120 s timeout on other calls.

## Fuentes

- TASK-091 in [backlog](../backlog.md); [record of 2026-12-16](../evaluations/2026-12-16/README.md) with
  `compare.txt`.
- ADR-0016 (course and subject derived from leaves), ADR-0021 (Jev), ADR-0022 (`cur:` model), ADR-0029
  (declared anchoring, blind evaluation), ADR-0031 (reranker).
- Code: `ProposeRunner::existingAnchor`, `AiCataloguer::propose` (`$hint`), `ItemContext::withHint`,
  `CurModel::anchorHint`, `CurriculumSearch::anchorHint`, `CurricularClassifier::confirmHintedSubjects`,
  `LlmSettings::USE_EXISTING_ANCHOR`; `test/container/evaluation-set.php --hint=truth|wrong`.

---

*Append-only record: ADRs are not deleted or rewritten. To change a decision, create a new ADR and mark this
one «Reemplazado por ADR-NNNN».*
