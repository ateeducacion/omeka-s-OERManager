# Evaluation runs of 2026-12-10: eXeLearning cataloguer and model comparison

Reproducibility record of the AI-cataloguer experiments of TASK-053/054/055 (ADR-0029) and TASK-068. It holds:
- what was run;
- on which code, settings and data;
- how to run it again;
- what each run measured and cost.

Results and conclusions are discussed in the
[elpx cataloguer spec §7](../../superpowers/specs/2026-12-10-elpx-cataloguer-design.md) and in TASK-068 of the
[backlog](../../backlog.md).

## Contents

| File | What it is |
| --- | --- |
| `runs.csv` | One row per report: config, precision, recall, F1 and TP/FP/FN per dimension, hits, latency, tokens, cost, and calls and cost per resolved model |
| `recall-at-k.txt` | TASK-068: recall@3/4/6/10 of the declared leaves in each run's ranking |
| `openrouter-prices.csv` | OpenRouter list prices of the models used, fetched on 2026-12-10 at 12:17 |
| `sha256sums.txt` | Checksums of the 33 raw files and of their archive |
| `scripts/run-elpx.sh` | The 5 commands of the full-set runs |
| `scripts/run-task068.sh` | The 4 batches of the 10-REA comparison |
| `scripts/fair-baseline-extractor.patch` | The temporary extractor change of the fair baseline; never committed to `src/` |
| `scripts/recall-at-k.php` | Rebuilds `recall-at-k.txt` from the raw reports |
| `scripts/summarize.py` | Rebuilds `runs.csv` from the raw reports |
| `scripts/openrouter-prices.py` | Lists OpenRouter prices from `GET /api/v1/models` |

## Raw reports

The 16 JSON reports and their 16 console logs (26.7 MB) are not in this repository:
- the repository is public;
- the reports name catalogue items (ids, titles, package file names).

They are kept by the owner:
- in `~/oer-evaluations/2026-12-10-*`;
- archived as `~/oer-evaluations/2026-12-10-raw-reports.tar.xz` (413 KB).

`sha256sums.txt` identifies every file. Each report holds, for every REA and run:
- the proposal and the ground truth;
- the candidates shown and chosen at each leaf step, with Jev's P(yes);
- the reranker's order;
- timings, token usage, and cost per model as OpenRouter charged it.

## Environment

| Item | Value |
| --- | --- |
| Container | `omeka-s-moduletemplate-omekas-1`, image `erseco/alpine-omeka-s:develop` (`sha256:199ad927d8c8…`) |
| Runtime | PHP 8.4.17, Omeka S 4.3.0-alpha; module mounted at `/var/www/html/volume/modules/OERManager` |
| Catalogue | Local test catalogue, read only: the harness runs `propose`, never `apply` |
| Curriculum | `cur:` model (ADR-0022): item set 46259, site 13, framework «LOMLOE» |
| LLM endpoint | OpenRouter (`provider = openai`, `base_url = https://openrouter.ai/api/v1`) |

### Stored module settings during the runs

The reports record these values in their `config`. The API key is omitted.

| Setting | Value |
| --- | --- |
| `oermanager_llm_model` (classification, axes) | `openai/gpt-4o-mini` |
| `oermanager_llm_extraction_model` (distillation) | `openai/gpt-5.4-nano` |
| `oermanager_llm_temperature` | 0.3 |
| `oermanager_llm_max_tokens` | 1024 |
| `oermanager_llm_content_token_cap` | 6000 |
| `oermanager_llm_vision_enabled`, `oermanager_llm_vision_max_images` | true, 4 |
| `oermanager_llm_vision_max_pdf_bytes` | 33554432 |
| `oermanager_llm_decision_enabled` | true |
| `oermanager_llm_decision_model` | `typesafe/jev-1.13` (resolved by OpenRouter as `typesafe/jev-1.13-20260917`) |
| `oermanager_llm_decision_threshold` | 0.6 |
| `oermanager_llm_decision_max_teaches`, `oermanager_llm_decision_max_assesses` | 4, 3 |
| Reasoning (`oermanager_llm_reasoning_effort`) | did not exist yet; OpenRouter received `reasoning: {effort: none}` |

