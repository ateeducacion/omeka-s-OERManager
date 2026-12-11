# ADR-0031: An LLM re-orders Jev's candidates, and the review offers more suggestions

## Estado

**Aceptado (2026-12-11)**, by the owner, after TASK-068. It amends ADR-0021: Jev still scores every candidate,
but the proposal is the head of a reranker's order when one is configured.

## Contexto

ADR-0021 made Jev (`typesafe/jev-1.13`) the selector of knowledge and criteria: every candidate gets P(yes), and
the 4 knowledge items and 3 criteria with the highest P(yes) at or above 0.6 are proposed. P(yes) ranks well
within one REA but is not calibrated, and blind measurements since ADR-0029 put Jev at knowledge F1 ≈ 0.28 and
criteria ≈ 0.31.

TASK-068 compared other models ([record of 2026-12-10](../evaluations/2026-12-10/README.md), 10 REA × 2):
- Replacing Jev with a chat model in the classifier is worse: knowledge F1 0.12–0.19.
- An LLM that re-orders Jev's 20 most likely candidates (`LlmLeafReranker`) improves, but only with reasoning:
  gemini-3.7-flash, gpt-5.6-luna with low effort and claude-sonnet-5.5 improve; luna and haiku without reasoning
  do not.

The two finalists were then measured on the full blind set, 54 REA × 3, against Jev alone, with a paired
bootstrap over REA ([record of 2026-12-11](../evaluations/2026-12-11/README.md)):

| | Jev alone | + gemini-3.7-flash | + gpt-5.6-luna (low) |
| --- | --- | --- | --- |
| Knowledge F1 | 0.285 | 0.335, +0.050 [+0.005, +0.091] | 0.308, +0.035 [−0.009, +0.077] |
| Criteria F1 | 0.311 | 0.396, +0.085 [+0.027, +0.144] | 0.357, +0.048 [−0.004, +0.105] |
| Subject F1 | 0.637 | 0.680, +0.043 [+0.005, +0.077] | 0.660, not significant |
| Course F1 | 0.660 | unchanged | unchanged |
| Cost per proposal | $0.0043 | $0.0162 | $0.0086 |
| Mean latency | 9.7 s | 18.7 s | 22.2 s |

The reranker answered in every leaf step of both arms (308 and 300). The failed runs (7 and 12 of 162, none for
Jev alone) are the provider's 120 s timeout on other calls; the reranker catches its own errors.

A smaller test (13 REA × 2, same record) replaced the model of the classifier's own calls (stage, subject,
course) with gpt-5.6-luna or gpt-5.4-nano, keeping Jev and gemini. Neither improved any dimension, so
`openai/gpt-4o-mini` stays.

## Alternativas consideradas

- **A. Jev alone (ADR-0021).** The cheapest ($0.0043), but worse on knowledge, criteria and subject.
- **B. Jev + gpt-5.6-luna with low reasoning.** Half the cost of gemini. Its gains are in the same direction, but
  no interval excludes zero on the full set.
- **C. Jev + gemini-3.7-flash with low reasoning.** The only option that improves knowledge, criteria and subject
  with intervals that exclude zero. Chosen.
- **D. A chat model instead of Jev.** Worse in the first passes.

## Decisión

1. **Reranker.** With `oermanager_llm_rerank_model` set, an LLM re-orders Jev's 20 most likely candidates of each
   leaf step. The proposal is the head of that order, capped as in ADR-0021 (4 knowledge, 3 criteria); it may
   include candidates below Jev's 0.6 threshold. Jev still scores every candidate, and the course and the criteria
   course filter still come from Jev's anchors (P(yes) ≥ 0.6).
2. **Instance configuration.** `oermanager_llm_rerank_model = google/gemini-3.7-flash` and
   `oermanager_llm_rerank_reasoning_effort = low`, set by the owner on 2026-12-11. The code default stays empty
   (no reranker), so other deployments opt in.
3. **Failure.** A reranker error or an unreadable answer leaves that step to Jev, as before. The error is kept
   in the classifier's trace (`rerank_error`), and the evaluation set warns when the reranker failed in any step,
   so a run is never measured under the wrong name.
4. **More suggestions in the review (option 2).** Besides the marked proposal, each leaf tree of the review
   offers up to 10 more candidates. They come in the reranker's order and then Jev's, without the ones already
   proposed. They are shown from most to least likely, without probabilities, in a closed «Más sugerencias de la
   IA (N)» list. Ticking one is the same as ticking it in the tree. They travel with the response of «Proponer
   con IA» and with batch proposals (`StoredProposal`, optional `suggestions`, sanitised on decoding). A declared
   anchoring (ADR-0029) has none.
5. **No change to the review flow.** Suggestions and the reranked head are proposals: untrusted data, resolved
   against the real curriculum, written only after the curator confirms.

## Consecuencias

- Knowledge F1 +0.05, criteria +0.085 and subject +0.04 on the blind set, for about $0.012 more per proposal:
  about $49 instead of $13 for 3 000 REA. The OpenRouter key's monthly limit must cover the batch.
- Proposals take about 19 s instead of 10 s. Batch proposals run in the background, so curators do not wait.
- The production client caps the reranker's answer at 4 096 tokens (the evaluation set used 8 192); gemini used
  at most about 550 per call.
- gemini-3.7-flash requires reasoning; `OpenAiCompatibleClient` already retries a model that refuses reasoning
  off with low effort.
- The course is unchanged: with Jev it follows the leaves. Better exact course is left to the leaf selection,
  not to the classifier model.
- The measurements share their REA with the configuration choices of ADR-0021, so the gains may be a little
  optimistic for new packages.

## Fuentes

- TASK-068 in [backlog](../backlog.md); [record of 2026-12-11](../evaluations/2026-12-11/README.md) with its
  `paired-bootstrap.txt`; the [record of 2026-12-10](../evaluations/2026-12-10/README.md) (first passes).
- ADR-0021 (Jev), ADR-0008 (configurable connection), ADR-0012 (shared inference profile), ADR-0029 (declared
  anchoring, blind evaluation).
- Code: `LlmLeafReranker`, `JevLeafSelector` (`suggested`, `rerank_error`), `StoredProposal` (`suggestions`),
  `asset/js/core/aiSuggestions.js`, `asset/js/ui/alignmentEditor.js`.

---

*Append-only record: ADRs are not deleted or rewritten. To change a decision, create a new ADR and mark this
one «Reemplazado por ADR-NNNN».*
