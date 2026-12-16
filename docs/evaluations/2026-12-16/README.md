# Evaluation runs of 2026-12-16: the REA's own course and subject as the AI's starting point

Reproducibility record of the measurements behind [ADR-0033](../../decisions/0033-existing-anchor-starts-curricular-search.md)
(TASK-091 in the [backlog](../../backlog.md)). It holds:
- what was run;
- on which code, settings and data;
- how to run it again;
- what each run measured and cost.

## Contents

| File | What it is |
| --- | --- |
| `runs.csv` | One row per report: config (with the hint mode), precision, recall, F1 and TP/FP/FN per dimension, latency, tokens, cost |
| `compare.txt` | Per report: micro P/R/F1, cost, LLM calls, latency, hint outcomes; then the paired comparisons against blind quoted in ADR-0033 |
| `sha256sums.txt` | Checksums of the 10 raw files and of their archive |
| `scripts/run-hint.sh` | First batch: blind, true hint and wrong hint with option B |
| `scripts/run-hint-strict.sh` | Second batch: true and wrong hint with the strict fallback |
| `scripts/compare.py` | Rebuilds `compare.txt` from the raw reports |
| `scripts/summarize.py` | Rebuilds `runs.csv` from the raw reports (the 2026-12-11 script plus the hint column) |

## Raw reports

The JSON reports and console logs are not in this repository, which is public, because they name catalogue items.
They are kept by the owner in `~/oer-evaluations/2026-12-16-hint-*`, archived as
`~/oer-evaluations/2026-12-16-raw-reports.tar.xz`. `sha256sums.txt` identifies every file.

## Environment

| Item | Value |
| --- | --- |
| Container | `omeka-s-moduletemplate-omekas-1`, as in the [record of 2026-12-11](../2026-12-11/README.md) |
| Catalogue | Local test catalogue, read only: the harness runs `propose`, never `apply` |
| Curriculum | `cur:` model (ADR-0022) |
| LLM endpoint | OpenRouter (`provider = openai`, `base_url = https://openrouter.ai/api/v1`) |
| Code, first batch | `affb588` on `feature/ai-existing-anchor-hint` (option B: fall back only when nothing is found inside) |
| Code, second batch | `6a96e03`, same branch (strict fallback). The blind path without a hint is the same in both commits, so the blind report of the first batch is the baseline of both |

### Stored module settings

The production configuration of ADR-0031, unchanged since the record of 2026-12-11:

| Setting | Value |
| --- | --- |
| `oermanager_llm_model` (classification, axes) | `openai/gpt-4o-mini` |
| `oermanager_llm_extraction_model` (distillation) | `openai/gpt-5.6-luna` |
| `oermanager_llm_reasoning_effort` | `low` |
| `oermanager_llm_temperature`, `_max_tokens`, `_content_token_cap` | 0.3, 1024, 6000 |
| `oermanager_llm_vision_enabled` | true |
| `oermanager_llm_decision_enabled`, `_model` | true, `typesafe/jev-1.13` |
| `oermanager_llm_decision_threshold`, `_max_teaches`, `_max_assesses` | 0.6, 4, 3 |
| `oermanager_llm_rerank_model`, `_rerank_reasoning_effort` | `google/gemini-3.7-flash`, `low` |
| `oermanager_ai_use_existing_anchor` | not stored (on). The harness passes the hint itself with `--hint` |

## Data

The 13 REA of the 2026-12-11 classifier test, drawn at random within each stage (seed 1): 46062, 46064, 46070,
46080, 46090, 46092, 46108, 46118, 46122, 46126, 46150, 46154, 62201 (5 ESO, 6 Primaria, 2 Infantil). Three runs
per REA and mode. Every run is blind to the declared anchoring (ADR-0029).

The hint modes of `test/container/evaluation-set.php`:
- none: no hint, as before;
- `--hint=truth`: the REA's declared courses and subjects, as `ProposeRunner` would pass them for a REA anchored
  correctly. This is the ceiling;
- `--hint=wrong`: the first declared course and another subject of that course, to test the fallback.

## Runs

| Report | Code | Runs (failed) | Cost | Hint confirmed |
| --- | --- | --- | --- | --- |
| `hint-blind` | `affb588` | 39 (0) | $0.65 | — |
| `hint-truth` | `affb588` | 39 (0) | $0.56 | not checked |
| `hint-wrong` | `affb588` | 38 (1) | $0.54 | not checked |
| `hint-truth-strict` | `6a96e03` | 39 (0) | $0.59 | 39 of 39 |
| `hint-wrong-strict` | `6a96e03` | 38 (1) | $0.58 | 7 of 38 |

Total $2.91. Both failed runs are the provider's 120 s timeout.

## Results

Paired bootstrap over REA (TP/FP/FN summed per REA over its runs, 10 000 resamples, seed 1). F1 is micro and strict.

| | Blind | True, B | Wrong, B | True, strict | Wrong, strict |
| --- | --- | --- | --- | --- | --- |
| Knowledge F1 | 0.371 | 0.502, +0.131 [+0.055, +0.209] | 0.163, −0.208 | 0.510, +0.139 [+0.073, +0.208] | 0.328, −0.043 [−0.130, +0.018] |
| Criteria F1 | 0.459 | 0.543, +0.085 [−0.022, +0.206] | 0.173, −0.286 | 0.568, +0.109 [+0.006, +0.214] | 0.392, −0.066 [−0.154, −0.007] |
| Subject F1 | 0.750 | 1.000 | 0.304, −0.446 | 1.000 | 0.653, −0.097 [−0.247, −0.007] |
| Course F1 | 0.765 | 1.000 | 0.962 | 1.000 | 0.776, +0.011 |
| LLM calls per proposal | 9.3 | 6.0 | 6.9 | 7.0 | 8.8 |
| Cost per proposal | $0.0166 | $0.0144 | $0.0142 | $0.0150 | $0.0154 |
| Median latency | 17.5 s | 13.5 s | 13.6 s | 15.2 s | 18.9 s |

With the true hint, course and subject are perfect by construction: the hint gives them. With option B, a wrong
subject finds leaves inside itself, so its fallback never fired. The strict check rejects 31 of 38 wrong hints.
The 7 accepted fall on two REA (all three runs each) and on one run of a third.

## Running it again

1. Restore the code and the stored settings above. The API key is the deployment's.
2. `sh scripts/run-hint.sh` (about $1.75) and, on `6a96e03` or later, `sh scripts/run-hint-strict.sh`
   (about $1.20). Each stops when its spend passes its cap.
3. `python3 -I scripts/summarize.py ~/oer-evaluations 2026-12-16 > runs.csv`
4. `python3 -I scripts/compare.py BLIND.json ALT.json...`

Provider latency and model versions behind the OpenRouter names change over time, so a re-run reproduces the
method and should land within the intervals, not on the same digits.
