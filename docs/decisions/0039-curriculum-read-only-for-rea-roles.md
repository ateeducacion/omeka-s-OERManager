# ADR-0039: The curriculum and the axes are read only for the REA roles

## Estado

**Aceptado (2026-12-24)**, taken by Claude (Opus 5.6) under the owner's mandate of that date to take the decisions
that release 1.0 needs. For the owner to confirm in the review of the pull request. Extends ADR-0026 to items that are not REA.

## Contexto

Proposers and curators need a permission on the «Currículo» site to find the terms and the axes (TASK-069, ADR-0023
§1.5), and the runbook gives them a «viewer» one. IsolatedSites 1.0.9 reads only whether a permission on the site
exists, not its role, and takes it as the right to edit and delete the site's items.

Checked on 2026-12-24 on a clean Omeka S 4.3 with the curriculum loaded: a proposer and a curator could change and
delete any of the 15 438 terms, and the axes, from Omeka's own forms and API. They could also create an item linked to
the set of axes, which the module then offers to everybody as one more axis. The project's rule is that the curriculum
is a read-only input.

## Decisión

1. **`rea_proponente` and `rea_curador` cannot change or delete** an item whose class is of the `cur:` vocabulary, nor
   any item of the «Currículo» site that is not a governed REA. The media follow their item.
2. **They cannot create or leave an item as a term or an axis**: class `cur:`, member of the curriculum item set, in
   the «Currículo» site, or linked by `schema:inDefinedTermSet` to the configured set of axes. The last one holds for a
   REA too.
3. **In the layers of ADR-0026**: the ACL assertion (no button is offered), the gate before a write or a delete, and
   the guard on the result. One class decides, `CurriculumProtection`; it makes no API call and no ACL check (R8).
4. **The other roles keep the rules of Omeka and IsolatedSites.** The module does not govern who edits the items of
   other sites (memoria, annex K). The runbook says to give no permission on the «Currículo» site to anybody else.

## Alternativas descartadas

- Give no permission on the site: the users would find no term.
- Ask IsolatedSites to respect the site's role: it is the right fix at the source, but it changes the behaviour of a
  shared module for 818 sites, and 1.0 cannot depend on it.
- Refuse every role but the global administrator: it would take from site administrators rights they hold today.

## Consecuencias

- Only another role maintains the axes: in practice, the global administrator.
- With no «Currículo» site configured, the axes are protected only by their link to the set. The configuration page
  already warns about it.
- Whoever has any permission on that site with a role that is not of this module can still edit the curriculum.

---

*Append-only record: ADRs are not deleted or rewritten. To change a decision, create a new ADR and mark this
one «Reemplazado por ADR-NNNN».*
