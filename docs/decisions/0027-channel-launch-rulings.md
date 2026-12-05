# ADR-0027: Channel launch rulings (Q1 to Q4)

## Estado

**Aceptado (2026-12-05)**, by the owner, answering the four questions the channel launch meeting of
2026-11-30 left open ([note](../superpowers/specs/2026-11-30-channel-launch-meeting-requests.md),
[open questions](../open-questions.md)). It replaces no ADR. Q2 leaves one study open: authorship and
licensor (see Q2).

## Contexto

The meeting turned the REA site into the channel of all the Consejería's educational resources, open or
not, and asked for changes that TASK-081 to TASK-089 carry. Four questions blocked them: whether the subject
grouping and the thematic axes are one vocabulary (Q1), how the REA seal is set (Q2), whether «REA» stays as
the internal name (Q3) and how accessibility is treated (Q4). Each option was presented with its consequences
and a recommendation; the owner chose.

## Decisión

### Q1. Two vocabularies; the curricular subject stays as it is

The owner's words: «Dos vocabularios. Los ejes siguen siendo temáticos (p. ej. «Patrimonio de Canarias»),
2–3 por REA; el concepto que hemos llamado "agrupación de materias" es precisamente ese vocabulario
"Temática". El campo materia es disciplinar y se deriva del currículo, se sigue manteniendo tal y como está.
TASK-086 sigue en la 1.0; TASK-087 queda para después de la 1.0. Lo que cambia es cómo se muestra en el
tema».

1. **Temática** is the thematic axes vocabulary (`dcterms:relation`, ADR-0004) that the content team
   redefines, with two or three axes per REA (TASK-086). The «stable grouping» the meeting asked for is this
   vocabulary, not a new one.
2. **Materia** is disciplinary and comes from the curriculum (`schema:about`, the derived
   `lrmi:educationalAlignment` of TASK-076). It does not change.
3. **How they are shown** («Área / materia / ámbito», «Temática») belongs to the theme
   (`omeka-s-theme-rea-ate`), not to this module.
4. **TASK-086 stays in 1.0. TASK-087 moves to after 1.0.**

### Q2. The REA seal is derived from the licence and the authorship; BY-NC carries no seal

1. A resource carries the REA seal when both hold:
   - its licence is CC0 or public domain, CC BY or CC BY-SA;
   - it has an author.

   It is computed, never set by hand, so it cannot contradict the licence and needs no audit of its own.
2. CC BY-NC, BY-NC-SA, BY-ND, BY-NC-ND and licences that only allow publication (even all rights reserved)
   are admitted in the channel without the seal.
3. **Open study, before TASK-085's code:** the owner asked to «estudiar un poco mejor la normativa en cuanto
   a autoría y licenciante». Two things are unsettled:
   - which field must carry the author for the seal (`dcterms:creator` today);
   - how the licensor (`dcterms:rightsHolder`, often the Consejería for work made by its staff) relates to
     authorship under Spanish intellectual property law and the CC licences.

   The result is recorded as an addendum to this ADR.

### Q3. «REA» stays as the internal name; only the labels change

Roles (`rea_proponente`, `rea_curador`), the REA site, the settings, the code and «REA gobernado» (ADR-0023,
ADR-0026) keep their names. TASK-089 changes only what people read: menu entries, page titles, buttons and
role labels («Añadir recurso», «Proponente de recursos» or the words the content team settles). No role,
site or setting is migrated.

### Q4. Accessibility is a warning, not a rejection reason

The curator can point out an accessibility problem and it stays recorded, but it never blocks publication.
It fits the meeting's rule that the curator validates technical matters only, and it does not slow the import
of about 3 000 REA. The list of rejection reasons (TASK-083) does not include it. How the warning is recorded
is TASK-083's design.

## Consecuencias

- **TASK-083** loses its owner dependency and waits only for the content team's list of technical reasons;
  accessibility is a warning.
- **TASK-085** is defined: a seal computed from licence and author. It waits for the authorship and licensor
  study.
- **TASK-086** loses its owner dependency and waits only for the axes vocabulary.
- **TASK-087** leaves 1.0. Its scope narrows to how the theme shows Materia and Temática.
- **TASK-089** is defined: labels only, internal names unchanged.

---

*Append-only record: ADRs are not deleted or rewritten. To change a decision, create a new ADR and mark this
one «Reemplazado por ADR-NNNN».*
