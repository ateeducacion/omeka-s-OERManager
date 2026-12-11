# Evaluation runs of 2026-12-11: TASK-068 confirmation and classifier model

Reproducibility record of the last TASK-068 measurements. It holds:
- what was run;
- on which code, settings and data;
- how to run it again;
- what each run measured and cost.

The decision taken on these figures is [ADR-0031](../../decisions/0031-llm-reranker-of-jev-candidates.md). The first passes
(10 REA, 2026-12-10) are in the [record of 2026-12-10](../2026-12-10/README.md) and in TASK-068 of the [backlog](../../backlog.md).

## Contents

| File | What it is |
| --- | --- |
| `runs.csv` | One row per report: config, precision, recall, F1 and TP/FP/FN per dimension, latency, tokens, cost, and calls and cost per resolved model |
| `paired-bootstrap.txt` | The paired comparisons REA by REA quoted in ADR-0031 |
| `sha256sums.txt` | Checksums of the 15 raw files and of their archive |
| `scripts/run-final.sh` | The 3 arms of the full-set confirmation |
| `scripts/run-classifier.sh` | The 2 arms of the classifier-model test |
| `scripts/paired-bootstrap.py` | Rebuilds `paired-bootstrap.txt` from the raw reports |
| `scripts/summarize.py` | Rebuilds `runs.csv` from the raw reports |

## Raw reports

The JSON reports and console logs are not in this repository, which is public, because they name catalogue items.
They are kept by the owner in `~/oer-evaluations/2026-12-11-*`, archived as
`~/oer-evaluations/2026-12-11-raw-reports.tar.xz` (288 KB). `sha256sums.txt` identifies every file.

Two reports of a first attempt at the classifier test failed on the OpenRouter key's monthly limit (HTTP 403).
They are set aside in `~/oer-evaluations/failed-key-limit/` and are not part of this record.

## Environment

| Item | Value |
| --- | --- |
| Container | `omeka-s-moduletemplate-omekas-1`, image `erseco/alpine-omeka-s:develop` (`sha256:199ad927d8c8…`) |
| Runtime | PHP 8.4.17, Omeka S 4.3.0-alpha; module mounted at `/var/www/html/volume/modules/OERManager` |
| Catalogue | Local test catalogue, read only: the harness runs `propose`, never `apply` |
| Curriculum | `cur:` model (ADR-0022) |
| LLM endpoint | OpenRouter (`provider = openai`, `base_url = https://openrouter.ai/api/v1`) |
| Code | `main` at `79609aa`. The classifier test added `--classifier` to the harness as an uncommitted change, committed later as `a636145` on `feature/task-068-suggestions` |

### Stored module settings

| Setting | Value |
| --- | --- |
| `oermanager_llm_model` (classification, axes) | `openai/gpt-4o-mini` |
| `oermanager_llm_extraction_model` (distillation) | `openai/gpt-5.6-luna` |
| `oermanager_llm_reasoning_effort` | `low` |
| `oermanager_llm_temperature`, `_max_tokens`, `_content_token_cap` | 0.3, 1024, 6000 |
| `oermanager_llm_vision_enabled` | true |
| `oermanager_llm_decision_enabled`, `_model` | true, `typesafe/jev-1.13` |
| `oermanager_llm_decision_threshold`, `_max_teaches`, `_max_assesses` | 0.6, 4, 3 |
| `oermanager_llm_rerank_model`, `_rerank_reasoning_effort` | empty during the confirmation; `google/gemini-3.7-flash`, `low` from the activation on (ADR-0031), so during the classifier test |

## Data

The full blind set: 54 REA with an eXeLearning package whose declared anchoring resolves on `cur:`
(17 ESO, 25 Primaria, 12 Infantil). Ids:
41433, 41435, 41440, 46062–46146 (even ids), 46150, 46154, 46156, 62201, 62494, 63274, 63288, 63346.

