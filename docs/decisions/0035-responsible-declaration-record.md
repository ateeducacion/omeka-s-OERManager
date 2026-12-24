# ADR-0035: How the acceptance of the responsible declaration is recorded

## Estado

**Aceptado (2026-12-22)**, by the owner. TASK-088. Its content follows ADR-0027 addendum 1 §4.

## Contexto

«Proponer» asks the proposer to accept a responsible declaration, and the acceptance must be kept. NFR-002
forbids own tables. The annotation of `curation:status` (ADR-0002) is replaced at the next transition, so an
acceptance written there would be lost when the REA is published. The text is provisional and will change, so
«accepted» means nothing without knowing which text.

## Decisión

1. **Each proposal appends a private `dcterms:provenance` value** with the version and the whole accepted text.
   Its private annotation says who (`dcterms:contributor`) and when (`dcterms:modified`, the same stamp as the
   status), with the marker `OERManager/responsible-declaration/1` in `dcterms:provenance`. It is never cleared.
   The curation history and undo read only their own marker (ADR-0015), so they ignore it.
2. **The form sends the version the person read and the server accepts only the current one.** A page opened
   before a change of text cannot accept the new one.
3. **The text lives in the code** (`ResponsibleDeclaration`), shown and recorded in Spanish, never translated.
   Changing it means changing its version in the same commit.
4. **Only people declare.** «Proponer» on the item page and in the wizard require it, for curators too. The
   lot import (TASK-072) proposes without one and records none. «Reabrir» and «Despublicar» do not ask for it.

## Consecuencias

- A REA proposed three times keeps three acceptances.
- REA proposed before this change have none; nothing is written on them.
- Who answers for the resources loaded by lot is still open and belongs to TASK-072.
- The text has no legal validation yet (T-612 of `memoria-rea-ate`, D13 and D14).

## Nota (2026-12-24)

ADR-0040 replaces §3 and the way the version of §2 is set: the text is a setting.

---

*Append-only record: ADRs are not deleted or rewritten. To change a decision, create a new ADR and mark this
one «Reemplazado por ADR-NNNN».*
