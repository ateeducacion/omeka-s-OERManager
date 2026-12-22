# ADR-0034: The REA template's required fields bind every REA, with or without the template

## Estado

**Aceptado (2026-12-21)**, by the owner, after the first real local run of `oer:import-lot` (TASK-072 phase 1).
It adds to ADR-0028: the gate still blocks on `missing_required`, and now the required fields come from the
configured REA template as well as from the item's own template.

## Contexto

ADR-0028 blocks «Confirmar y publicar» when a required field of the template is empty. The checker read the
required fields from the item's template only. A REA without a template had none, so nothing blocked it.

The first local run of a memoria lot (spec of 2026-12-18, addendum 6) showed how a REA ends up without one. Two
records came without `lrmi:learningResourceType`, because the source type «Web» has no correspondence. Omeka
refuses the REA template to an item that lacks one of its required values, so the importer left the template
out and warned `template_not_set`. The report then said nothing blocked publishing. A curator could have
published them without a type. In the local catalogue 63 of 90 REA had no template.

## Alternativas consideradas

1. **The importer reports `template_not_set` as a block.** It covers the import only, and the report would claim
   a block that the server's gate does not enforce.
2. **Leave it.** The `template_not_set` warning stays, and the REA can be published without the fields.
3. **The checker requires the configured REA template's fields of every REA.** Chosen.

## Decisión

The owner: «Se exigen los campos obligatorios de la plantilla. No se puede publicar sin esos campos completos.»

- `IntegrityChecker` requires the union of the configured REA template's required fields
  (`oermanager_rea_template_id`, read once per request by `ReaTemplateFields`) and those of the item's own
  template.
- With no REA template configured, or one that cannot be read, only the item's own template counts, as before.
- The licence and the anchoring terms keep their own rules (ADR-0028), so they never give a second
  `missing_required`.

## Consecuencias

- `missing_required` now appears on REA without a template, in the integrity column, the drawer, the master
  view and `oer:integrity-check`, and it blocks the gate. In the local catalogue, 51 REA showed it, all for
  `lrmi:learningResourceType`.
- The master view's «Sin campo obligatorio» filter (TASK-070) already used the REA template's fields, so the
  filter and the check now agree.
- An imported REA without a type is still created, private and in Propuesto, with the warning `template_not_set`.
  The curator adds the type before publishing, and the template can then be set.
- Cost: one read of the template per request, already cached by `ReaTemplateFields`.

## Fuentes

- Owner's answer of 2026-12-21, in the session of TASK-072 phase 1.
- [Spec of the `lote.json` format, addendum 6](../superpowers/specs/2026-12-18-task-072-lote-json-format-design.md).
- ADR-0028, TASK-084, TASK-070.

---

*Append-only record: ADRs are not deleted or rewritten. To change a decision, create a new ADR and mark this
one «Reemplazado por ADR-NNNN».*