On 2026-12-11 the instance had a different extraction model (`openai/gpt-5.6-luna`) and reasoning set to `low`.
Restore the values above before re-running.

## Data

- **Full set: 54 REA.** Every REA whose eXeLearning package declares its anchoring in a `lomloe` iDevice, resolved against
  the curriculum. The truth is the declaration. Ids:
  41433, 41435, 41440, 46062, 46064, 46066, 46068, 46070, 46072, 46074, 46076, 46078, 46080, 46082, 46084, 46086,
  46088, 46090, 46092, 46094, 46096, 46098, 46100, 46102, 46104, 46106, 46108, 46110, 46112, 46114, 46116, 46118,
  46120, 46122, 46124, 46126, 46128, 46130, 46132, 46134, 46136, 46138, 46140, 46142, 46144, 46146, 46150, 46154,
  46156, 62201, 62494, 63274, 63288, 63346.
  `2026-12-10-eval-truth.json` (`--no-llm`, free) lists them with their resolved truth.
- **TASK-068 sample: 10 REA.** The owner asked for 10 REA × 2 runs to reduce cost:
  41433, 46076, 46094, 41435, 46100, 46110, 46128, 46150, 41440, 46134.
- **Blind by default.** The truth is the declaration, so blind runs (spec R3) remove the declared shortcut and its text piece.
  `--guided` checks the production path end to end and is not a measure of the model.

## Runs

The `commit` in each report is the `HEAD` at run time. Everything listed is in `main`.

| Report | Command | Code |
| --- | --- | --- |
| `eval-truth` | `run-elpx.sh truth` | 9271aea |
| `eval-baseline` | `run-elpx.sh baseline` | 9271aea; its `src/` equals `main` before #118 (92c9d3c) |
| `eval-054` | `run-elpx.sh after-054` | 8d57270 |
| `eval-fair` | `run-elpx.sh fair` | 8d57270, with only `ContentExtractor.php` replaced by 92c9d3c's plus `fair-baseline-extractor.patch` |
| `eval-guided` | `run-elpx.sh guided` | 8d57270 |
| `cmp-current`, `cmp-gpt-4o-mini`, `cmp-haiku-5.5`, `cmp-gpt-5.6-luna`, `cmp-gemini-3.7-flash` | `run-task068.sh pass1` | recorded 58152cf; see the caveat |
| `cmp-rr-gpt-4o-mini`, `cmp-rr-haiku-5.5`, `cmp-rr-gpt-5.6-luna` | `run-task068.sh pass2` | recorded 58152cf; see the caveat |
| `cmp-rr-sonnet-5.5`, `cmp-rr-gemini-3.7-flash` | `run-task068.sh pass2-reasoning` | recorded 58152cf; see the caveat |
| `cmp-rrr-haiku-5.5`, `cmp-rrr-gpt-5.6-luna` | `run-task068.sh pass3` | cff154f |

**Caveat, TASK-068 passes 1 and 2:**
- They ran on uncommitted working-tree code on top of 58152cf: the harness options `--model`, `--rerank` and
  `--rerank-reasoning`, and `LlmLeafReranker`.
- That code was committed as cff154f after the runs, so cff154f is the closest committed code.
- Re-run TASK-068 at cff154f. Later code (e5b253b, `main`) retries a model that refuses reasoning off. There,
  `cmp-gemini-3.7-flash` would run instead of failing its 20 runs with HTTP 400 «Reasoning is mandatory».

## Results

All F1 values are micro. Cost is the cost per proposal, as charged by OpenRouter.

### Full set, 54 REA

