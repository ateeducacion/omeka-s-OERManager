# ADR-0036: Each thematic axis declares the subjects it groups

## Estado

**Propuesto (2026-12-22)**, pending the owner's acceptance. TASK-086.

## Contexto

When a REA is anchored to a subject, the wizard and the re-cataloguer should suggest its axis (Biología →
«Ciencias de la naturaleza»). The map has to live somewhere: NFR-002 forbids own tables, a map by name breaks
with the first change of title, and the curriculum items are read-only for this module.

## Decisión

1. **The map is a link on the axis:** `skos:relatedMatch` from the axis (`schema:DefinedTerm`) to each
   `cur:Materia` it groups. Whoever maintains the axes edits it in Omeka's own form.
2. **The module only reads it** and compares by id: `schema:about` of the REA (`cur:MateriaCurso`) →
   `cur:materia` → the axes of the configured set that link to it.
3. **It is a suggestion.** Nothing is ever ticked or written by itself. A subject with two axes shows both, and
   with three axes chosen nothing is suggested.
4. **No new route:** `search-terms` with `browse`, the axes dimension and `about` answers the suggested axes.

## Alternativas descartadas

- A setting with a JSON map: hidden from the content team, and lost when the axes set changes.
- A link from the subject to the axis: it would write on the curriculum.

## Consecuencias

- An axes set without these links suggests nothing; the rest works as before.
- A new curriculum that creates new `cur:Materia` items instead of updating them needs its links again.
- Transversal axes («Medio ambiente y sostenibilidad») group no subject and are never suggested.

---

*Append-only record: ADRs are not deleted or rewritten. To change a decision, create a new ADR and mark this
one «Reemplazado por ADR-NNNN».*
