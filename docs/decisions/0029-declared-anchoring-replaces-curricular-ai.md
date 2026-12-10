# ADR-0029: The anchoring an eXeLearning package declares replaces the curricular AI step

## Estado

**Aceptado (2026-12-10)**, by the owner, for TASK-055. It revises the owner's decision (1) of 2026-10-06
recorded in TASK-055 («the declared alignment guides the model; it is not proposed as-is»). ADR-0007 stands:
the AI and the package propose, the curator confirms.

## Contexto

eXeLearning's `lomloe` iDevice records the curricular anchoring the authors chose: stage, course, subject, and
each basic knowledge and criterion with its code and statement. TASK-057 reads it and TASK-064 resolves it
exactly against the catalogue's `cur:` curriculum. On the 52-package evaluation set this resolves:

| Dimension | Resolved |
| --- | --- |
| Courses | 11/11 |
| Subjects | 25/25 |
| Knowledge | 129/129 |
| Criteria | 55/55 |

The wizard already offers it (TASK-080). The AI cataloguer ignored it. In the analysis of 2026-10-06 the model
got the course wrong in 4 of 4 packages and proposed 0 of 19 declared leaves, even with the stage quoted in the
text. The owner observed that the iDevice «puede darte el anclaje exacto sin hacer llamadas a llm».

## Alternativas consideradas

- **Use it as the curricular proposal, without the model.** Recommended and chosen.
- **Let it guide the model.** The declared courses and subjects bound the model's steps, and the declared
  leaves reach it as context; the curator is warned when the model diverges. This was the decision of
  2026-10-06, and it was confirmed earlier on 2026-12-10 before the owner's remark.

For partial resolution, the alternatives were:
- **Propose what resolved and list the rest for the curator.** Chosen.
- **Complete the rest with the model.**

## Decisión

1. When a package declares its anchoring in a `lomloe` iDevice (or `curriculo_lomloe`, the same format) and it
   resolves in the curriculum, the AI cataloguer's curricular proposal is that anchoring:
   - course, course subject, basic knowledge and criteria;
   - no specific competences (decision of 2026-10-06);
   - the curricular model is not called.
2. **Partial resolution:** what resolved is proposed and the codes that did not are listed in the review for
   the curator.
3. **Nothing resolves:** the model path runs as before, with the declaration in the extracted text as the
   authors' data.
4. **Thematic axes still come from the model:** packages do not declare them.
5. **The curator still confirms everything.** The review says that the curricular part came from the package
   and not from the AI.

## Consecuencias

- Declared packages get an exact curricular proposal at no token cost for that step.
- The evaluation set, whose truth is the declaration, must measure the model blind (spec R3). Otherwise it
  would score the package against itself.
- The divergence warning planned for TASK-055 is dropped: there is no model proposal to compare with.
- A wrong declaration by the authors reaches the curator as a proposal, and it is visibly marked as the
  package's. The curator decides, as with any proposal.

## Fuentes

- [Spec](../superpowers/specs/2026-12-10-elpx-cataloguer-design.md) and
  [analysis](../superpowers/specs/2026-10-06-ai-cataloguer-elpx-analysis.md).
- TASK-055, TASK-057 and TASK-080 in the [backlog](../backlog.md); ADR-0007 and ADR-0022.
- The owner's choices in the conversation of 2026-12-10.

---

*Append-only record: ADRs are not deleted or rewritten. To change a decision, create a new ADR and mark this
one «Reemplazado por ADR-NNNN».*
