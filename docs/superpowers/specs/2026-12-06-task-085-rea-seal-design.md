# TASK-085: the derived REA seal

**Date:** 2026-12-06. **Decisions:** [ADR-0027](../../decisions/0027-channel-launch-rulings.md) Q2 and
addendum 1, ADR-0019 (licence URI), ADR-0022 addendum 1 and the
[TASK-076 design](2026-11-24-task-076-subject-facet-design.md) (the derivation pattern reused here),
ADR-0002 and ADR-0015 (no curation dimension), ADR-0026 (governed REA). **Requirements:** RF-001, RF-015.
The owner asked for this work on 2026-12-06 («comienza, haz spec, plan e implementa»). The rulings marked
**R** below were taken while writing this spec, so the work could go ahead without stopping. The owner
can change any of them.

## Problem

The channel admits every educational resource of the Consejería, open or not (meeting of 2026-11-30). The
public site must tell which ones are REA and must let users filter by it. ADR-0027 defines the seal as
derived, never set by hand. A REA carries it when:

1. its licence is CC0 or public domain, CC BY or CC BY-SA;
2. it has at least one `dcterms:creator`;
3. it has a `dcterms:rightsHolder`, which is the licensor.

The theme (`omeka-s-theme-rea-ate`) and AdvancedSearch facets read properties, so the seal has to be a
stored value. A rule evaluated only in PHP would not reach them.

**Measured in development (2026-12-06, public API, read only):** 72 public REA. 61 have `dcterms:license`,
all with canonical CC URIs: 45 + 10 BY-SA 4.0, 2 CC0 1.0, 3 BY-NC-SA, 1 BY-NC and 1 BY-ND. 50 have
`dcterms:creator`, and **none has `dcterms:rightsHolder`**. The licence vocabulary (CustomVocab 2)
holds the six CC 4.0 licences, CC0 1.0 and PDM 1.0.

## Behaviour

1. **Derived value.** On a REA (`lrmi:LearningResource`), `schema:additionalType` holds exactly one public
   literal, «Recurso educativo abierto», when the three conditions hold. When they do not, it holds
   nothing.
2. **Open licence** (a pure check on the licence URI, case-insensitive):
   - `http` or `https`, with or without `www.`, on `creativecommons.org`;
   - path `licenses/by/`, `licenses/by-sa/`, `publicdomain/zero/` or `publicdomain/mark/`, then a version
     (`4.0`, `3.0`…);
   - optionally a jurisdiction port (`/es/`) and a `deed.xx` or `legalcode` suffix, as found when people
     paste the deed's URL.

   Every other URI is not open, and neither is a literal without a URI. ADR-0019 already warns about
   that case with `license_not_uri`. **R1: with several licence values, all of them must be open.** A
   dual-licensed resource is rare in this catalogue; a stray non-open value is more likely an error, and
   the prudent reading is no seal.
3. **Author and licensor present:** at least one public `dcterms:creator` value and at least one public
   `dcterms:rightsHolder` value that is not blank. Any data type counts: literal, URI or item link.
4. **Only public values count.** The seal is public, so it only says what is already public. This is the
   rule TASK-076 adopted after its security review. A private licence, creator or rights holder
   contributes nothing.
5. **Never edited by hand.** Any value written to `schema:additionalType` on a REA, from any path, is
   replaced by the derived one on the same save. Items of other classes are untouched.
6. **Every save path:**
   - the native form and the REST API;
   - native batch edit, including append, remove and `clear_property_values`;
   - the re-cataloguer and its undo;
   - governance edits and batches, which are where licence, creator and rights holder are usually set;
   - workflow actions and imports.
7. **Not a curation dimension.** No annotations and no curation event (ADR-0002, ADR-0015). The master
   view, integrity, statistics and the panel do not read it.
8. **Resync.** The TASK-076 job becomes **one job for every derived value**, so the existing resync also
   back-fills the seal, and both derivations share one tested loop. It writes only the REA whose stored
   values differ, so a second run changes nothing and `o:modified` does not move.
   - **R2:** the class is renamed `Job\ResyncDerivedValues` and the action `resync-derived`.
   - The button reads «Recalcular los valores derivados de los REA (materia y sello)».
   - The job logs `examined`, `changed` and `failed` across both derivations.

### R3. Which property, and which value

- `schema:additionalType` is within ADR-0022 §3. Its schema.org range includes Text, and its meaning («an
  additional type for the item») fits «this resource is also a REA».
- It is unused on REA today, measured above.
- Rejected:
  - `dcterms:type`: it holds the resource type vocabulary, so it would mix the seal into that facet.
  - `dcterms:accessRights`: it holds the COAR access rights.
  - `dcterms:conformsTo`: it is reserved for technical standards.
  - A boolean data type: AdvancedSearch facets show the value text.
