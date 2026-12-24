# ADR-0026: REA write governance — visibility and writes follow the curation workflow

## Estado

Aceptado (2026-11-28), by the owner, with the recommended defaults D1–D8 of the spec. Implemented
2026-11-29 (TASK-078, TASK-079). Amends ADR-0023 §2 («detected, not blocked»), its consequence
«separation is recorded, not enforced» and its addendum 2 (re-cataloguing only through the panel).
Closes TASK-038 with prevention. ADR-0023 keeps its text; it carries a pointer to this record.

## Contexto

ADR-0023 accepted two incoherences on purpose, and the owner reported them on 2026-11-27:

1. A REA that the workflow has not accepted can be public: a proposer holds Omeka's `update` on
   their own REA, so the native form, the REST API or the native batch edit can set `o:is_public`.
   ADR-0023 §2 decided to detect it («Publicado fuera del flujo»), and the module's own
   `set-visibility` endpoint even created such REA.
2. The module forbids what Omeka allows: addendum 2 limits the proposer's re-cataloguing, but
   `RecatalogRule` guards only the module's panel and wizard. Through the native form, the API, the
   batch edit and the media pages the same proposer edits, re-orders media, deletes or
   re-classifies the REA in any state, and edits other people's REA of the REA site.

The design rests on 15 facts of Omeka S 4.2 read in the development container (spec §3, F1–F15).
The ones that decide the shape of the solution:

- F1, F2, F4: every write goes through the adapters, which authorise the entity in its original
  state and then fire `api.hydrate.pre`/`post` (delete fires `api.delete.pre`).
- F8: the site «Resources» page (`UpdateSiteItems`) rewrites `item_site` with raw SQL, with no API,
  no events and no ACL per item.
- F12: Laminas ACL keeps one rule per (role, resource, privilege); a second rule on the same triple
  replaces the first.
- F14: a media's visibility is independent of its item's, and Omeka creates media public by default.

## Decisión

Spec: `docs/superpowers/specs/2026-11-27-rea-write-governance-design.md` (§4–§9).

1. **The governed predicate.** A learning resource is governed when its class is
   `lrmi:LearningResource` and (it belongs to the REA site, or it carries a `curation:status`
   value). A write is governed when the item is governed before or after it, so an item cannot
   escape by losing the class or the site in the same write. The status keeps a REA governed even if
   raw SQL removes it from the site. With no REA site configured the predicate falls back to the
   class alone (fail closed). One pure implementation, `GovernedRea::is`, serves every guard and
   the catalogue views (master view, queue, statistics, integrity).
2. **The matrix.** `ReaWritePolicy::denial(action, ReaState, Actor)` is pure and decides by state
   (Borrador, Propuesto, Rechazado, Publicado, Fuera del flujo, Descartado), actor (`admin`,
   `curator`, `proposer`, `other`) and ownership, for `create`, `edit`, `media`, `delete`,
   `visibility`, `owner`, `leave` and `enter-public`. The proposer writes only their own Borrador
   and Rechazado REA and deletes only their own Borrador; the curator writes in every state but
   Descartado, never hard-deletes (uses «Descartar») and is the only non-admin who may remove the
   class or the REA site (`leave`); `owner` and `enter-public` are for `global_admin`. `RecatalogRule`
   is kept and pinned equal to the policy's `edit` by a test, instead of being rewritten.
3. **Four layers.** (1) a Laminas assertion on the module's two roles only (F12), so Omeka's own
   buttons follow the policy; (2) a gate on `api.hydrate.pre` and `api.delete.pre` for every role;
   (3) a guard on `api.hydrate.post` for what needs before and after (visibility, `leave`,
   `enter-public`, owner, REA site on create, media derivation, `StatusGuard`); (4) detection by the
   existing integrity warnings and queue, for raw SQL. Layer 2 is authoritative and layer 1 is its
   mirror, pinned by an agreement test.
4. **Per-item scope.** `WorkflowScope::run(itemId, callable)` replaces `StatusGuard`'s depth
   counter: a workflow transition relaxes the guards only for the item it acts on, so a nested write
   to another item gets no bypass.
5. **«Retirar propuesta».** A new transition Propuesto → Borrador for the REA's owner, recorded in
   the curation history as an annotated `curation:note`.