| Report | Runs | Knowledge F1 | Criteria F1 | Leaves hit | Course exact | Cost per proposal | Total |
| --- | --- | --- | --- | --- | --- | --- | --- |
| eval-baseline | 162 | 0.389 | 0.381 | 358/762 | 52/162 | $0.0049 | $0.79 |
| eval-fair | 162 | 0.274 | 0.277 | 258/762 | 54/162 | $0.0050 | $0.80 |
| eval-054 | 162 | 0.261 | 0.268 | 246/762 | 51/162 | $0.0048 | $0.77 |
| eval-guided | 54 | 1.000 | 1.000 | 254/254 | 54/54 | $0.0029 | $0.15 |

`eval-baseline` is **not a valid baseline**. Before ADR-0029, the extractor kept the lomloe table's text, and that
text carries every declared code: 257/257 in 55 of the 56 packages. `eval-fair` is the valid baseline.

### TASK-068, 10 REA × 2, blind

| Report | Configuration | Knowledge F1 | Criteria F1 | Cost per proposal | Total |
| --- | --- | --- | --- | --- | --- |
| cmp-current | Jev alone (production) | 0.275 | 0.364 | $0.0046 | $0.09 |
| cmp-gpt-4o-mini | `--model` swap | 0.153 | 0.160 | $0.0048 | $0.10 |
| cmp-haiku-5.5 | `--model` swap | 0.116 | 0.094 | $0.0063 | $0.13 |
| cmp-gpt-5.6-luna | `--model` swap | 0.185 | 0.163 | $0.0077 | $0.15 |
| cmp-gemini-3.7-flash | `--model` swap: 20/20 failed (HTTP 400) | – | – | – | $0 |
| cmp-rr-gpt-4o-mini | Jev + reranker | 0.232 | 0.311 | $0.0062 | $0.12 |
| cmp-rr-haiku-5.5 | Jev + reranker | 0.232 | 0.311 | $0.0068 | $0.14 |
| cmp-rr-gpt-5.6-luna | Jev + reranker | 0.261 | 0.270 | $0.0077 | $0.15 |
| cmp-rr-sonnet-5.5 | Jev + reranker, reasoning low | 0.362 | 0.404 | $0.0548 | $1.10 |
| cmp-rr-gemini-3.7-flash | Jev + reranker, reasoning low | 0.377 | 0.447 | $0.0160 | $0.32 |
| cmp-rrr-haiku-5.5 | Jev + reranker, reasoning low | 0.290 | 0.289 | $0.0077 | $0.15 |
| cmp-rrr-gpt-5.6-luna | Jev + reranker, reasoning low | 0.362 | 0.400 | $0.0088 | $0.18 |

The 12 TASK-068 reports add up to $2.63. The backlog's $2.71 also counts calls that are in no report, such as
checks of the models before the runs. The full-set runs add up to $2.52. The identical scores of `cmp-rr-gpt-4o-mini` and `cmp-rr-haiku-5.5` were checked and are
a coincidence: the two rerankers produced different lists in all 40 leaf steps, with the same totals (16 TP knowledge,
14 TP criteria).

## Re-running

1. Check out the code of the run (table above) and restore the stored settings above.
2. Run the matching script from the repository root, for example
   `docs/evaluations/2026-12-10/scripts/run-task068.sh pass3 ~/oer-evaluations`.
   Each script states its cost and copies its report out of the container.
3. Rebuild the tables:
   - `python3 -I scripts/summarize.py RAW_DIR > runs.csv`
   - `php scripts/recall-at-k.php RAW_DIR/2026-12-10-cmp-*.json`

**Limits of reproducibility:**
- The models sample at temperature 0.3, so a re-run reproduces the distribution, not the same proposals.
  Compare means: one run of a REA has hit 3/3 and 0/3 in consecutive runs.
- OpenRouter names such as `openai/gpt-5.6-luna` may later point to another snapshot. The reports keep the resolved
  name of every call (`summary.cost.by_model`).
- Prices change. Costs here are the amounts charged on 2026-12-10.
