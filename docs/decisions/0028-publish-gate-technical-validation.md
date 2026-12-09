# ADR-0028: The publish gate follows the technical validation

## Estado

**Aceptado (2026-12-07)**, by the owner, for TASK-084. It revises ADR-0016 on one point only: which
integrity issues stop «Confirmar y publicar». ADR-0016's rules themselves (the minimum rules always apply,
the template's required fields add to them, `literal_in_link_property`, the `partial` anchoring state) stay
in force, as do RF-006's definitions. It adds one rule, `missing_downloadable`.

## Contexto

The channel launch meeting of 2026-11-30 (item 3,
[note](../superpowers/specs/2026-11-30-channel-launch-meeting-requests.md)) said the curator validates
technical matters only: reject when the licence does not allow publication, the resource does not display or
work, links or files are broken, the resource is not the Consejería's, or there is nothing downloadable; do
not reject for incomplete metadata, incomplete curricular anchoring or content errors. Minimum required:
licence and thematic axis.

The gate did the opposite. `IndexController::publishProposalAction` refused to publish on every integrity
issue except `published_out_of_flow` (`IntegrityPolicy::PUBLISH_GATE_IGNORES`), and RF-006 with ADR-0016
makes anchoring present a minimum rule. Measured read only on the development instance (2026-12-07): the gate
blocked 60 of 74 REA, all 60 for missing anchoring, 9 also for a missing licence and 1 for a literal in a link
property; 51 were blocked by anchoring or metadata alone. The REA template's only required field is
`lrmi:learningResourceType`. All 74 REA have at least one media with a file.

## Alternativas consideradas

For each group the owner chose between the options below (2026-12-07); the first one is the one recommended
and chosen.

- **Anchoring and metadata** (`missing_alignment`, `literal_in_link_property`, `dead_link`): warnings that do
  not block; or warnings except the broken link to a deleted curriculum term, which would keep blocking.
- **Licence** (`missing_license`, `license_not_in_vocab`, `license_not_uri`): block on no licence and on a
  licence outside the approved list, and warn on one not stored as a URI; or block only on no licence; or
  block on all three.
- **Thematic axis**: required through the REA template's required fields (configuration, no code); or a rule
  of the module on `dcterms:relation`; or not required until the axes are redefined (TASK-086).
- **Something downloadable**: a new rule that blocks; the same rule as a warning only; or no rule, since the
  wizard already takes files only (TASK-081).

## Decisión

1. **The gate lists what blocks, not what it ignores.** `IntegrityPolicy::PUBLISH_GATE_BLOCKS` names the
   blocking codes; every other issue, today's and any future rule, is a warning that the curator sees and that
   does not stop publication. The publish gate and the panel's «impiden publicar» read the same list.
2. **Blocking codes:**
   - `missing_license` and `license_not_in_vocab`: without a licence from the approved list, the curator
     cannot tell whether it allows publication;
   - `missing_required`: the REA template's required fields, which the content team sets (PEND-012,
     TASK-071);
   - `missing_rea_site`: a REA outside the REA site would not appear on it;
   - `missing_downloadable` (new, point 4).
3. **Warnings that no longer block:** `missing_alignment`, `literal_in_link_property`, `dead_link` and
   `license_not_uri`. `published_out_of_flow` still does not block, as before.
4. **New rule `missing_downloadable`.** A REA with no media holding a file (only links, embeds or nothing) has
   the issue «El REA no tiene ningún fichero descargable.» on `o:media`, and it blocks.
5. **The thematic axis is required through the template.** No rule of the module: when the content team
   closes the REA template (TASK-071), `dcterms:relation` is marked required there and `missing_required`
   blocks publication. Until then the axis does not block.
6. **Integrity itself does not change.** The column, the panel, the filters, the statistics (RF-019) and the
   queue's «Sin campo obligatorio» filter (TASK-070) keep showing and counting every issue; only the gate
   changes.

## Consecuencias

- 51 of the 60 development REA that the gate blocked can now be published; the other 9 still need a licence.
  Measured after the change (read only, 2026-12-07): the gate blocks 9 of 74 REA, all for `missing_license`.
- A REA can be published without curricular anchoring. Anchoring stays visible as a warning and keeps its
  filters, so the curator can complete it later.
- The thematic axis is not enforced until the template marks it required; the deployment runbook (TASK-071)
  carries that step.
- A broken link to a curriculum term no longer blocks. It is a metadata problem, not a broken resource; the
  meeting's «links or files broken» refers to the resource itself, which `missing_downloadable` covers in part.
- The panel says how many issues stop publication («N impiden publicar»), not only that some do.
- **Cost of the new rule:** the item's media collection, one query per REA (measured on the development
  instance: 74 queries for 74 REA). The table's 25 rows do not notice it; the statistics page, which checks
  every REA, gets about one more small query per REA, to be measured at 3 000 REA in TASK-052. It is
  evaluated everywhere integrity is, so the column, the filters and the panel agree.

## Fuentes

- [Channel launch meeting note](../superpowers/specs/2026-11-30-channel-launch-meeting-requests.md), item 3.
- [ADR-0016](0016-ampliacion-reglas-integridad-y-anclaje.md) (the rules this ADR leaves in force) and RF-006.
- TASK-084 in the [backlog](../backlog.md).
- The owner's choices in the conversation of 2026-12-07.

---

*Append-only record: ADRs are not deleted or rewritten. To change a decision, create a new ADR and mark this
one «Reemplazado por ADR-NNNN».*
