# ADR-0046: Two queues for the curator, and the resource first in the drawer

## Estado

**Aceptado (2026-12-26)**, by the owner. TASK-106. Asked for by the owner after the evaluation of the system (proposals O5, O6 and
O12). Changes the single queue of ADR-0023 §3 in the menu, and point 4 of ADR-0042 («a curator keeps the drawer as it
was»).

## Contexto

«Cola (N)» added up two different things: proposals, with somebody waiting for an answer, and public REA that never went
through the flow, with nobody waiting. With a large import the second hides the first. The drawer opened on
«Currículo», so a curator judged the anchoring of a resource before seeing it.

## Alternativas consideradas

- **A) One queue with the proposals on top.** The number in the menu still says nothing.
- **B) Two entries, each with its filter and its count.** One more line in the menu.
- **C) A preview above the tabs.** It takes the height the anchoring needs, in a panel that is already narrow.

## Decisión

**Option B, and the same tab order for everybody.**

1. «Propuestas pendientes (N)» opens `status=proposed` and «Públicos sin publicar (N)» opens `status=out_of_flow`, both
   oldest first. The filter «En cola» (`status=queue`) stays, with both.
2. A workflow action says which queue the REA left and which it entered, because a public proposal that is rejected
   moves from one to the other.
3. The row of a proposal says who sent it, when and how many days ago. It reads the annotation of `curation:status`
   (ADR-0002), so it also works for older proposals.
4. Whoever may publish is told of REA with the same title or file name. It is a warning and never blocks.
5. The drawer starts with «Recurso» for everybody. The browser still remembers the last tab used.

## Consecuencias

- `leftQueue` and `enteredQueue` in the answer of a workflow action are the name of a queue or null, not booleans.
- Opening the drawer of a REA that may be published costs two more searches.

---

*Append-only record: ADRs are not deleted or rewritten. To change a decision, create a new ADR and mark this
one «Reemplazado por ADR-NNNN».*