Every run is blind (the harness default since ADR-0029): the cataloguer never sees the declared anchoring.

The classifier test used 13 of them, drawn at random within each stage (seed 1) among the REA up to 40 MB that
had no failed run in the confirmation: 46062, 46064, 46070, 46080, 46090, 46092, 46108, 46118, 46122, 46126,
46150, 46154, 62201 (5 ESO, 6 Primaria, 2 Infantil).

## Runs

| Report | What | Runs (failed) | Cost | Mean latency |
| --- | --- | --- | --- | --- |
| `final-jev` | Stored configuration, no reranker | 162 (0) | $0.69 | 9.7 s |
| `final-rr-gemini-3.7-flash` | `--rerank=google/gemini-3.7-flash --rerank-reasoning=low` | 155 (7) | $2.51 | 18.7 s |
| `final-rr-gpt-5.6-luna` | `--rerank=openai/gpt-5.6-luna --rerank-reasoning=low` | 150 (12) | $1.28 | 22.2 s |
| `activation-smoke` | 1 REA with the stored settings after the activation | 1 (0) | $0.01 | 19.8 s |
| `cls-gpt-5.6-luna` | `--classifier=openai/gpt-5.6-luna --classifier-reasoning=low`, 13 REA × 2 | 25 (1) | $0.41 | 60.3 s |
| `cls-gpt-5.4-nano` | `--classifier=openai/gpt-5.4-nano --classifier-reasoning=low`, 13 REA × 2 | 25 (1) | $0.41 | 24.6 s |

Every failed run is the provider's 120 s timeout. None is the reranker's: it catches its own errors and leaves the
step to Jev, and it answered in all 308 and 300 leaf steps of the two reranker arms.

## Results

Paired bootstrap over REA (TP/FP/FN summed per REA over its runs, 10 000 resamples, seed 1). F1 is micro and strict.

**Full set, against Jev alone:**

| | Jev alone | + gemini-3.7-flash | + gpt-5.6-luna |
| --- | --- | --- | --- |
| Knowledge F1 | 0.285 | 0.335, +0.050 [+0.005, +0.091] | 0.308, +0.035 [−0.009, +0.077] |
| Criteria F1 | 0.311 | 0.396, +0.085 [+0.027, +0.144] | 0.357, +0.048 [−0.004, +0.105] |
| Subject F1 | 0.637 | 0.680, +0.043 [+0.005, +0.077] | 0.660, +0.027 [−0.041, +0.091] |
| Course F1 | 0.660 | 0.661, +0.001 | 0.668, +0.004 |
| Cost per proposal | $0.0043 | $0.0162 | $0.0086 |

The Jev column is over the 53 REA paired with the gemini arm; over the 52 paired with luna it is 0.273, 0.309,
0.633 and 0.664. Each comparison keeps only the REA with at least one successful run in both reports.

**Classifier model, 13 REA, against production (gpt-4o-mini + Jev + gemini):** no alternative improves any
dimension. luna: knowledge +0.023 [−0.043, +0.107], course +0.033 [−0.031, +0.120], subject −0.022. nano: subject
−0.053 [−0.115, 0.000], the rest unchanged. Same cost per proposal (≈ $0.016). With Jev, the course and subject
are derived from the chosen leaves, so the classifier model only narrows the pool.

## Running it again

1. Restore the code and the stored settings above. The API key is the deployment's.
2. `sh scripts/run-final.sh` (about $4.50 and 2.5 hours) or `sh scripts/run-classifier.sh` (about $0.80). The
   classifier test needs a harness with `--classifier` (`a636145` or later).
3. `python3 -I scripts/summarize.py ~/oer-evaluations > runs.csv`
4. `python3 -I scripts/paired-bootstrap.py BASE.json ALT.json...`

Provider latency and model versions behind the OpenRouter names change over time, so a re-run reproduces the
method and should land within the intervals, not on the same digits.