6. **Visibility.** Changed only by a workflow transition or by `global_admin`, in both directions.
   A governed REA created by anyone but `global_admin` is created private (normalised, not refused,
   with a flash message); an existing public item that would become governed is refused.
   `set-visibility` is withdrawn for REA and kept for other items; the master view's batch
   visibility buttons are removed. The native forms lock the visibility control, but the server rule
   does not depend on it.
7. **Media follow the item.** The media of a governed REA are public exactly when the item is
   public, derived on `api.hydrate.post` for every role including `global_admin`, and requests that
   ask otherwise are normalised. The wizard's media are born private.
8. **Other roles are read-only on governed REA** (`editor`, `site_editor` without a REA role,
   `site_admin`, `author`, `reviewer`), and cannot create one.

### Rulings taken while implementing

These refine or depart from the spec and are recorded here, with the cost if wrong.

- **Fail closed (R2).** An unknown action is denied for everyone, `global_admin` included, and an
  unknown actor kind is rejected by the `Actor` constructor. A null identity is `other`.
- **Criteria-array deletes (R3).** A delete whose id cannot be parsed (a criteria array) is refused
  for every non-admin, even on non-REA items. Nobody in the core or the installed modules calls it;
  a future module deleting a non-REA item by criteria must pass an id.
- **Entering governance (R4).** A non-REA role cannot turn an existing item into a governed REA by
  adding the class or the REA site; it is refused with `role`. The spec was silent; D4 makes other
  roles read-only on REA and refuses their creates, so this closes an authorisation bypass found by
  the commit security review. A site editor must ask a REA role to catalogue an item as REA.
- **No error store (R5).** When a refusal has no error store to write to, it throws
  `PermissionDeniedException` instead of passing silently. Omeka always supplies one.
- **Subject resync (R7).** `ResyncDerivedSubjects` (TASK-076) keeps resyncing every
  `lrmi:LearningResource`, not only governed ones: subject derivation is catalogue-wide and runs on
  save for every learning resource, and spec §10 does not list the resync.
- **No API call or ACL check inside the assertion (R8).** Found by the container check, not by unit
  tests: `ReaWriteAssertion` called `ReaSite::governingSiteId()`, which read `sites` through the API
  manager and so nested an ACL check inside Laminas `isAllowed`, which is not re-entrant (30
  failures of `rea-roles-check.php`). The assertion, the gate and the guard now make no API call and
  no ACL check; the existence of the REA site is resolved by SQL. Any future code on the assertion
  path must keep to this.
- **Browser check (R9).** The headless browser check of the spec's §13 (disposable proposer and
  curator users) is left to the owner's review in the browser, as for TASK-077: it needs users with
  passwords kept alive across a session, which the harness deletes by design.
