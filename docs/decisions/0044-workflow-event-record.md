# ADR-0044: Each workflow transition leaves its own record

## Estado

**Aceptado (2026-12-26)**, by the owner. TASK-103. Asked for by the owner after the evaluation of the system (proposals O1 and O14).

## Contexto

The history showed only metadata changes. The annotation of `curation:status` says who and when (ADR-0002), but the next
transition replaces it, and proposing again clears `curation:note`. So a REA rejected and proposed again reached the
curator as a new one, and nobody could tell later who rejected it or why. NFR-002 forbids own tables.

## Alternativas consideradas

- **Never clear `curation:note`.** The proposer would keep seeing a reason that no longer applies, and it has no order.
- **A new `op` of the curation event (ADR-0015).** Undo and the batch undo read those events: a transition would become
  the last one and block undoing the re-cataloguing under it.
- **An own marker in `dcterms:provenance` (chosen)**, as the responsible declaration does (ADR-0035).

## Decisión

1. **Each transition appends a private `dcterms:provenance` value**, never cleared: propose, withdraw, reject, discard,
   reopen, publish and unpublish. The value is a readable summary. Its private annotation carries who, when, the marker
   `OERManager/workflow-event/1` and, in `dcterms:replaces`, the action, the previous and next status and the detail.
2. **The detail is the curator's reason or the proposer's reply.** The reply is optional, up to 200 characters, and is
   offered only when proposing again after a rejection: in the wizard, the drawer and the item page.
3. **The history tab shows both kinds of record in one list**, and the drawer of a proposed REA says when it was last
   given back, why, and what the proposer answered.
4. **Undo ignores these records.** A transition is reverted with another transition.
5. **Nobody writes these records by hand.** `StatusGuard` compares them before and after each save, as it does with the
   status: outside a transition only `global_admin` may add, change, reorder or remove one, whatever the
   class of the item. The responsible declarations (ADR-0035) are covered too. Other provenance stays free.
6. **The wizard warns, without blocking,** when a rejected REA goes back as it came.

## Consecuencias

- A REA gains one value per transition.
- Transitions before this change are not recorded; nothing is made up for them.
- Everyone who reads the history, the REA's owner included, sees the name of who decided.
- The records are the base for measuring waiting times and reasons.

---

*Append-only record: ADRs are not deleted or rewritten. To change a decision, create a new ADR and mark this
one «Reemplazado por ADR-NNNN».*
