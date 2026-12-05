# Channel launch meeting (2026-11-30): requests for OERManager

Source: the Servicios Web meeting of 2026-11-30 that set the launch strategy of the
educational-resources channel (recording transcript held by the owner). This note keeps
only what touches OERManager. The theme's share is in the `omeka-s-theme-rea-ate`
decision log; the rest (curriculum, vocabularies, migration, WordPress, user management)
is pending analysis in `memoria-rea-ate`.

These are **requests, not decisions**. Several contradict accepted ADRs and requirements.
Every task opened from this note (TASK-081 to TASK-089) starts with a gate: read the ADRs
and requirements it lists, record any conflict, and get the owner's decision (a new ADR
or an addendum) before writing code.

## What the meeting asked

1. **One channel for all educational resources, open or not.** The REA site becomes the
   channel of the Consejería's educational resources; the open ones carry a REA seal.
   Resources with a licence that only allows publication (even all rights reserved) are
   admitted.
2. **What makes a resource a REA:** a licence that allows redistribution and modification:
   public domain / CC0, CC BY, CC BY-SA. BY requires authorship. Whether BY-NC counts was
   left open. Whether the seal is set by hand or derived from the licence was left open.
3. **The curator validates only technical matters.** Reject when the licence does not
   allow publication, the resource does not display or work, links or files are broken,
   there are visible typos (debated), the resource is not the Consejería's, or there is
   nothing downloadable. Do **not** reject for incomplete metadata, incomplete curricular
   anchoring or content errors. Minimum required: licence and thematic axis.
4. **The proposer signs a responsible declaration** (rights, licence, content) before
   proposing; the content team writes it.
5. **The wizard takes files only.** Remove the link option: the resource must live in the
   mediateca. Suggest the resource type from the file extension; the user accepts or
   changes it. The required fields are to be reviewed by the content team.
6. **Thematic axes are redefined** by the content team: fewer, each with a name and a
   definition (for example, everything Canarian under one «Patrimonio de Canarias»).
   A REA carries two or three axes at most. The AI classifies against the definitions;
   today it assigns too many and wrong ones.
7. **A subject grouping stable across laws** («Área / materia / ámbito»: Matemáticas
   regardless of the course's subject name) is wanted as a public facet. It may be the
   same vocabulary as the axes or a different one (open question).
8. **Curricular anchoring stays, as a secondary layer**: key competences, evaluation
   criteria and basic knowledge as independent axes; key competences are new.
9. **Naming:** the channel holds resources that are not REA; labels such as «Añadir REA»
   and «Proponente de REA» need review.

The meeting also agreed to relicense the images of Tonga (separate software, unrelated to
this module); that stays in `memoria-rea-ate` (T-608).

## Owner rulings (2026-12-04)

- **Item 8, curricular anchoring:** nothing anchors to key competences. The anchoring model
  stays as it is (stage, course, subject, knowledge, criteria, ADR-0022); only which of its
  elements the public view shows changes, and that belongs to the theme
  (`omeka-s-theme-rea-ate`), not to this module. No OERManager task is opened, and the
  conflict with ADR-0022 below does not arise.
- **Item 5, required fields:** not module work. They are set when the content team refines
  and finalises the REA template (configuration, PEND-012 «seed, not own»); the deployment
  runbook (TASK-071) applies the final template. TASK-084 still checks the effect of the
  gate on those fields, but does not define them.
- **Overlaps:** TASK-058 (over-inclusive AI axes) is closed and absorbed by TASK-086.
  TASK-081 also removes TASK-077's residual SSRF risk.
- **Questions Q1 to Q4** are now tracked in [open-questions.md](../../open-questions.md).
- **Q1 to Q4 answered (2026-12-05)** in [ADR-0027](../../decisions/0027-channel-launch-rulings.md): two
  vocabularies (Temática is the grouping, Materia stays curricular); the REA seal is derived from the licence
  (CC0/public domain, CC BY, CC BY-SA) and an author, BY-NC without seal, authorship and licensor to study;
  «REA» stays internal and only labels change; accessibility is a warning.
- **Release placement:** addendum 2 of the [1.0 plan](2026-11-17-v1-production-plan.md).

## Open questions for the owner

- Q1. Are «Área / materia / ámbito» and «Temática» one vocabulary or two?
- Q2. Is the REA seal derived from the licence or set by hand? Does BY-NC count?
- Q3. Are the site, the roles and the term «REA gobernado» renamed, or does «REA» stay
  as the internal name?
- Q4. Is accessibility a rejection reason or a warning?

## Known conflicts with accepted decisions

| Request | Conflicts with | Why |
| --- | --- | --- |
| 3 (anchoring is not a rejection reason) | RF-006, ADR-0016 | Anchoring present and licence present are minimum integrity rules, and «Confirmar y publicar» blocks on every integrity issue (`IntegrityPolicy::PUBLISH_GATE_IGNORES` only ignores `published_out_of_flow`). |
| 1 (non-open resources in the site) | RF-001, ADR-0023, ADR-0026 | «REA gobernado» is class plus site; non-open resources in the site become governed. The logic still holds; the names do not. |
| 5 (files only) | TASK-077 (4), ADR-0025 | The wizard was built to take a file or a URL. |
| 6 (axes redefined) | RF-005, ADR-0004, RF-009, NFR-011 | Axes are a configurable `schema:DefinedTermSet` in `dcterms:relation`; the AI baseline (TASK-068) was measured on the current 72 axes. |
| ~~8 (key competences)~~ | ADR-0022 | Withdrawn on 2026-12-04: no anchoring to key competences (see the owner rulings). |