- **Final-review fix wave (R10).** The final review of the branch found two gaps, closed as
  decisions of this record:
  - *Transitions act only on governed REA (G4).* Every workflow endpoint (`propose`, `withdraw`,
    `reject`, `publish`, `discard`, `unpublish`, `reopen`) answers an item that is not a governed REA
    exactly as a missing item (`not_found`) and writes nothing, and the item page renders no
    workflow badge or button for it. Before, a transition could write `curation:status` on an LR
    item of another site and pull it into governance inside `WorkflowScope`, around R4.
  - *«Proponer» checks the native write permission on the server.* Before `WorkflowService` opens
    its scope, the controller refuses with `not_owner` (HTTP 403) unless the user may `update` the
    item (layer 1, IsolatedSites and the core, the same test as the button). Before, the scope
    lifted layer 1 and a proposer could propose someone else's Borrador.
  - Also: `ReaWriteAssertion` judges the user Laminas asks about (Omeka's `User` entity), falling
    back to the identity only for a bare role; the batch-edit notice is not shown to `global_admin`
    and tells a curator that only visibility and owner changes are skipped.
- **Other agreed refinements.** The master view's batch visibility buttons are removed;
  the withdrawal history is an annotated `curation:note`; the media visibility is derived for
  `global_admin` too; `ReaStateReader` is memoised per request and forgotten by the guard after
  hydrating an item; the identity-to-actor closure is `Actor::resolver()` (R1) so the config stays a
  plain array; the flash «Los REA se crean privados; se publican al curarlos» is shown by the form
  hook (R6).

## Alternativas consideradas

- **Detection only (ADR-0023 §2, the previous decision).** Cheap and never blocks, but leaves the
  module's own endpoint creating out-of-flow REA and the proposer free to bypass the workflow.
  Rejected by the owner on 2026-11-27.
- **Class alone as the governed predicate.** Simple, but in the shared mediateca (818 sites) it would
  govern learning resources of other sites' teams, which are not the REA team's to curate. Rejected.
- **Class and site without the status clause.** A REA removed from the REA site by `UpdateSiteItems`
  (raw SQL, F8) would silently leave the workflow. The status clause keeps every REA that has
  entered the flow governed. Rejected.
- **ACL rules on the inherited roles (`site_editor`, `editor`, `author`).** Impossible: a rule on
  those triples replaces IsolatedSites' deny or the core's allow (F12) and leaves default-deny on
  every item. Rules go only on the module's own roles, and layer 2 covers every other role.

## Consecuencias

- Hand-made visibility changes, and writes to a REA outside its state and role, are refused with a
  Spanish message by layers 1–3 whatever the path (native form, API, batch edits, Jobs, wizard,
  panel); non-REA items are unaffected (G4). The native batch edit skips refused items through
  `continueOnError` and logs them; the batch form warns beforehand.
- ADR-0023 §2 no longer holds («Publicado fuera del flujo» still exists, for what bypasses the API
  and for existing data), its consequence «separation is recorded, not enforced» is reversed for
  REA (D2), and addendum 2's table now binds every path, not only the panel.
- «Fuera del flujo» REA that exist today are not rewritten (G5); the media derivation normalises each
  REA on its next save. The spike found 5 public media of private REA in the development
  catalogue.
- **The module's own direct entity writes are outside the write policy by design.** They change
  Doctrine entities and flush, with no API call, so layers 1–3 do not see them:
  `DerivedSubjectWriter` and the `ResyncDerivedSubjects` job write the derived
  `lrmi:educationalAlignment` subject values of every learning resource (TASK-076, R7), and
  `StoredProposals` writes and removes the private `curation:data` AI proposal of a REA (TASK-011).
  Neither touches visibility, owner, class, sites or workflow values; any new direct writer must
  be added here and reviewed against the policy.
- **Residual risks (spec §12).**
  - Raw-SQL writers, listed below, bypass layers 1–3 and are covered only by detection.
  - A never-proposed draft removed from the REA site with raw SQL has no anchor: it stays private
    and out of the public site, and «REA sin sitio REA» does not see it (no status).
  - `global_admin` is a bypass by design (import, emergencies); the curation history and Omeka's
    log record it.
  - File URLs are served by the web server, not by the ACL (random storage ids; the Access module
    is out of scope).
  - The SSRF of the wizard's link media (redirects, DNS rebinding in Omeka's `url` ingester) is a
    separate decision pending since TASK-077.
- **The TASK-071 runbook must list the SQL writers** found by the spike (spec §17.2), all
  admin-launched jobs that touch no Doctrine event and no API:
  - `item_site`: Omeka's `UpdateSiteItems` (site «Resources» page); no installed module writes it;
  - BulkImport's Eprints processor, writing `value` and `resource` (class and template);
  - EasyAdmin `DbValueClean` (`value`), `DbItemPrimaryMedia` (`item.primary_media_id`) and the file
    checks (`media` file columns);
  - CSVImport writes `media.position` by SQL; its item and media values go through the API.
  The runbook also lists the production modules once known (§17.5), and who may launch these jobs.
- Further consequences for the runbook and the next tasks: the dev container answers denials with
  HTTP 500 (GlobalLandingPage, known since TASK-067); `enter-public` is `global_admin` only, which is
  how the initial import of TASK-072 runs; curators who used to delete now «Descartar».

## Nota (2026-12-24)

ADR-0039 extends the three layers to the curriculum and the axes, which are not REA, for the module's two roles.

## Fuentes

- Spec `docs/superpowers/specs/2026-11-27-rea-write-governance-design.md`: facts F1–F15, §4–§12, the
  spike results of §17, and the plan `docs/superpowers/plans/2026-11-28-rea-write-governance.md`.
- Owner decisions of 2026-11-27 (what a REA is, the status clause, detection only rejected, agreed
  in principle that catalogue views share the predicate) and of 2026-11-28 (approval of the spec
  with the recommended defaults D1–D8).
- Omeka S 4.2 (`AbstractEntityAdapter`, `ItemAdapter`, `MediaAdapter`, `AclFactory`,
  `Job/UpdateSiteItems`), IsolatedSites v1.0.5 and `laminas-permissions-acl`, read in the
  development container.
- Container checks of 2026-11-29: `test/container/rea-write-check.php` and `rea-roles-check.php`.