- The value is the literal «Recurso educativo abierto». That label is what the facet shows, and Q3 lets the
  content team change labels. Changing it is one constant plus one resync run.

### What TASK-085 does not need to do

- **Admitting non-open licences.** The module never restricted licences. The licence vocabulary is the
  owner's data (ADR-0013, PEND-011). To admit «todos los derechos reservados», the owner adds a URI entry
  to that vocabulary, for example `http://rightsstatements.org/vocab/InC/1.0/` labelled «Todos los
  derechos reservados». That entry gets no seal, and `license_not_uri` stays quiet. This becomes a
  TASK-071 runbook step.
- **Search configuration (deployment).** The REA site's AdvancedSearch gets a «Recurso educativo abierto»
  facet on `schema:additionalType`. The theme shows the badge when the value is present. Both are TASK-071
  runbook steps and theme work, not module code.

### Out of scope

- An integrity warning such as «open licence but no rights holder», which would help curators reach the
  seal. That is a possible follow-up, and the owner decides.
- Filling `dcterms:rightsHolder` on existing REA. ADR-0027 addendum 1 §3 forbids writing it silently. It
  takes a title and a person who confirms it, with the governance batch that already exists.
- The legal services' answer (R5 of the study). It changes who the rights holder is, not how the seal is
  computed.

## Design

The design follows TASK-076: it runs at `api.hydrate.post` on `ItemAdapter`, on the final values of
whatever save path, in the same flush, with no second write.

1. **`Service\Seal\ReaSeal` (pure).**
   - `isOpenLicence(?string $uri): bool`;
   - `qualifies(list<?string> $licenceUris, bool $hasCreator, bool $hasRightsHolder): bool`;
   - the constants `TERM = 'schema:additionalType'` and `LABEL = 'Recurso educativo abierto'`.

   It is tested on the host.
2. **`Service\DerivedValueWriter` (interface)** with `apply(object $entity): bool` and
   `inSync(object $entity): bool`. `DerivedSubjectWriter` implements it, and its `inSync` is the existing
   `matches(storedIds, derivedIds)`.
3. **`Service\Seal\ReaSealWriter` (Doctrine adapter, duck-typed entities).** `apply()`:
   - returns false for a non-REA;
   - projects the entity's public values of `dcterms:license` (URIs), `dcterms:creator` and
     `dcterms:rightsHolder`;
   - compares the stored `schema:additionalType` values (literal text, or null for a non-literal) with
     the desired list (`[LABEL]` or `[]`);
   - when they differ, replaces them with one public literal or none.

   The property is looked up once, as in TASK-076. If the vocabulary is missing it does nothing.
4. **`Module::deriveSeal()`** is a listener on `api.hydrate.post`, attached after `deriveSubject`. It never
   raises an error.
5. **`Job\ResyncDerivedValues`.**
   - `run(ids, entity, list<DerivedValueWriter>, update, shouldStop, onError)`: a REA is skipped when
     every writer is in sync.
   - `write(entityManager, writers, id)` applies all the writers and flushes once if any of them changed
     something.

   It is still the managed entity, never the API, and it never clears the entity manager (TASK-076 final
   review).
6. **Launch.** `IndexController::resyncDerivedAction()` replaces `resyncSubjectsAction()`, with the same
   POST, CSRF and global-administrator-only rules. `ReaAcl` lists `resync-derived`.

### Cost (NFR-004)

Each save reads a few values of the REA itself, with no extra queries beyond the already loaded value
collection. The first back-fill writes at most once per REA that carries the seal. In development that is
none until rights holders are filled.

### Edge cases

- A REA with an open licence, a creator and a blank rights holder (`"   "`) gets no seal.
- A REA whose licence changes to BY-NC loses the seal on that same save.
- A REA whose rights holder is removed by a batch `clear_property_values` loses the seal.
- A hand-written `schema:additionalType` value, of any type, is replaced: by the label if the REA
  qualifies, otherwise by nothing.
- A REA that stops being a `lrmi:LearningResource` keeps whatever it had, as in TASK-076: it is harmless.

## Testing

- **PHP, TDD on the host.**
  - `ReaSeal`:
    - every open family, with `http`/`https`, `www`, a port, `deed.es`, `legalcode` and no trailing
      slash;
    - the non-open families: BY-NC, BY-ND, BY-NC-SA, BY-NC-ND, rightsstatements, another host, `null`
      and an empty string;
    - lookalike paths such as `licenses/by-nc` against `licenses/by`;
    - `qualifies` with each condition missing, several licences with one non-open, and no licence.
  - `ReaSealWriter`, with entity doubles: a REA gains the seal, loses it, keeps it with no change, and
    a hand-written value is replaced. Private values do not count, a non-REA is untouched, and a
    missing property does nothing.
  - `DerivedSubjectWriter::inSync`.
  - The job with two writers: it skips when all are in sync, flushes once, and counts failures.
  - The controller action, the ACL, the configuration view button and `Module::deriveSeal`.
