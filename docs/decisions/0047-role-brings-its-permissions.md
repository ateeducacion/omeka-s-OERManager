# ADR-0047: The REA role brings its permissions, and a proposer lands on their own list

## Estado

**Aceptado (2026-12-26)**, by the owner. TASK-107. Asked for by the owner after the evaluation of the system (proposals O9 and O16).
Extends ADR-0023 §1.4 (the reach comes from the site permissions), which stays as it is.

## Contexto

Adding a proposer took three screens: the role, a permission on the REA site and another on the «Currículo» site.
Forgetting one gives no error, only a wizard without a curriculum or a resource that cannot be saved. Then the person
landed on a dashboard of vocabularies and templates, with their only page last in the menu, and asking for the master
view ended in an error page.

## Alternativas consideradas

- **A) A page to add people.** One more screen, and the role can still be given on Omeka's own.
- **B) The permissions follow the role, wherever it is given.** Nothing new to learn.
- **C) Open both sites to the role in the ACL.** IsolatedSites decides by the permission, so it would mean patching it.

## Decisión

**Option B.**

1. When a user is given a REA role (form, batch or API), OERManager adds the permissions missing on the configured REA
   and «Currículo» sites, as «viewer», and says so. It never changes one that exists.
2. Only when the role is given. A permission removed later by an administrator stays removed.
3. When the role is taken away, the «viewer» permission on the «Currículo» site goes too: IsolatedSites ignores the role
   of a permission, so whoever kept it could edit the curriculum (ADR-0039). The one on the REA site stays. Uninstalling the module does the
   same for the whole team.
4. After signing in, a proposer goes to «Mis recursos educativos» instead of the dashboard. A link that brought them to
   the login keeps its target, and the dashboard is still there.
5. A proposer who asks for the master view is taken to their list. The privilege stays refused.
6. The entries of the module come before those of other modules.

## Consecuencias

- The two sites have to be configured before giving the roles; otherwise the permissions are given by hand, as before.
- People who already had the role are not touched.
- The entries of other modules in the proposer's menu depend on the permissions of those modules.

---

*Append-only record: ADRs are not deleted or rewritten. To change a decision, create a new ADR and mark this
one «Reemplazado por ADR-NNNN».*
