# ADR-0037: How the accessibility warning is recorded

## Estado

**Aceptado (2026-12-22)**, by the owner. TASK-083. It develops ADR-0027 Q4.

## Contexto

ADR-0027 Q4 decided that the curator can point out an accessibility problem, that it stays recorded and that it
never blocks publication. It left to TASK-083 how it is recorded. Facts that bound the design:

- `curation:note` holds the reason to reject or discard and **every transition clears it**
  (`WorkflowService::transition()`). A warning written there would be lost on publishing, which is exactly when
  it must stay.
- NFR-002 forbids own tables. Audit is an annotation on the value (ADR-0002) plus an append-only event in
  `dcterms:provenance` (ADR-0015).
- The publish gate lists what blocks (ADR-0028 §1), so a new integrity warning does not block by itself.
- `schema:accessibilitySummary` is installed and unused on the development instance (2026-12-22). schema.org
  defines it as a readable summary of accessibility features or shortcomings.

## Decisión

1. **One private value of `schema:accessibilitySummary` on the REA** with the curator's text: what fails and
   where («El vídeo no tiene subtítulos»). Private: the curator and the proposer read it, the public site does
   not. Its private annotation says who and when.
2. **It is independent of the workflow.** A curator can write, change or remove it in any state except
   Descartado, also on a published REA, and no transition touches it. Removing it means the problem is solved.
3. **Each change appends a curation event** with the text before and after, so the history shows who warned,
   who removed it and when, and it can be undone.
4. **It shows as an integrity warning,** code `accessibility_warning`, never in `PUBLISH_GATE_BLOCKS`. The
   column, the panel, the filters and the statistics already read integrity issues.
5. **Free text, optional, 500 characters at most.** No list of problems: nobody has asked for one, and the
   content team would have to define it.
6. **Where:** a field «Aviso de accesibilidad» in the detail panel of the master view, for curators only. The
   proposer reads it on the item page, next to the state.

## Alternativas consideradas

- **As a term of the rejection reasons.** Contradicts Q4, and the note is cleared on the next transition.
- **Only an event in `dcterms:provenance`.** Nothing is lost, but there is no current value: no filter, and no
  way to tell a solved problem from an open one.
- **A property of the `curation` vocabulary.** None fits: `curation:tag` or `curation:data` would need an
  explanation that `schema:accessibilitySummary` carries in its name.
- **A CustomVocab of accessibility problems.** Lets problems be counted by kind, at the cost of another list to
  agree and maintain. It can come later without migrating anything: a term can be added beside the text.

## Respuestas del propietario (2026-12-22)

The three questions as they were asked, with the answers: **1, private; 2, free text for now; 3, yes, the
integrity column counts it.**

1. **Is the warning private** (recommended), or does the public site show it? Publishing it tells the people it
   affects; it also exposes the proposer, and the text is written for internal use.
2. **Free text** (recommended) or a closed list of problems?
3. **Does the integrity column count it** (recommended)? The REA then shows a warning until it is solved. The
   alternative is a mark of its own, which costs a new column or filter.

## Consecuencias

- To check when implementing: that a proposer cannot remove the warning by editing their REA in Omeka's native
  form, as `ReaWriteGuard` already ensures for the status.
- REA imported by lot (TASK-072) carry no warning; nobody has reviewed them for this.
- If the public site ever shows a statement of accessibility, this private text is not it.

## Fuentes

- [ADR-0027](0027-channel-launch-rulings.md) Q4, [ADR-0028](0028-publish-gate-technical-validation.md),
  ADR-0002, ADR-0015, ADR-0018.
- TASK-083 in the [backlog](../backlog.md).

---

*Append-only record: ADRs are not deleted or rewritten. To change a decision, create a new ADR and mark this
one «Reemplazado por ADR-NNNN».*
