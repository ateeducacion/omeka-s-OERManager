# ADR-0042: The proposer's list says what to do next, and its title opens the drawer

## Estado

**Aceptado (2026-12-24)**, by the owner, who approved option B of the proposal and the new name. TASK-099. Extends
ADR-0032; ADR-0023 (who sees what) and ADR-0026 (who writes what) stay as they are.

## Contexto

The column «Anclaje curricular» of «Mis propuestas» held the actions and never the anchoring, so it was empty for a
published REA. The server already gave a proposer the drawer of any REA of theirs, but the list linked it only where the
REA could be edited; the rest was read on Omeka's native page, which lists properties.

## Alternativas consideradas

- **A) Change only the columns.** The resource is still read on Omeka's page.
- **B) The columns, and the same drawer adapted to its owner.** One panel to maintain.
- **C) A page of its own for the proposer.** It repeats the drawer, and the two would drift apart.

## Decisión

**Option B.**

1. **The page is «Mis recursos educativos»**: it lists drafts and published REA, not only proposals. The route and the
   privilege keep their name, `my-proposals`.
2. **Each row has the state with its reason, the anchoring** (the master view's own cell) **and one next step**:
   Borrador, «Continuar», or «Modificar» after withdrawing the proposal; Rechazado, «Corregir»; Propuesto, «Retirar propuesta»; Publicado, «Ver en el sitio»;
   Descartado, none.
3. **The title opens the drawer in every state.** `drawerDetailsAction` adds `owner` for the REA's own owner, whatever
   their role: propose with the declaration, withdraw, continue in the wizard, visit the page.
4. **For a proposer the drawer starts with the resource**, calls «Gobernanza» «Licencia y autoría», and says in a
   sentence what the state means and who acts next (`OwnerView`). A curator keeps the drawer as it was.
5. **No new permission.** The screens only show; every endpoint checks as before.

## Consecuencias

- «Catalogar» is no longer in the list: it is «Re-catalogar», in the drawer's «Currículo» tab.
- «Ver en el sitio» needs the REA site to be public; until then the row says there is nothing pending.

---

*Append-only record: ADRs are not deleted or rewritten. To change a decision, create a new ADR and mark this
one «Reemplazado por ADR-NNNN».*