- **Container harness** (`test/container/rea-seal-check.php`, rollback only). Inside a transaction that
  is always rolled back, it creates a REA through the API:
  - with CC BY-SA, a creator and a rights holder, and checks the seal;
  - then a governance edit that sets BY-NC, and checks the seal is gone;
  - then a hand-written value, which is replaced;
  - then a batch `clear_property_values` on the rights holder.

  It runs `ResyncDerivedValues::run` twice inside the transaction: the second run reports 0 changed.
- `make lint`, `make test` and `make test-js` pass, and the coverage gate stays at 90 % or more.

## Addendum 1 (2026-12-06, asked by the owner): the seal in the drawer, derived fields locked

After trying the seal, the owner asked for two things: show it in the module's drawer, and stop the
native item form from offering the field as editable, so that only the module sets it.

- **Drawer, «Gobernanza» area.** Under the governance fields, a read-only line «Sello REA:» says
  «Recurso educativo abierto», or «Sin sello: …» with what is missing, or «Pendiente: …» when the
  stored seal disagrees with the rule (a REA that has not been saved or resynced since the rule
  changed). `ReaSeal::missing()` gives the reasons in a fixed order: no public licence, a licence that
  is not open, no public author, no public rights holder. `ReaSeal::status()` compares the rule with
  what is stored. `ReaSealState::of()` reads them from the item representation with the writer's rule
  (only public values count), and `GovernanceService::read()` carries it as `seal`, so the governance
  apply answer repaints the line after a save (`sealLine()` in `core/governanceModel.js`, the same
  text as the phtml).
- **Native item form.** `asset/js/derived-lock.js`, loaded on the item add and edit forms for every
  role (global_admin included: no one may set a derived value by hand), shows the seal
  (`schema:additionalType`) and the stage subject (`lrmi:educationalAlignment`, TASK-076) read only:
  no add, remove, visibility or picker controls, the text inputs read only, a note saying the module
  computes the value, and the property hidden from the property selector. Only while the form's class
  is `lrmi:LearningResource`: another item may use `schema:additionalType` by hand. Omeka builds the
  fields client-side and rebuilds them on a template change, so the lock re-applies on every mutation
  of `#properties` and on every class change. The server still decides: the writers overwrite the
  values whatever the form sends.
- **Tests.** `ReaSealTest` (missing, status), `ReaSealStateTest` (granted, missing, private values,
  stale), `governanceModel.test.js` (`sealLine`), `derivedLock.test.js` (lock, idempotence, the click
  guard, unlock on a class change) and `ModuleRuntimeTest` (the script for every role).

## Addendum 2 (2026-12-06, asked by the owner): the seal icon and the seal filter

- **Icon.** `view/oer-manager/common/rea-seal-icon.phtml` draws the seal as an inline SVG rosette with a
  check, in the `--oer-ok` colour, named and titled with the seal's label. The master table shows it in
  the row's actions, next to the workflow and AI badges, when the row stores the seal
  (`ReaSealState::stored()`, from the values the row already holds: no query per row). The drawer's
  header shows it with the label; it is always rendered, hidden when absent, and `governance.js`
  toggles it after a save from the answer's `seal.stored`. The icon follows what is stored, as the
  public site shows it; the «Sello REA» line keeps saying what is missing or pending.
- **Filter.** The module's advanced search has «Sello REA»: con sello (`eq`) or sin sello (`neq`, which
  includes a REA with no `schema:additionalType`) on `schema:additionalType` = the label
  (`MasterViewQuery::SEAL_FILTERS`). It has its chip («Con sello», «Sin sello»; an unknown value makes
  none) and travels hidden through the quick filter bar like the other advanced filters.
- **Tests.** `ReaSealStateTest` (stored), `MasterViewQueryTest` (the filter), `ModuleRuntimeTest` (the
  chip). Checked read only on the dev instance: of 74 REA, «con sello» returns the one that has it and
  «sin sello» the other 73.
- **Update (owner, same day): the table's icon lives in the Licence column.** The seal is derived
  mainly from the licence, so `ColumnType\Licence` appends the icon to its cell when the row stores the
  seal, instead of the row's title actions. The Licence column is one of the table's default columns.
  After a governance save, `governance.js` shows or hides the icon in that cell with the licence it
  repaints. If a curator removes the column, the table shows no icon; the drawer and the filter still do.
