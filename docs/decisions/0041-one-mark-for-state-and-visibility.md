# ADR-0041: One mark for state and visibility, and one REA seal

## Estado

**Aceptado (2026-12-24)**, by the owner, who chose options 1A and 2A of a visual proposal. TASK-098. Changes the default
columns of ADR-0013 and the shape of two badges; the rules of ADR-0014 stay.

## Contexto

ADR-0026 makes the visibility follow the state: «Publicado» is public and every other state is private. The table still
showed both, «Publicado» and «Público», in two places. The column took room and helped only when the two disagreed, and
the table did not point that case out. The seal was a rosette in the lists, a rosette with a text in the drawer's header
and plain text in its governance tab.

## Decisión

1. **The badge of the state also says the visibility**, on every surface: master view, «Mis propuestas», drawer and item
   page (`WorkflowStatus::pageBadge()`). «Publicado» carries an eye. «Borrador» is shown too, as a plain word.
2. **When they disagree there is a warning**, the only filled badges: «Público sin publicar» (before, «Publicado fuera
   del flujo», now renamed everywhere) and «Publicado, pero privado».
3. **`oerIsPublic` is not a default column any more**, and «Mis propuestas» has no visibility column. It stays registered:
   a user can add it, and whoever saved their own columns keeps it.
4. **The visibility filter is only in the advanced search.** The quick bar carries it, and its chip removes it.
5. **The seal is «REA» in a box with a dashed edge**, painted by one partial on every surface, now also in «Mis
   propuestas» and on the item page. The «IA» mark takes a solid edge, so that they do not look alike.

## Consecuencias

- The filter value `out_of_flow` and the integrity code `published_out_of_flow` do not change: saved links keep working.
- The stored seal, «Recurso educativo abierto», does not change: it is data, and the facet of the public site.

---

*Append-only record: ADRs are not deleted or rewritten. To change a decision, create a new ADR and mark this
one «Reemplazado por ADR-NNNN».*
