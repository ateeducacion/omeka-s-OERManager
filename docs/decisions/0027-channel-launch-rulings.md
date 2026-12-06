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

## Addendum 1 (2026-12-06, accepted by the owner): authorship and licensor for the seal

This addendum closes the study that Q2 left open. The analysis is in the
[authorship and licensor study](../superpowers/specs/2026-12-05-rea-seal-authorship-study.md). The owner
accepted recommendations R1 to R4 and extended R4.

1. **The seal checks three conditions, all derived:**
   - the licence is CC0 or public domain, CC BY or CC BY-SA;
   - there is at least one `dcterms:creator`;
   - there is a `dcterms:rightsHolder`, which is the licensor.

   A licence is only valid if the rights holder granted it (art. 17 TRLPI). Requiring the licensor turns that
   rule into a visible condition. Requiring an author is the catalogue's own rule, not a legal requirement:
   the law allows anonymous works (art. 6.2 TRLPI). The rule rests on the moral right of paternity
   (art. 14.3 TRLPI).
2. **`dcterms:creator` names the natural persons who made the resource** (art. 5 TRLPI). For an art. 8
   collective work it may name the body that publishes it. A pseudonym is accepted.
3. **`dcterms:rightsHolder` is the Consejería only when a title supports it.** The title can be:
   - an art. 8 collective work;
   - a written transfer;
   - a commission contract that transfers enough;
   - the rules of the programme the resource was made in.

   Without such a title, the rights holder is the author. `oermanager_default_rights_holder` stays a
   suggestion that someone confirms, and it is never written silently.
4. **The responsible declaration (TASK-088) states:**
   - that the proposer is the author, or holds the rights or an authorisation to license;
   - who the licensor is;
   - the chosen licence;
   - how the authors are to be credited;
   - **that the proposer is responsible for the resource's content: that it is correct, educationally
     suitable, and so on.**

   The last point is the owner's addition. It matches the meeting's rule: content is the proposer's
   responsibility, and ATE validates the technical side. The declaration's wording is still the content
   team's.
5. **Still open:** a question for the legal services (R5 of the study). Can the Consejería license the
   resources that teachers who are civil servants make in the course of their duties, and under what title?
   Until they answer, R3's prudent default applies. Data protection for the author's name (R6) is not
   decided here.

Consequences:

- **TASK-085** is unblocked. Its seal now has three conditions.
- **TASK-088** gains the content-responsibility clause and still waits for the content team's text.

---

*Append-only record: ADRs are not deleted or rewritten. To change a decision, create a new ADR and mark this
one «Reemplazado por ADR-NNNN».*
