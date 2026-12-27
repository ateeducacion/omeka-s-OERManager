# ADR-0048: Themes, course and subject in batch, without breaking an anchoring

## Estado

**Aceptado (2026-12-27)**, by the owner. Proposed on 2026-12-26. TASK-108. The owner asked for the pending proposals of the evaluation of the system on
2026-12-26 (O15); the rules below were accepted as written.

## Contexto

The batch assigned licence, authorship, publisher, rights holder and type. Themes, course and subject were left out
because the re-cataloguer writes them, with its own event and its own undo. They also depend on each other: a subject of
the curriculum belongs to one course, and knowledge and criteria belong to one subject. A batch that filled only the
empty field of a REA could leave «Música · 1º ESO» under 3º ESO.

## Alternativas consideradas

- **Let GovernanceService write links.** Two services would write the same properties, each with its own rules.
- **One batch with every field, and two events per REA.** The undo reads the last event of each REA; with two it would
  have to undo one, read again and undo the other, and could stop halfway.
- **A curricular batch of its own, written by `RecatalogService` (chosen).**

## Decisión

1. Themes, course and subject go in a batch **without the other fields**. The form and the server refuse the mixture.
2. **Course and subject are one field**: a subject needs its course, and it must belong to it. The course may go alone.
3. «Rellenar solo vacíos» writes course and subject only in a REA with **no anchoring at all**: no course, subject,
   knowledge or criteria.
4. «Sustituir» **never separates a course from what depends on it**. It leaves alone a REA with knowledge or criteria
   and, when the batch brings no subject, one with a subject. The preview says how many.
5. A discarded REA is not touched, as in the re-cataloguer. It appears in the result as failed, with its reason.
6. The event carries the identifier of the batch, as the governance ones do, and «Deshacer lote» restores each REA.
   A REA changed after the batch is not touched.

## Consecuencias

- Knowledge and criteria are still chosen one REA at a time.
- Changing the course of a REA that already has knowledge needs the editor of the panel.
- The batch does not discard a stored AI proposal: the panel already says that the REA changed since.

---

*Append-only record: ADRs are not deleted or rewritten. To change a decision, create a new ADR and mark this
one «Reemplazado por ADR-NNNN».*
