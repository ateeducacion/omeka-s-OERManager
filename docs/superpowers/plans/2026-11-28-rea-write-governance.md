# REA write governance Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Make the visibility and every write of a governed REA follow the curation workflow, on every Omeka write path, without touching Omeka's core, IsolatedSites or the database schema (TASK-078, TASK-079).

**Architecture:**
- **One pure policy.** `ReaWritePolicy` answers, for every write, by the REA's stored state and the actor's role. A pure predicate, `GovernedRea`, says which items are governed.
- **Four layers ask that policy:**
  1. a Laminas ACL assertion on the module's two roles, so Omeka's own buttons and every `authorize()` follow the policy;
  2. an `api.hydrate.pre` and `api.delete.pre` gate for every role;
  3. an `api.hydrate.post` guard for changes that need the state before and after the write;
  4. the existing detection warnings.
- **One per-item scope.** `WorkflowScope` lets workflow transitions, and nothing else, change status and visibility.

**Tech Stack:** PHP 8.4, Omeka S 4.2 (Laminas MVC, Laminas ACL, Doctrine ORM and DBAL), PHPUnit 11 on the host with the stubs in `test/stubs`, plain ES modules with `node --test`, and PHP container harnesses under `test/container/`.

**Spec:** `docs/superpowers/specs/2026-11-27-rea-write-governance-design.md`. The owner approved it on 2026-11-28 with the recommended defaults D1–D8.

## Global Constraints

- Target PHP 8.4. Namespace `OERManager`. Views go under `view/oer-manager/`.
- No custom Doctrine tables (NFR-002). Use native RDF values and settings. Never patch Omeka's core or IsolatedSites.
- Keep the owner's Makefile unchanged. Run on the host: `make lint` (PSR-12), `make test` (PHPUnit), `make test-js`. Do not introduce PHPStan or Psalm.
- Docs, comments and commit messages in English. UI copy in Spanish, marked `// @translate` or wrapped in `$translate()`. The repository has no `.po` files, so the Spanish msgid is the text.
- Commit messages end with the plain line `Written with Claude Opus 5.5.` No `Co-Authored-By` trailer.
- Container harnesses write only to a disposable fixture of the development stack, as real non-administrator users with REA roles. Never check a role as `global_admin`.
- Never log secrets or values. Refusals log user id, role class, item id, action and code.
- **Laminas ACL keeps one rule per (role, resource, privilege)** (spec F12). Never add an ACL rule on `site_editor`, `editor`, `author`, `reviewer`, `site_admin` or `researcher`. Add rules only on `rea_proponente` and `rea_curador`.
- Governed REA (spec §4): `governed = class lrmi:LearningResource AND (in the REA site OR has curation:status)`, evaluated on the stored state or the hydrated state. When the REA site is unset or missing, the class alone decides.

## Review Focus

1. **A native batch edit or batch delete that mixes REA and other items:** the REA are skipped and the other items are applied (Omeka's `continueOnError`). Pinned in Task 6 (`testGateRefusesOneItemWithoutTouchingOthers`) and Task 12 (harness row 24).
2. **The native add form's default `o:is_public = 1` for a proposer:** the REA is created private, not refused. Pinned in Task 7 (`testCreateByProposerIsNormalisedToPrivate`).
3. **One write that removes the class and the REA site of a proposer's draft:** refused as `leave`. Pinned in Task 7 (`testProposerCannotLeaveByDroppingClassAndSiteAtOnce`).
4. **A nested write during a transition, on another item:** no scope bypass leaks. Pinned in Task 3 (`testScopeCoversOnlyItsItem`) and Task 7 (`testScopeOfAnotherItemDoesNotRelaxVisibility`).
5. **IsolatedSites and core rules intact after `ReaAcl::register`:** pinned in Task 5 (`testRegisterAddsNoRuleOnInheritedRoles`) and in the Task 12 harness (row 23: a `site_editor` of another site still edits their own learning resource).

---

## File structure

| File | Responsibility |
| --- | --- |
| `src/Service/Workflow/GovernedRea.php` (new) | Pure predicate: is this class, sites and status combination governed? |
| `src/Service/Workflow/ReaState.php` (new) | Immutable stored state of one item: id, class, sites, status, public, owner. Derives the workflow state. |
| `src/Service/Workflow/Actor.php` (new) | Role class (`admin`, `curator`, `proposer`, `other`) and user id of the current identity. |
| `src/Service/Workflow/ReaWritePolicy.php` (new) | Pure matrix of spec §5: `denial(action, state, actor)`, messages. |
| `src/Service/Workflow/WorkflowScope.php` (new) | Per-request, per-item trusted scope for transitions. |
| `src/Service/Workflow/ReaStateReader.php` (new) | Reads `ReaState` from the database by item or media id. Memoised per request, with `forget()`. |
| `src/Service/Workflow/StatusGuard.php` (modify) | Drop its own depth counter. `rejects()` takes `$scoped`. |
| `src/Service/Workflow/WorkflowService.php` (modify) | Runs transitions inside `WorkflowScope`. New `withdraw()`. |
| `src/Service/Workflow/WorkflowStatus.php` (modify) | `canWithdraw()`. `available()` gains `canWithdraw`. |
| `src/Service/ReaSite.php` (modify) | `governingSiteId()`: the configured site id when it exists, else null. |
| `src/Permissions/ReaWriteAssertion.php` (new) | Layer 1: Laminas assertion for `update`/`delete` on Item and Media. |
| `src/Permissions/ReaAcl.php` (modify) | Registers the layer-1 deny rules on the two REA roles. Adds `withdraw-proposal`. |
| `src/Listener/ReaWriteGate.php` (new) | Layer 2: `api.hydrate.pre` and `api.delete.pre` on Item and Media. |
| `src/Listener/ReaWriteGuard.php` (new) | Layer 3: `api.hydrate.post` on Item and Media. |
| `src/Listener/GovernedSearch.php` (new) | `api.search.query` on ItemAdapter: the `oermanager_governed` search key. |
| `Module.php` (modify) | Wires the listeners. Native-page notice. Visibility lock script. Batch notice. |
| `config/module.config.php` (modify) | Factories for the new services and listeners. |
| `src/Controller/Admin/IndexController.php` (modify) | `withdrawProposalAction`; `setVisibilityAction` skips governed REA. |
| `src/Service/MasterViewQuery.php`, `src/Service/Stats/CatalogSnapshot.php` (modify) | Search with `oermanager_governed`. |
| `view/oer-manager/common/workflow-actions.phtml`, `view/oer-manager/admin/index/my-proposals.phtml`, `view/oer-manager/admin/index/index.phtml` (modify) | «Retirar propuesta»; visibility batch buttons removed. |
| `asset/js/governed-lock.js` (new), `asset/js/ui/visibility.js` (modify) | Lock the visibility control on native forms; report skipped REA. |
| `test/stubs/Omeka/Permissions/Acl.php` (modify) | Assertions, entity resources and rule replacement, with Laminas semantics. |
| `test/stubs/Omeka/Api/Exception/PermissionDeniedException.php`, `test/stubs/Laminas/Permissions/Acl/Assertion/AssertionInterface.php` (new) | Host contracts. |
| `test/container/rea-write-check.php` (new) | Container verification of every write path × state × actor. |
| `docs/decisions/0026-rea-write-governance.md` (new), `docs/backlog.md`, `docs/traceability.md`, `docs/project-memory.md`, spec status | Governance closure. |

---

### Task 0: Read-only spike (S0)

Closes the facts the spec leaves to verify. No code. The output is a new section §17 «Spike results» appended to the spec.

**Files:**
- Modify: `docs/superpowers/specs/2026-11-27-rea-write-governance-design.md` (append §17)

- [ ] **Step 1: Public media of private REA in the development catalogue.** Inside the Omeka container, run a read-only query with Omeka's own connection, so no credentials are printed:

```bash
docker exec omeka-s-moduletemplate-omekas-1 php -r '
require "/var/www/html/bootstrap.php";
$app = Omeka\Mvc\Application::init(require "/var/www/html/application/config/application.config.php");
$c = $app->getServiceManager()->get("Omeka\Connection");
echo $c->fetchOne("SELECT COUNT(*) FROM media m JOIN resource rm ON rm.id = m.id JOIN resource ri ON ri.id = m.item_id
 JOIN resource_class rc ON rc.id = ri.resource_class_id JOIN vocabulary v ON v.id = rc.vocabulary_id
 WHERE v.prefix = \"lrmi\" AND rc.local_name = \"LearningResource\" AND ri.is_public = 0 AND rm.is_public = 1"), PHP_EOL;'
```

Expected: a number. Record it in §17. It sizes the effect of the media derivation (Task 7) on existing data. The data is not rewritten (G5); each REA is normalised on its next save.

- [ ] **Step 2: SQL writers in installed modules.**

```bash
docker exec omeka-s-moduletemplate-omekas-1 sh -c 'cd /var/www/html/modules && grep -rln "INSERT INTO \(value\|item_site\|resource\)\|UPDATE resource\b\|DELETE FROM \(value\|item_site\|resource\)" BulkImport/src EasyAdmin/src CSVImport/src 2>/dev/null'
```

Expected: a list of files. In §17, record for each one whether it can write an item of class `lrmi:LearningResource` (read the surrounding function). These paths stay layer 4 only (spec §12).

- [ ] **Step 3: Native batch edit form event.**

```bash
docker exec omeka-s-moduletemplate-omekas-1 sh -c 'cd /var/www/html/application && grep -n "trigger(" view/omeka/admin/item/batch-edit.phtml view/omeka/admin/item/browse.phtml'
```

Expected: the event names, such as `view.batch_edit.before` and `view.browse.before`. Record the one Task 10 attaches to.

- [ ] **Step 4: Native form hook names and visibility markup.**

```bash
docker exec omeka-s-moduletemplate-omekas-1 sh -c 'cd /var/www/html/application && grep -n "trigger(" view/omeka/admin/item/add.phtml view/omeka/admin/item/edit.phtml view/omeka/admin/media/edit.phtml; sed -n 45,65p view/omeka/admin/item/form.phtml'
```

Expected:
- `view.add.before` and `view.edit.before` (item), and the media edit equivalent;
- the markup of the visibility toggle (hidden `o:is_public` input and its button).

Record both for Task 10.

- [ ] **Step 5: Production modules.** Copy the module list from the TASK-071 runbook draft, if it exists (`grep -rln "modules" docs/superpowers/specs/ | grep 071`). Otherwise write «pending TASK-071» in §17.

- [ ] **Step 6: Commit**

```bash
git add docs/superpowers/specs/2026-11-27-rea-write-governance-design.md
git commit -m "docs: spike results for REA write governance (S0)

Written with Claude Opus 5.5."
```

---

### Task 1: The governed-REA predicate and the stored state

**Files:**
- Create: `src/Service/Workflow/GovernedRea.php`, `src/Service/Workflow/ReaState.php`
- Test: `test/Service/Workflow/GovernedReaTest.php`, `test/Service/Workflow/ReaStateTest.php`

**Interfaces:**
- Produces:
  - `GovernedRea::CLASS_TERM = 'lrmi:LearningResource'`
  - `GovernedRea::is(?string $classTerm, array $siteIds, bool $hasStatus, ?int $reaSiteId): bool`
  - `final class ReaState` with readonly properties `?int $id`, `?string $classTerm`, `array $siteIds` (list<int>), `?string $status` (normalised via `WorkflowStatus::normalize`), `bool $isPublic`, `?int $ownerId`
  - `ReaState::none(): self` (an item that does not exist yet)
  - `ReaState::governed(?int $reaSiteId): bool`
  - `ReaState::state(): string` returning one of `ReaState::DRAFT`, `PROPOSED`, `REJECTED`, `PUBLISHED`, `OUT_OF_FLOW`, `DISCARDED`

- [ ] **Step 1: Write the failing tests**

`test/Service/Workflow/GovernedReaTest.php`:

```php
<?php

declare(strict_types=1);

namespace OERManager\Test\Service\Workflow;

use OERManager\Service\Workflow\GovernedRea;
use PHPUnit\Framework\TestCase;

/** Spec §4: class AND (REA site OR status); the class alone when no REA site. */
final class GovernedReaTest extends TestCase
{
    public function testLearningResourceInTheReaSiteIsGoverned(): void
    {
        $this->assertTrue(GovernedRea::is('lrmi:LearningResource', [5, 9], false, 9));
    }

    public function testLearningResourceOfAnotherSiteIsNotGoverned(): void
    {
        $this->assertFalse(GovernedRea::is('lrmi:LearningResource', [5], false, 9));
    }

    public function testAStatusKeepsAReaGovernedOutsideTheSite(): void
    {
        $this->assertTrue(GovernedRea::is('lrmi:LearningResource', [], true, 9));
    }

    public function testOtherClassesAreNeverGoverned(): void
    {
        $this->assertFalse(GovernedRea::is('schema:CreativeWork', [9], true, 9));
        $this->assertFalse(GovernedRea::is(null, [9], true, 9));
    }

    public function testWithoutReaSiteTheClassAloneDecides(): void
    {
        $this->assertTrue(GovernedRea::is('lrmi:LearningResource', [], false, null));
        $this->assertFalse(GovernedRea::is('dctype:Text', [], false, null));
    }
}
```

`test/Service/Workflow/ReaStateTest.php`:

```php
<?php

declare(strict_types=1);

namespace OERManager\Test\Service\Workflow;

use OERManager\Service\Workflow\ReaState;
use PHPUnit\Framework\TestCase;

final class ReaStateTest extends TestCase
{
    private static function s(?string $status, bool $public): ReaState
    {
        return new ReaState(1, 'lrmi:LearningResource', [9], $status, $public, 3);
    }

    public function testStatesFollowWorkflowStatus(): void
    {
        $this->assertSame(ReaState::DRAFT, self::s(null, false)->state());
        $this->assertSame(ReaState::PROPOSED, self::s('Propuesto', false)->state());
        $this->assertSame(ReaState::REJECTED, self::s('Rechazado', false)->state());
        $this->assertSame(ReaState::DISCARDED, self::s('Descartado', false)->state());
        $this->assertSame(ReaState::DISCARDED, self::s('Descartado', true)->state());
        $this->assertSame(ReaState::PUBLISHED, self::s('Publicado', true)->state());
        // Publicado but private is incoherent: still the curator's, like Publicado.
        $this->assertSame(ReaState::PUBLISHED, self::s('Publicado', false)->state());
        $this->assertSame(ReaState::OUT_OF_FLOW, self::s(null, true)->state());
        $this->assertSame(ReaState::OUT_OF_FLOW, self::s('Propuesto', true)->state());
    }

    public function testStatusIsNormalised(): void
    {
        $this->assertSame('Propuesto', (new ReaState(1, null, [], 'Propuesto', false, null))->status);
        $this->assertNull((new ReaState(1, null, [], '', false, null))->status);
    }

    public function testNoneIsNotGovernedAndHasNoId(): void
    {
        $none = ReaState::none();
        $this->assertNull($none->id);
        $this->assertFalse($none->governed(9));
        $this->assertFalse($none->governed(null));
    }

    public function testGovernedDelegatesToThePredicate(): void
    {
        $this->assertTrue(self::s(null, false)->governed(9));
        $this->assertFalse(self::s(null, false)->governed(4));
        $this->assertTrue(self::s('Propuesto', false)->governed(4));
    }
}
```

Before writing `testStatusIsNormalised`, read `WorkflowStatus::normalize()` (`src/Service/Workflow/WorkflowStatus.php:35`) and add one more assertion for a raw variant it accepts (case or spacing). Do not change `normalize()`.

- [ ] **Step 2: Run them and see them fail**

Run: `vendor/bin/phpunit -c test/phpunit.xml --filter 'GovernedReaTest|ReaStateTest'`
Expected: errors, `Class "OERManager\Service\Workflow\GovernedRea" not found`.

- [ ] **Step 3: Implement**

`src/Service/Workflow/GovernedRea.php`:

```php
<?php

declare(strict_types=1);

namespace OERManager\Service\Workflow;

/**
 * Which items the curation workflow governs (spec 2026-11-27 §4, ADR-0026):
 * learning resources of the REA site, plus any learning resource that has
 * entered the workflow (it carries `curation:status`, which only
 * WorkflowService and global_admin write), so a REA dropped from the site by
 * raw SQL stays governed. Without a REA site the class alone decides (fail
 * closed). Callers evaluate it on the stored and the hydrated state and
 * govern the write when either is governed.
 */
final class GovernedRea
{
    public const CLASS_TERM = 'lrmi:LearningResource';

    /** @param list<int> $siteIds */
    public static function is(?string $classTerm, array $siteIds, bool $hasStatus, ?int $reaSiteId): bool
    {
        if (self::CLASS_TERM !== $classTerm) {
            return false;
        }
        if (null === $reaSiteId) {
            return true;
        }
        return $hasStatus || in_array($reaSiteId, array_map('intval', $siteIds), true);
    }
}
```

`src/Service/Workflow/ReaState.php`:

```php
<?php

declare(strict_types=1);

namespace OERManager\Service\Workflow;

/** The stored state of one item, as the write policy reads it (spec §5.1). */
final class ReaState
{
    public const DRAFT = 'draft';
    public const PROPOSED = 'proposed';
    public const REJECTED = 'rejected';
    public const PUBLISHED = 'published';
    public const OUT_OF_FLOW = 'out_of_flow';
    public const DISCARDED = 'discarded';

    public readonly ?string $status;

    /** @var list<int> */
    public readonly array $siteIds;

    /** @param list<int> $siteIds */
    public function __construct(
        public readonly ?int $id,
        public readonly ?string $classTerm,
        array $siteIds,
        ?string $status,
        public readonly bool $isPublic,
        public readonly ?int $ownerId
    ) {
        $this->siteIds = array_values(array_map('intval', $siteIds));
        $this->status = WorkflowStatus::normalize($status);
    }

    public static function none(): self
    {
        return new self(null, null, [], null, false, null);
    }

    public function governed(?int $reaSiteId): bool
    {
        return null !== $this->id
            && GovernedRea::is($this->classTerm, $this->siteIds, null !== $this->status, $reaSiteId);
    }

    public function state(): string
    {
        return match (true) {
            WorkflowStatus::DISCARDED === $this->status => self::DISCARDED,
            WorkflowStatus::PUBLISHED === $this->status => self::PUBLISHED,
            $this->isPublic => self::OUT_OF_FLOW,
            WorkflowStatus::PROPOSED === $this->status => self::PROPOSED,
            WorkflowStatus::REJECTED === $this->status => self::REJECTED,
            default => self::DRAFT,
        };
    }
}
```

`governed()` needs an id because a never-saved item has no stored state. The guard (Task 7) builds the hydrated state of a create and calls `GovernedRea::is` directly.

- [ ] **Step 4: Run the tests and see them pass**

Run: `vendor/bin/phpunit -c test/phpunit.xml --filter 'GovernedReaTest|ReaStateTest'`
Expected: PASS, 9 tests.

- [ ] **Step 5: Commit**

```bash
git add src/Service/Workflow/GovernedRea.php src/Service/Workflow/ReaState.php test/Service/Workflow/GovernedReaTest.php test/Service/Workflow/ReaStateTest.php
git commit -m "feat: governed-REA predicate and stored state (TASK-079)

Written with Claude Opus 5.5."
```

---

### Task 2: The write policy

**Files:**
- Create: `src/Service/Workflow/Actor.php`, `src/Service/Workflow/ReaWritePolicy.php`
- Test: `test/Service/Workflow/ReaWritePolicyTest.php`

**Interfaces:**
- Consumes: `ReaState` (Task 1), `ReaAcl::PROPOSER`/`CURATOR`.
- Produces:
  - `final class Actor` with `ADMIN = 'admin'`, `CURATOR = 'curator'`, `PROPOSER = 'proposer'`, `OTHER = 'other'`, readonly `string $kind`, readonly `?int $userId`
  - `Actor::__construct(string $kind, ?int $userId)`
  - `Actor::fromRole(?string $role, ?int $userId): self`
  - `Actor::owns(ReaState $state): bool`
  - `ReaWritePolicy` action constants: `CREATE`, `EDIT`, `MEDIA`, `DELETE`, `VISIBILITY`, `OWNER`, `LEAVE`, `ENTER_PUBLIC`
  - code constants: `STATE`, `PROPOSED`, `NOT_OWNER`, `DISCARDED`, `ROLE`, `VISIBILITY_CODE`, `LEAVE_CODE`, `ENTER_PUBLIC_CODE`, `OWNER_CODE`, `DELETE_CODE`
  - `ReaWritePolicy::denial(string $action, ReaState $before, Actor $actor): ?string`
  - `ReaWritePolicy::message(?string $code): string`
  - `ReaWritePolicy::MESSAGES`

- [ ] **Step 1: Write the failing test**

`test/Service/Workflow/ReaWritePolicyTest.php`:

```php
<?php

declare(strict_types=1);

namespace OERManager\Test\Service\Workflow;

use OERManager\Service\Workflow\Actor;
use OERManager\Service\Workflow\ReaState;
use OERManager\Service\Workflow\ReaWritePolicy as P;
use OERManager\Service\Workflow\RecatalogRule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Spec §5.3: every cell of the matrix, and RecatalogRule agreeing with `edit`. */
final class ReaWritePolicyTest extends TestCase
{
    private const OWNER = 3;

    /** state => [status, isPublic] */
    private const STATES = [
        ReaState::DRAFT => [null, false],
        ReaState::PROPOSED => ['Propuesto', false],
        ReaState::REJECTED => ['Rechazado', false],
        ReaState::PUBLISHED => ['Publicado', true],
        ReaState::OUT_OF_FLOW => [null, true],
        ReaState::DISCARDED => ['Descartado', false],
    ];

    private static function rea(string $state): ReaState
    {
        [$status, $public] = self::STATES[$state];
        return new ReaState(10, 'lrmi:LearningResource', [9], $status, $public, self::OWNER);
    }

    private static function actor(string $kind, bool $own = true): Actor
    {
        return new Actor($kind, $own ? self::OWNER : 99);
    }

    /** Expected `edit`/`media` result per state: [own proposer, other proposer, curator, other role, admin]. */
    public static function editCells(): iterable
    {
        $expect = [
            ReaState::DRAFT => [null, P::NOT_OWNER, null, P::ROLE, null],
            ReaState::PROPOSED => [P::PROPOSED, P::NOT_OWNER, null, P::ROLE, null],
            ReaState::REJECTED => [null, P::NOT_OWNER, null, P::ROLE, null],
            ReaState::PUBLISHED => [P::STATE, P::NOT_OWNER, null, P::ROLE, null],
            ReaState::OUT_OF_FLOW => [P::STATE, P::NOT_OWNER, null, P::ROLE, null],
            ReaState::DISCARDED => [P::DISCARDED, P::DISCARDED, P::DISCARDED, P::ROLE, null],
        ];
        foreach ($expect as $state => [$own, $otherProposer, $curator, $other, $admin]) {
            foreach ([P::EDIT, P::MEDIA] as $action) {
                yield "$action $state own proposer" => [$action, $state, Actor::PROPOSER, true, $own];
                yield "$action $state other proposer" => [$action, $state, Actor::PROPOSER, false, $otherProposer];
                yield "$action $state curator" => [$action, $state, Actor::CURATOR, false, $curator];
                yield "$action $state other role" => [$action, $state, Actor::OTHER, true, $other];
                yield "$action $state admin" => [$action, $state, Actor::ADMIN, false, $admin];
            }
        }
    }

    #[DataProvider('editCells')]
    public function testEditAndMediaMatrix(string $action, string $state, string $kind, bool $own, ?string $code): void
    {
        $this->assertSame($code, P::denial($action, self::rea($state), self::actor($kind, $own)));
    }

    public function testDeleteOnlyOwnDraftForProposerAndNeverForCurator(): void
    {
        foreach (array_keys(self::STATES) as $state) {
            $proposer = P::denial(P::DELETE, self::rea($state), self::actor(Actor::PROPOSER));
            $this->assertSame(ReaState::DRAFT === $state ? null : P::DELETE_CODE, $proposer, $state);
            $this->assertSame(P::DELETE_CODE, P::denial(P::DELETE, self::rea($state), self::actor(Actor::CURATOR)));
            $this->assertSame(P::ROLE, P::denial(P::DELETE, self::rea($state), self::actor(Actor::OTHER)));
            $this->assertNull(P::denial(P::DELETE, self::rea($state), self::actor(Actor::ADMIN)));
        }
        $this->assertSame(
            P::NOT_OWNER,
            P::denial(P::DELETE, self::rea(ReaState::DRAFT), self::actor(Actor::PROPOSER, false))
        );
    }

    public function testVisibilityOwnerAndEnterPublicAreTheAdministratorsOnly(): void
    {
        $codes = [
            P::VISIBILITY => P::VISIBILITY_CODE,
            P::OWNER => P::OWNER_CODE,
            P::ENTER_PUBLIC => P::ENTER_PUBLIC_CODE,
        ];
        foreach ($codes as $action => $code) {
            foreach ([Actor::PROPOSER, Actor::CURATOR, Actor::OTHER] as $kind) {
                $this->assertSame($code, P::denial($action, self::rea(ReaState::DRAFT), self::actor($kind)), "$action $kind");
            }
            $this->assertNull(P::denial($action, self::rea(ReaState::DRAFT), self::actor(Actor::ADMIN)));
        }
    }

    public function testOnlyCuratorsAndAdministratorsLeaveGovernance(): void
    {
        $draft = self::rea(ReaState::DRAFT);
        $this->assertSame(P::LEAVE_CODE, P::denial(P::LEAVE, $draft, self::actor(Actor::PROPOSER)));
        $this->assertSame(P::LEAVE_CODE, P::denial(P::LEAVE, $draft, self::actor(Actor::OTHER)));
        $this->assertNull(P::denial(P::LEAVE, $draft, self::actor(Actor::CURATOR)));
        $this->assertNull(P::denial(P::LEAVE, $draft, self::actor(Actor::ADMIN)));
    }

    public function testCreateIsForReaRolesAndAdministrators(): void
    {
        $none = ReaState::none();
        $this->assertNull(P::denial(P::CREATE, $none, self::actor(Actor::PROPOSER)));
        $this->assertNull(P::denial(P::CREATE, $none, self::actor(Actor::CURATOR)));
        $this->assertNull(P::denial(P::CREATE, $none, self::actor(Actor::ADMIN)));
        $this->assertSame(P::ROLE, P::denial(P::CREATE, $none, self::actor(Actor::OTHER)));
    }

    public function testActorFromRole(): void
    {
        $this->assertSame(Actor::ADMIN, Actor::fromRole('global_admin', 1)->kind);
        $this->assertSame(Actor::CURATOR, Actor::fromRole('rea_curador', 1)->kind);
        $this->assertSame(Actor::PROPOSER, Actor::fromRole('rea_proponente', 1)->kind);
        foreach (['site_admin', 'editor', 'site_editor', 'reviewer', 'author', 'researcher', null] as $role) {
            $this->assertSame(Actor::OTHER, Actor::fromRole($role, null)->kind, (string) $role);
        }
    }

    /** Spec §5.3: RecatalogRule is the `edit` column for the two REA roles (allowed versus refused). */
    public function testRecatalogRuleAgreesWithEdit(): void
    {
        foreach (array_keys(self::STATES) as $state) {
            $rea = self::rea($state);
            foreach ([[Actor::PROPOSER, 'rea_proponente'], [Actor::CURATOR, 'rea_curador']] as [$kind, $role]) {
                foreach ([true, false] as $own) {
                    $policy = P::denial(P::EDIT, $rea, self::actor($kind, $own));
                    $rule = RecatalogRule::denial($rea->status, $rea->isPublic, RecatalogRule::profile($role), $own, true);
                    $this->assertSame(null === $policy, null === $rule, "$state $role own=" . (int) $own);
                }
            }
        }
    }

    public function testEveryCodeHasASpanishMessage(): void
    {
        $codes = [P::STATE, P::PROPOSED, P::NOT_OWNER, P::DISCARDED, P::ROLE, P::VISIBILITY_CODE,
            P::LEAVE_CODE, P::ENTER_PUBLIC_CODE, P::OWNER_CODE, P::DELETE_CODE];
        foreach ($codes as $code) {
            $this->assertNotSame('', P::message($code), $code);
        }
        $this->assertSame('', P::message(null));
    }
}
```

Check how the existing tests declare data providers (`grep -rn "DataProvider\|@dataProvider" test | head -3`), and use the same style.

- [ ] **Step 2: Run it and see it fail**

Run: `vendor/bin/phpunit -c test/phpunit.xml --filter ReaWritePolicyTest`
Expected: errors, `Class "OERManager\Service\Workflow\Actor" not found`.

- [ ] **Step 3: Implement**

`src/Service/Workflow/Actor.php`:

```php
<?php

declare(strict_types=1);

namespace OERManager\Service\Workflow;

use OERManager\Permissions\ReaAcl;

/** Who writes, as the write policy sees it (spec §5.1). No identity is `other` (fail closed). */
final class Actor
{
    public const ADMIN = 'admin';
    public const CURATOR = 'curator';
    public const PROPOSER = 'proposer';
    public const OTHER = 'other';

    public function __construct(public readonly string $kind, public readonly ?int $userId)
    {
    }

    public static function fromRole(?string $role, ?int $userId): self
    {
        $kind = match ($role) {
            'global_admin' => self::ADMIN,
            ReaAcl::CURATOR => self::CURATOR,
            ReaAcl::PROPOSER => self::PROPOSER,
            default => self::OTHER,
        };
        return new self($kind, $userId);
    }

    public function owns(ReaState $state): bool
    {
        return null !== $this->userId && $state->ownerId === $this->userId;
    }
}
```

`src/Service/Workflow/ReaWritePolicy.php`:

```php
<?php

declare(strict_types=1);

namespace OERManager\Service\Workflow;

/**
 * Who may write a governed REA, by workflow state and role, whatever the
 * path (spec 2026-11-27 §5, ADR-0026). Pure: the ACL assertion, the write
 * gate, the write guard and the module's screens all ask it, so the UI never
 * offers what the server refuses. Callers decide whether the item is
 * governed (GovernedRea) and whether a transition's scope covers it.
 */
final class ReaWritePolicy
{
    public const CREATE = 'create';
    public const EDIT = 'edit';
    public const MEDIA = 'media';
    public const DELETE = 'delete';
    public const VISIBILITY = 'visibility';
    public const OWNER = 'owner';
    public const LEAVE = 'leave';
    public const ENTER_PUBLIC = 'enter-public';

    public const STATE = 'state';
    public const PROPOSED = 'proposed';
    public const NOT_OWNER = 'not_owner';
    public const DISCARDED = 'discarded';
    public const ROLE = 'role';
    public const VISIBILITY_CODE = 'visibility';
    public const LEAVE_CODE = 'leave';
    public const ENTER_PUBLIC_CODE = 'enter_public';
    public const OWNER_CODE = 'owner';
    public const DELETE_CODE = 'delete';

    /** @var array<string, string> */
    public const MESSAGES = [
        self::STATE => 'Este REA está en revisión o publicado: solo el equipo curador puede cambiarlo.', // @translate
        self::PROPOSED => 'Has propuesto este REA. Si necesitas cambiarlo, retira la propuesta.', // @translate
        self::NOT_OWNER => 'Solo puedes cambiar los REA de los que eres propietario.', // @translate
        self::DISCARDED => 'REA descartado: no se puede cambiar hasta reabrirlo.', // @translate
        self::ROLE => 'Este REA sigue el flujo de curación: solo lo cambian los perfiles REA.', // @translate
        // phpcs:ignore Generic.Files.LineLength.TooLong -- one msgid for the catalogue
        self::VISIBILITY_CODE => 'La visibilidad de un REA la decide el flujo de curación: usa «Confirmar y publicar» o «Despublicar».', // @translate
        self::LEAVE_CODE => 'Solo el equipo curador puede quitar a un REA su clase o el sitio REA.', // @translate
        // phpcs:ignore Generic.Files.LineLength.TooLong -- one msgid for the catalogue
        self::ENTER_PUBLIC_CODE => 'Un ítem público no puede pasar a ser REA: hazlo privado antes, o pídeselo a un administrador.', // @translate
        self::OWNER_CODE => 'Solo un administrador puede cambiar el propietario de un REA.', // @translate
        self::DELETE_CODE => 'Solo puedes eliminar tus REA en borrador; los demás se descartan.', // @translate
    ];

    public static function denial(string $action, ReaState $before, Actor $actor): ?string
    {
        if (Actor::ADMIN === $actor->kind) {
            return null;
        }
        return match ($action) {
            self::CREATE => Actor::OTHER === $actor->kind ? self::ROLE : null,
            self::EDIT, self::MEDIA => self::edit($before, $actor),
            self::DELETE => self::delete($before, $actor),
            self::VISIBILITY => self::VISIBILITY_CODE,
            self::OWNER => self::OWNER_CODE,
            self::ENTER_PUBLIC => self::ENTER_PUBLIC_CODE,
            self::LEAVE => Actor::CURATOR === $actor->kind ? null : self::LEAVE_CODE,
            default => self::ROLE,
        };
    }

    public static function message(?string $code): string
    {
        return null === $code ? '' : (self::MESSAGES[$code] ?? '');
    }

    private static function edit(ReaState $before, Actor $actor): ?string
    {
        if (Actor::OTHER === $actor->kind) {
            return self::ROLE;
        }
        $state = $before->state();
        if (ReaState::DISCARDED === $state) {
            return self::DISCARDED;
        }
        if (Actor::CURATOR === $actor->kind) {
            return null;
        }
        if (!$actor->owns($before)) {
            return self::NOT_OWNER;
        }
        return match ($state) {
            ReaState::DRAFT, ReaState::REJECTED => null,
            ReaState::PROPOSED => self::PROPOSED,
            default => self::STATE,
        };
    }

    private static function delete(ReaState $before, Actor $actor): ?string
    {
        if (Actor::OTHER === $actor->kind) {
            return self::ROLE;
        }
        if (Actor::CURATOR === $actor->kind) {
            return self::DELETE_CODE;
        }
        if (!$actor->owns($before)) {
            return self::NOT_OWNER;
        }
        return ReaState::DRAFT === $before->state() ? null : self::DELETE_CODE;
    }
}
```

- [ ] **Step 4: Run it and see it pass**

Run: `vendor/bin/phpunit -c test/phpunit.xml --filter ReaWritePolicyTest`
Expected: PASS, 60 data cells plus 7 tests.

- [ ] **Step 5: Commit**

```bash
git add src/Service/Workflow/Actor.php src/Service/Workflow/ReaWritePolicy.php test/Service/Workflow/ReaWritePolicyTest.php
git commit -m "feat: REA write policy by workflow state and role (TASK-079)

Written with Claude Opus 5.5."
```

---

### Task 3: The per-item workflow scope

**Files:**
- Create: `src/Service/Workflow/WorkflowScope.php`
- Modify:
  - `src/Service/Workflow/StatusGuard.php`: remove `$depth` and `run()`; `rejects()` gains `bool $scoped`
  - `src/Service/Workflow/WorkflowService.php`: constructor takes `WorkflowScope`
  - `Module.php::guardWorkflowValues()`: passes the scope
  - `config/module.config.php`: the invokable next to `StatusGuard` and the `WorkflowService` factory
- Test:
  - `test/Service/Workflow/WorkflowScopeTest.php` (new)
  - `test/Service/Workflow/StatusGuardTest.php`, `test/Service/Workflow/WorkflowServiceTest.php` and `test/ModuleRuntimeTest.php::testStatusGuardListenerRejectsHandMadeWorkflowValues` (adapt)

**Interfaces:**
- Produces:
  - `final class WorkflowScope`
  - `WorkflowScope::run(int $itemId, callable $write): mixed`
  - `WorkflowScope::covers(?int $itemId): bool`
  - `StatusGuard::rejects(array $before, array $after, bool $isLearningResource, ?string $role, bool $scoped): bool`
  - `WorkflowService::__construct(ApiManager $api, CurationWriter $writer, WorkflowScope $scope = new WorkflowScope())`

- [ ] **Step 1: Write the failing test**

`test/Service/Workflow/WorkflowScopeTest.php`:

```php
<?php

declare(strict_types=1);

namespace OERManager\Test\Service\Workflow;

use OERManager\Service\Workflow\WorkflowScope;
use PHPUnit\Framework\TestCase;

final class WorkflowScopeTest extends TestCase
{
    public function testScopeCoversOnlyItsItem(): void
    {
        $scope = new WorkflowScope();
        $seen = $scope->run(7, fn () => [$scope->covers(7), $scope->covers(8), $scope->covers(null)]);
        $this->assertSame([true, false, false], $seen);
        $this->assertFalse($scope->covers(7));
    }

    public function testNestedScopesOfTheSameItemUnwind(): void
    {
        $scope = new WorkflowScope();
        $scope->run(7, function () use ($scope): void {
            $scope->run(7, fn () => null);
            $this->assertTrue($scope->covers(7));
        });
        $this->assertFalse($scope->covers(7));
    }

    public function testScopeIsClosedAfterAnException(): void
    {
        $scope = new WorkflowScope();
        try {
            $scope->run(7, fn () => throw new \RuntimeException('write failed'));
        } catch (\RuntimeException) {
        }
        $this->assertFalse($scope->covers(7));
    }

    public function testRunReturnsTheWriteResult(): void
    {
        $this->assertSame('ok', (new WorkflowScope())->run(1, fn () => 'ok'));
    }
}
```

In `test/Service/Workflow/StatusGuardTest.php`:
- replace each `$guard->run(...)` scope test with the equivalent `rejects(..., true)` assertion;
- add `false` as the fifth argument to every other `rejects(...)` call;
- add:

```php
    public function testAScopedChangePasses(): void
    {
        $after = ['curation:status' => [self::v('Publicado', [], self::stamp())]];
        $this->assertFalse((new StatusGuard())->rejects($this->before(), $after, true, 'rea_curador', true));
        $this->assertTrue((new StatusGuard())->rejects($this->before(), $after, true, 'rea_curador', false));
    }
```

- [ ] **Step 2: Run it and see it fail**

Run: `vendor/bin/phpunit -c test/phpunit.xml --filter 'WorkflowScopeTest|StatusGuardTest'`
Expected: errors, `Class "OERManager\Service\Workflow\WorkflowScope" not found`.

- [ ] **Step 3: Implement**

`src/Service/Workflow/WorkflowScope.php`:

```php
<?php

declare(strict_types=1);

namespace OERManager\Service\Workflow;

/**
 * The trusted scope of a workflow transition (spec §7): inside run($id), the
 * write guards accept changes of the workflow values and of the visibility of
 * THAT item only, so a nested write to another item gets no bypass. One
 * shared instance per request (service manager).
 */
final class WorkflowScope
{
    /** @var array<int, int> item id => depth */
    private array $open = [];

    public function run(int $itemId, callable $write): mixed
    {
        $this->open[$itemId] = ($this->open[$itemId] ?? 0) + 1;
        try {
            return $write();
        } finally {
            if (0 === --$this->open[$itemId]) {
                unset($this->open[$itemId]);
            }
        }
    }

    public function covers(?int $itemId): bool
    {
        return null !== $itemId && isset($this->open[$itemId]);
    }
}
```

In `StatusGuard`:
- remove `private int $depth`, `run()` and its `@template` docblock;
- update the class docblock: «Accepted changes come only from WorkflowService, inside WorkflowScope for that item, or from `global_admin`»;
- change the first lines of `rejects()` to the version below.

```php
    public function rejects(array $before, array $after, bool $isLearningResource, ?string $role, bool $scoped): bool
    {
        if (!$isLearningResource || $scoped) {
            return false;
        }
        // … the rest of the existing body unchanged …
```

In `WorkflowService`:
- replace `private readonly StatusGuard $guard = new StatusGuard()` with `private readonly WorkflowScope $scope = new WorkflowScope()`;
- in `transition()`, replace the guarded commit with the line below.

```php
        $this->scope->run((int) $item->id(), fn () => $this->writer->commit((int) $item->id(), $clear, $data));
```

In `Module::guardWorkflowValues()`, replace the `rejects(...)` condition with:

```php
        $scope = $services->get(Service\Workflow\WorkflowScope::class);
        $entityId = null === $entity->getId() ? null : (int) $entity->getId();
        $isRea = $isLearningResource || $wasLearningResource;
        if ($guard->rejects($before, $after, $isRea, $identity?->getRole(), $scope->covers($entityId))) {
```

In `config/module.config.php`:
- add `Service\Workflow\WorkflowScope::class => Service\Workflow\WorkflowScope::class,` next to the `StatusGuard` invokable;
- in the `WorkflowService` factory, pass `$container->get(Service\Workflow\WorkflowScope::class)` instead of the `StatusGuard`.

Adapt `WorkflowServiceTest` wherever it builds the service with a `StatusGuard`: pass `new WorkflowScope()`. In `ModuleRuntimeTest::testStatusGuardListenerRejectsHandMadeWorkflowValues`, make the service-locator stub answer `WorkflowScope::class` with a shared `new WorkflowScope()`.

- [ ] **Step 4: Run the whole suite**

Run: `make test`
Expected: PASS. Behaviour is unchanged: the baseline of `main` plus the new tests.

- [ ] **Step 5: Commit**

```bash
git add src/Service/Workflow/WorkflowScope.php src/Service/Workflow/StatusGuard.php src/Service/Workflow/WorkflowService.php Module.php config/module.config.php test/Service/Workflow test/ModuleRuntimeTest.php
git commit -m "refactor: workflow transitions run in a per-item scope (TASK-078)

Written with Claude Opus 5.5."
```

---

### Task 4: Reading the stored state

**Files:**
- Create: `src/Service/Workflow/ReaStateReader.php`
- Modify: `src/Service/ReaSite.php` (add `governingSiteId()`), `config/module.config.php` (factory)
- Test: `test/Service/Workflow/ReaStateReaderTest.php`; a `governingSiteId` test next to the existing `ReaSite` tests (find them with `grep -rln "new ReaSite\|ReaSite(" test`)

**Interfaces:**
- Consumes: `ReaState` (Task 1).
- Produces:
  - `ReaStateReader::__construct(object $connection)`, where `$connection` is a Doctrine DBAL connection (only `fetchAssociative` and `fetchFirstColumn` are used)
  - `ReaStateReader::item(int $itemId): ReaState` (`ReaState::none()` when the item does not exist)
  - `ReaStateReader::itemOfMedia(int $mediaId): ReaState`
  - `ReaStateReader::forget(int $itemId): void`
  - `ReaSite::governingSiteId(): ?int`
- `ReaStateReader` and `ReaSite` are not `final`, so tests can stub them, as `ReaSite`'s own docblock asks.

- [ ] **Step 1: Write the failing test**

`test/Service/Workflow/ReaStateReaderTest.php`:

```php
<?php

declare(strict_types=1);

namespace OERManager\Test\Service\Workflow;

use OERManager\Service\Workflow\ReaStateReader;
use PHPUnit\Framework\TestCase;

final class ReaStateReaderTest extends TestCase
{
    /** A connection fake: item 10 (owner 3, public, Propuesto, sites 9 and 4) and its media 20. */
    private function connection(array &$calls): object
    {
        return new class ($calls) {
            public function __construct(private array &$calls)
            {
            }

            public function fetchAssociative(string $sql, array $params = []): array|false
            {
                $this->calls[] = 'row';
                if (str_contains($sql, 'FROM media')) {
                    return 20 === $params[0] ? ['item_id' => 10] : false;
                }
                return 10 === $params[0]
                    ? ['id' => 10, 'is_public' => 1, 'owner_id' => 3, 'class' => 'lrmi:LearningResource', 'status' => 'Propuesto']
                    : false;
            }

            public function fetchFirstColumn(string $sql, array $params = []): array
            {
                $this->calls[] = 'sites';
                return 10 === $params[0] ? ['9', '4'] : [];
            }
        };
    }

    public function testReadsTheStoredItem(): void
    {
        $calls = [];
        $state = (new ReaStateReader($this->connection($calls)))->item(10);
        $this->assertSame(10, $state->id);
        $this->assertSame('lrmi:LearningResource', $state->classTerm);
        $this->assertSame([9, 4], $state->siteIds);
        $this->assertSame('Propuesto', $state->status);
        $this->assertTrue($state->isPublic);
        $this->assertSame(3, $state->ownerId);
    }

    public function testMissingItemIsNone(): void
    {
        $calls = [];
        $this->assertNull((new ReaStateReader($this->connection($calls)))->item(11)->id);
    }

    public function testMediaResolvesToItsItem(): void
    {
        $calls = [];
        $this->assertSame(10, (new ReaStateReader($this->connection($calls)))->itemOfMedia(20)->id);
        $this->assertNull((new ReaStateReader($this->connection($calls)))->itemOfMedia(21)->id);
    }

    public function testReadsAreMemoisedUntilForgotten(): void
    {
        $calls = [];
        $reader = new ReaStateReader($this->connection($calls));
        $reader->item(10);
        $reader->item(10);
        $this->assertSame(['row', 'sites'], $calls);
        $reader->forget(10);
        $reader->item(10);
        $this->assertSame(['row', 'sites', 'row', 'sites'], $calls);
    }
}
```

For `ReaSite::governingSiteId()`, reuse the API and settings fakes the existing `ReaSite` tests use, and test three cases:
- the setting `'9'` with site 9 readable gives `9`;
- the setting `'9'` with `read` throwing gives `null`;
- an empty setting gives `null`;
- additionally, a second call does not read the site again.

- [ ] **Step 2: Run it and see it fail**

Run: `vendor/bin/phpunit -c test/phpunit.xml --filter 'ReaStateReaderTest|ReaSite'`
Expected: errors, class not found and undefined method `governingSiteId`.

- [ ] **Step 3: Implement**

`src/Service/Workflow/ReaStateReader.php`:

```php
<?php

declare(strict_types=1);

namespace OERManager\Service\Workflow;

/**
 * The stored state of an item, read from the database (spec §5.1): in
 * api.hydrate.post the entity already holds the request's values, so the
 * policy never reads "before" from it. Memoised per request (the ACL
 * assertion runs once per row in the admin browse); the write guard forgets
 * an item after hydrating it. Not final so the listener tests can stub it.
 */
class ReaStateReader
{
    private const ITEM_SQL = <<<'SQL'
        SELECT r.id, r.is_public, r.owner_id, CONCAT(cv.prefix, ':', rc.local_name) AS class,
            (SELECT v.value FROM value v
                JOIN property p ON p.id = v.property_id
                JOIN vocabulary pv ON pv.id = p.vocabulary_id
                WHERE v.resource_id = r.id AND pv.prefix = 'curation' AND p.local_name = 'status'
                ORDER BY v.id LIMIT 1) AS status
        FROM resource r
        JOIN item i ON i.id = r.id
        LEFT JOIN resource_class rc ON rc.id = r.resource_class_id
        LEFT JOIN vocabulary cv ON cv.id = rc.vocabulary_id
        WHERE r.id = ?
        SQL;

    private const SITES_SQL = 'SELECT site_id FROM item_site WHERE item_id = ? ORDER BY site_id';

    private const MEDIA_SQL = 'SELECT item_id FROM media WHERE id = ?';

    /** @var array<int, ReaState> */
    private array $items = [];

    public function __construct(private readonly object $connection)
    {
    }

    public function item(int $itemId): ReaState
    {
        if (isset($this->items[$itemId])) {
            return $this->items[$itemId];
        }
        $row = $this->connection->fetchAssociative(self::ITEM_SQL, [$itemId]);
        if (false === $row) {
            return ReaState::none();
        }
        $sites = array_map('intval', $this->connection->fetchFirstColumn(self::SITES_SQL, [$itemId]));
        return $this->items[$itemId] = new ReaState(
            (int) $row['id'],
            null === $row['class'] ? null : (string) $row['class'],
            $sites,
            null === $row['status'] ? null : (string) $row['status'],
            (bool) $row['is_public'],
            null === $row['owner_id'] ? null : (int) $row['owner_id']
        );
    }

    public function itemOfMedia(int $mediaId): ReaState
    {
        $row = $this->connection->fetchAssociative(self::MEDIA_SQL, [$mediaId]);
        return false === $row || null === $row['item_id'] ? ReaState::none() : $this->item((int) $row['item_id']);
    }

    public function forget(int $itemId): void
    {
        unset($this->items[$itemId]);
    }
}
```

In `ReaSite`, add a cache field and the method:

```php
    private ?bool $governingExists = null;

    /**
     * The REA site the write governance anchors to (spec §4): the configured
     * id when that site exists, null otherwise, so the class alone decides.
     * Read once per request: the ACL assertion asks on every row.
     */
    public function governingSiteId(): ?int
    {
        $siteId = $this->siteId();
        if (null === $siteId) {
            return null;
        }
        $this->governingExists ??= $this->exists($siteId);
        return $this->governingExists ? $siteId : null;
    }
```

In `config/module.config.php`:

```php
            Service\Workflow\ReaStateReader::class => fn ($container) => new Service\Workflow\ReaStateReader(
                $container->get('Omeka\Connection')
            ),
```

- [ ] **Step 4: Run them and see them pass**

Run: `vendor/bin/phpunit -c test/phpunit.xml --filter 'ReaStateReaderTest|ReaSite'`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add src/Service/Workflow/ReaStateReader.php src/Service/ReaSite.php config/module.config.php test/Service
git commit -m "feat: read a REA's stored state for the write policy (TASK-079)

Written with Claude Opus 5.5."
```

---

### Task 5: Layer 1, the ACL assertion

**Files:**
- Create:
  - `src/Permissions/ReaWriteAssertion.php`
  - `test/stubs/Laminas/Permissions/Acl/Assertion/AssertionInterface.php`
  - `test/Permissions/ReaWriteAssertionTest.php`
- Modify:
  - `test/stubs/Omeka/Permissions/Acl.php`
  - `src/Permissions/ReaAcl.php`
  - `Module.php`, at the place `ReaAcl::register($acl)` is called (`grep -n "ReaAcl::register" Module.php`)
  - `config/module.config.php`
  - `test/Permissions/ReaAclTest.php`

**Interfaces:**
- Consumes: `ReaStateReader::item/itemOfMedia` (Task 4), `ReaSite::governingSiteId` (Task 4), `WorkflowScope::covers` (Task 3), `ReaWritePolicy::denial` and `Actor` (Task 2).
- Produces:
  - `ReaWriteAssertion::__construct(ReaStateReader $reader, ReaSite $reaSite, WorkflowScope $scope, \Closure $actor)`, where `$actor` is `fn (): Actor`, resolved on every call and never captured at registration
  - `ReaWriteAssertion::assert($acl, $role = null, $resource = null, $privilege = null): bool`, which returns true when the write is REFUSED (Laminas: a deny rule applies when its assertion is true)
  - `ReaAcl::WRITE_RESOURCES = ['Omeka\Entity\Item', 'Omeka\Entity\Media']`
  - `ReaAcl::register(object $acl, ?ReaWriteAssertion $assertion = null): void`

- [ ] **Step 1: Extend the ACL stub, with Laminas semantics**

Create `test/stubs/Laminas/Permissions/Acl/Assertion/AssertionInterface.php`:

```php
<?php

namespace Laminas\Permissions\Acl\Assertion;

interface AssertionInterface
{
    public function assert($acl, $role = null, $resource = null, $privilege = null);
}
```

In `test/stubs/Omeka/Permissions/Acl.php`:
- **store the assertion** in each rule: `[$type, $roles, $resources, $privileges, $assert]`, with `allow()` and `deny()` passing `$assert` through;
- **replace rules** in `rule()` (spec F12): before appending, remove any earlier rule whose roles, resources and privileges are exactly the same;
- **resolve object resources** in `lookup()`: use `getResourceId()` when the object has it, else its class. Pass the object to the assertion, and skip a matched rule whose assertion returns false. The parents lookup is unchanged.

```php
    private function lookup(string $role, $resource, $privilege): ?string
    {
        $resourceId = is_object($resource)
            ? (method_exists($resource, 'getResourceId') ? $resource->getResourceId() : get_class($resource))
            : $resource;
        $found = null;
        foreach ($this->rules as [$type, $roles, $resources, $privileges, $assert]) {
            if (
                (null === $roles || in_array($role, $roles, true))
                && (null === $resources || in_array($resourceId, $resources, true))
                && (null === $privileges || in_array($privilege, $privileges, true))
                && (null === $assert || $assert->assert($this, $role, $resource, $privilege))
            ) {
                $found = $type;
            }
        }
        if (null !== $found) {
            return $found;
        }
        foreach ($this->roles[$role] as $parent) {
            $result = $this->lookup($parent, $resource, $privilege);
            if (null !== $result) {
                return $result;
            }
        }
        return null;
    }
```

Add a read-only inspector for tests:

```php
    /** @return list<array{0:string, 1:list<string>|null, 2:list<string>|null, 3:list<string>|null}> rules naming $role */
    public function rulesNaming(string $role): array
    {
        return array_values(array_map(
            fn (array $r) => array_slice($r, 0, 4),
            array_filter($this->rules, fn (array $r) => null !== $r[1] && in_array($role, $r[1], true))
        ));
    }
```

Update the stub's class docblock to say it now follows Laminas on assertions and rule replacement.

Run `make test`.
Expected: PASS, the same count as after Task 4: the stub change breaks nothing.

- [ ] **Step 2: Write the failing tests**

`test/Permissions/ReaWriteAssertionTest.php`:

```php
<?php

declare(strict_types=1);

namespace OERManager\Test\Permissions;

use OERManager\Permissions\ReaAcl;
use OERManager\Permissions\ReaWriteAssertion;
use OERManager\Service\ReaSite;
use OERManager\Service\Workflow\Actor;
use OERManager\Service\Workflow\ReaState;
use OERManager\Service\Workflow\ReaStateReader;
use OERManager\Service\Workflow\WorkflowScope;
use Omeka\Permissions\Acl;
use PHPUnit\Framework\TestCase;

/** Layer 1 (spec §9.2): Omeka's own buttons and authorize() follow the policy. */
final class ReaWriteAssertionTest extends TestCase
{
    private Actor $actor;

    private WorkflowScope $scope;

    /** @var array<int, ReaState> item id => state; media id = item id + 100 */
    private array $states = [];

    private static function entity(string $resourceId, int $id): object
    {
        return new class ($resourceId, $id) {
            public function __construct(private string $resourceId, private int $id)
            {
            }

            public function getId(): int
            {
                return $this->id;
            }

            public function getResourceId(): string
            {
                return $this->resourceId;
            }
        };
    }

    private function acl(): Acl
    {
        $this->scope = new WorkflowScope();
        $reader = $this->createStub(ReaStateReader::class);
        $reader->method('item')->willReturnCallback(fn (int $id) => $this->states[$id] ?? ReaState::none());
        $reader->method('itemOfMedia')->willReturnCallback(fn (int $id) => $this->states[$id - 100] ?? ReaState::none());
        $site = $this->createStub(ReaSite::class);
        $site->method('governingSiteId')->willReturn(9);
        $acl = Acl::core();
        $acl->addRole('site_editor', 'editor');
        $acl->allow('editor', ReaAcl::WRITE_RESOURCES, ['update', 'delete']);
        ReaAcl::register($acl, new ReaWriteAssertion($reader, $site, $this->scope, fn () => $this->actor));
        return $acl;
    }

    private static function rea(?string $status, bool $public, int $owner = 3, array $sites = [9]): ReaState
    {
        return new ReaState(10, 'lrmi:LearningResource', $sites, $status, $public, $owner);
    }

    public function testProposerCannotUpdateTheirProposedRea(): void
    {
        $acl = $this->acl();
        $this->actor = new Actor(Actor::PROPOSER, 3);
        $this->states[10] = self::rea('Propuesto', false);
        $this->assertFalse($acl->isAllowed('rea_proponente', self::entity('Omeka\Entity\Item', 10), 'update'));
        $this->assertFalse($acl->isAllowed('rea_proponente', self::entity('Omeka\Entity\Media', 110), 'update'));
    }

    public function testProposerUpdatesTheirDraftThroughTheInheritedRules(): void
    {
        $acl = $this->acl();
        $this->actor = new Actor(Actor::PROPOSER, 3);
        $this->states[10] = self::rea(null, false);
        $this->assertTrue($acl->isAllowed('rea_proponente', self::entity('Omeka\Entity\Item', 10), 'update'));
        $this->assertTrue($acl->isAllowed('rea_proponente', self::entity('Omeka\Entity\Item', 10), 'delete'));
    }

    public function testNotGovernedItemsAreLeftToTheInheritedRules(): void
    {
        $acl = $this->acl();
        $this->actor = new Actor(Actor::PROPOSER, 3);
        $this->states[10] = new ReaState(10, 'lrmi:LearningResource', [4], null, true, 99);
        $this->assertTrue($acl->isAllowed('rea_proponente', self::entity('Omeka\Entity\Item', 10), 'update'));
    }

    public function testTheTransitionScopeLiftsTheDenial(): void
    {
        $acl = $this->acl();
        $this->actor = new Actor(Actor::PROPOSER, 3);
        $this->states[10] = self::rea('Propuesto', false);
        $allowed = $this->scope->run(
            10,
            fn () => $acl->isAllowed('rea_proponente', self::entity('Omeka\Entity\Item', 10), 'update')
        );
        $this->assertTrue($allowed);
    }

    public function testCuratorCannotDeleteButEditsPublished(): void
    {
        $acl = $this->acl();
        $this->actor = new Actor(Actor::CURATOR, 5);
        $this->states[10] = self::rea('Publicado', true);
        $this->assertTrue($acl->isAllowed('rea_curador', self::entity('Omeka\Entity\Item', 10), 'update'));
        $this->assertFalse($acl->isAllowed('rea_curador', self::entity('Omeka\Entity\Item', 10), 'delete'));
    }

    public function testClassLevelChecksAreNotDenied(): void
    {
        $acl = $this->acl();
        $this->actor = new Actor(Actor::PROPOSER, 3);
        $this->assertTrue($acl->isAllowed('rea_proponente', 'Omeka\Entity\Item', 'update'));
    }

    public function testRegisterAddsNoRuleOnInheritedRoles(): void
    {
        $acl = $this->acl();
        foreach (['site_editor', 'editor', 'author', 'reviewer', 'site_admin', 'researcher'] as $role) {
            foreach ($acl->rulesNaming($role) as [, , $resources]) {
                if ('editor' === $role) {
                    continue; // the allow this test itself set up, standing for the core's
                }
                $this->assertEmpty(
                    array_intersect((array) $resources, ReaAcl::WRITE_RESOURCES),
                    "ReaAcl must not replace a rule of $role on Item/Media (spec F12)"
                );
            }
        }
        // And the core-like allow of editor is still the one the test set.
        $this->assertTrue($acl->isAllowed('editor', self::entity('Omeka\Entity\Item', 10), 'update'));
    }
}
```

- [ ] **Step 3: Run them and see them fail**

Run: `vendor/bin/phpunit -c test/phpunit.xml --filter ReaWriteAssertionTest`
Expected: errors, `Class "OERManager\Permissions\ReaWriteAssertion" not found`.

- [ ] **Step 4: Implement**

`src/Permissions/ReaWriteAssertion.php`:

```php
<?php

declare(strict_types=1);

namespace OERManager\Permissions;

use Laminas\Permissions\Acl\Assertion\AssertionInterface;
use OERManager\Service\ReaSite;
use OERManager\Service\Workflow\Actor;
use OERManager\Service\Workflow\ReaState;
use OERManager\Service\Workflow\ReaStateReader;
use OERManager\Service\Workflow\ReaWritePolicy;
use OERManager\Service\Workflow\WorkflowScope;

/**
 * Layer 1 of the REA write governance (spec §9.2): a DENY rule on the two REA
 * roles for update/delete on Item and Media, whose assertion is true when the
 * write policy refuses. When it allows, the rule does not apply and Laminas
 * continues with the role's parents (site_editor → IsolatedSites → editor),
 * so nothing granted today is widened. Omeka asks the ACL with the entity in
 * its original state (AbstractEntityAdapter::authorize), so the stored state
 * is the right input; views asking userIsAllowed($item, 'update') hide their
 * buttons with the same answer.
 */
final class ReaWriteAssertion implements AssertionInterface
{
    /** @param \Closure(): Actor $actor */
    public function __construct(
        private readonly ReaStateReader $reader,
        private readonly ReaSite $reaSite,
        private readonly WorkflowScope $scope,
        private readonly \Closure $actor
    ) {
    }

    public function assert($acl, $role = null, $resource = null, $privilege = null)
    {
        if (!is_object($resource) || !in_array($privilege, ['update', 'delete'], true)) {
            return false;
        }
        $id = method_exists($resource, 'getId') ? $resource->getId() : null;
        if (null === $id) {
            return false;
        }
        $resourceId = method_exists($resource, 'getResourceId') ? $resource->getResourceId() : get_class($resource);
        [$action, $state] = match ($resourceId) {
            'Omeka\Entity\Item' => [
                'delete' === $privilege ? ReaWritePolicy::DELETE : ReaWritePolicy::EDIT,
                $this->reader->item((int) $id),
            ],
            'Omeka\Entity\Media' => [ReaWritePolicy::MEDIA, $this->reader->itemOfMedia((int) $id)],
            default => [null, ReaState::none()],
        };
        if (null === $action || !$state->governed($this->reaSite->governingSiteId()) || $this->scope->covers($state->id)) {
            return false;
        }
        return null !== ReaWritePolicy::denial($action, $state, ($this->actor)());
    }
}
```

In `ReaAcl`:
- add `public const WRITE_RESOURCES = ['Omeka\Entity\Item', 'Omeka\Entity\Media'];`;
- change the signature to `public static function register(object $acl, ?ReaWriteAssertion $assertion = null): void`;
- at the end of `register()`, add:

```php
        // ADR-0026 layer 1: only on the module's roles, which hold no rule of
        // their own on these resources; a rule on site_editor or editor would
        // replace IsolatedSites' or the core's (one rule per triple, spec F12).
        if (null !== $assertion) {
            $acl->deny([self::PROPOSER, self::CURATOR], self::WRITE_RESOURCES, ['update', 'delete'], $assertion);
        }
```

In `Module.php`, where `ReaAcl::register($acl)` is called, pass the assertion:

```php
        ReaAcl::register($acl, $services->get(Permissions\ReaWriteAssertion::class));
```

Read the surrounding code first, and use the variable name the method has for the service manager. The `$actor` closure resolves the identity on every call, so it works even though the ACL is built at bootstrap, before login.

In `config/module.config.php`, add a shared actor helper at the top of the file's return array. If the file is a single `return [...]`, put a `$actor = static fn ($container) => …;` line before it:

```php
$actor = static fn ($container): \Closure => function () use ($container): \OERManager\Service\Workflow\Actor {
    $identity = $container->get('Omeka\AuthenticationService')->getIdentity();
    return \OERManager\Service\Workflow\Actor::fromRole(
        $identity ? (string) $identity->getRole() : null,
        $identity ? (int) $identity->getId() : null
    );
};
```

and the factory:

```php
            Permissions\ReaWriteAssertion::class => fn ($container) => new Permissions\ReaWriteAssertion(
                $container->get(Service\Workflow\ReaStateReader::class),
                $container->get(Service\ReaSite::class),
                $container->get(Service\Workflow\WorkflowScope::class),
                $actor($container)
            ),
```

`ModuleConfigTest` may assert the file is a plain array. Check with `grep -n "require\|include" test/ModuleConfigTest.php`, and adapt it if needed.

In `test/Permissions/ReaAclTest.php`, add a test: with a `ReaWriteAssertion` stub (`$this->createStub(ReaWriteAssertion::class)` does not work on a final class, so build a real one from stubs as in `ReaWriteAssertionTest`), `rulesNaming('site_editor')` holds no rule on `WRITE_RESOURCES`, and the existing controller matrix is unchanged.

- [ ] **Step 5: Run the tests and see them pass**

Run: `vendor/bin/phpunit -c test/phpunit.xml --filter 'ReaWriteAssertionTest|ReaAclTest|ModuleConfigTest|ModuleRuntimeTest'`
Expected: PASS.

- [ ] **Step 6: Commit**

```bash
git add src/Permissions test/Permissions test/stubs Module.php config/module.config.php test/ModuleConfigTest.php
git commit -m "feat: Omeka's ACL follows the REA write policy for the REA roles (TASK-079)

Written with Claude Opus 5.5."
```

---

### Task 6: Layer 2, the write gate for every role

**Files:**
- Create:
  - `src/Listener/ReaWriteGate.php`
  - `test/Listener/ReaWriteGateTest.php`
  - `test/stubs/Omeka/Api/Exception/PermissionDeniedException.php`
  - `test/stubs/Omeka/Api/Request.php` (check first with `find test/stubs -name Request.php`)
- Modify: `Module.php::attachListeners()`, `config/module.config.php`, `test/ModuleRuntimeTest.php::testLifecycleAclAndListenerContracts`

**Interfaces:**
- Consumes: `ReaStateReader` (Task 4), `ReaSite::governingSiteId`, `WorkflowScope::covers`, `ReaWritePolicy`, `Actor`.
- Produces:
  - `ReaWriteGate::__construct(ReaStateReader $reader, ReaSite $reaSite, WorkflowScope $scope, \Closure $actor, ?object $logger = null)`
  - `ReaWriteGate::beforeHydrate(object $event): void`
  - `ReaWriteGate::beforeDelete(object $event): void`
  - Both throw `Omeka\Api\Exception\PermissionDeniedException` with the policy message.
  - Stubs:
    - `Omeka\Api\Exception\PermissionDeniedException extends \RuntimeException`
    - `Omeka\Api\Request` with constants `CREATE = 'create'`, `UPDATE = 'update'`, `DELETE = 'delete'`, `__construct(string $operation, string $resource, array $content = [], ?int $id = null)`, `getOperation()`, `getResource()`, `getId()`, `getContent()` and `getValue(string $key, $default = null)`

- [ ] **Step 1: Write the stubs and the failing test**

`test/stubs/Omeka/Api/Exception/PermissionDeniedException.php`:

```php
<?php

namespace Omeka\Api\Exception;

class PermissionDeniedException extends \RuntimeException
{
}
```

`test/stubs/Omeka/Api/Request.php`, only if absent:

```php
<?php

namespace Omeka\Api;

class Request
{
    public const CREATE = 'create';
    public const UPDATE = 'update';
    public const DELETE = 'delete';

    public function __construct(
        private string $operation,
        private string $resource,
        private array $content = [],
        private ?int $id = null
    ) {
    }

    public function getOperation(): string
    {
        return $this->operation;
    }

    public function getResource(): string
    {
        return $this->resource;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getContent(): array
    {
        return $this->content;
    }

    public function getValue(string $key, $default = null)
    {
        return $this->content[$key] ?? $default;
    }
}
```

`test/Listener/ReaWriteGateTest.php`:

```php
<?php

declare(strict_types=1);

namespace OERManager\Test\Listener;

use Laminas\EventManager\Event;
use OERManager\Listener\ReaWriteGate;
use OERManager\Service\ReaSite;
use OERManager\Service\Workflow\Actor;
use OERManager\Service\Workflow\ReaState;
use OERManager\Service\Workflow\ReaStateReader;
use OERManager\Service\Workflow\WorkflowScope;
use Omeka\Api\Exception\PermissionDeniedException;
use Omeka\Api\Request;
use PHPUnit\Framework\TestCase;

/** Layer 2 (spec §9.2): the same policy for every role, on hydrate.pre and delete.pre. */
final class ReaWriteGateTest extends TestCase
{
    private Actor $actor;

    /** @var array<int, ReaState> item id => state; media id = item id + 100 */
    private array $states = [];

    private WorkflowScope $scope;

    private function gate(): ReaWriteGate
    {
        $this->scope = new WorkflowScope();
        $reader = $this->createStub(ReaStateReader::class);
        $reader->method('item')->willReturnCallback(fn (int $id) => $this->states[$id] ?? ReaState::none());
        $reader->method('itemOfMedia')->willReturnCallback(fn (int $id) => $this->states[$id - 100] ?? ReaState::none());
        $site = $this->createStub(ReaSite::class);
        $site->method('governingSiteId')->willReturn(9);
        return new ReaWriteGate($reader, $site, $this->scope, fn () => $this->actor);
    }

    private static function entity(string $resourceId, ?int $id, ?int $itemId = null): object
    {
        return new class ($resourceId, $id, $itemId) {
            public function __construct(private string $resourceId, private ?int $id, private ?int $itemId)
            {
            }

            public function getResourceId(): string
            {
                return $this->resourceId;
            }

            public function getId(): ?int
            {
                return $this->id;
            }

            public function getItem(): ?object
            {
                return null === $this->itemId ? null : new class ($this->itemId) {
                    public function __construct(private int $id)
                    {
                    }

                    public function getId(): int
                    {
                        return $this->id;
                    }
                };
            }
        };
    }

    private static function hydrate(object $entity, string $operation, array $content = []): Event
    {
        return (new Event())
            ->setParam('entity', $entity)
            ->setParam('request', new Request($operation, 'items', $content));
    }

    private static function rea(?string $status, int $owner = 3, int $id = 10): ReaState
    {
        return new ReaState($id, 'lrmi:LearningResource', [9], $status, false, $owner);
    }

    public function testOtherRolesCannotEditAGovernedRea(): void
    {
        $gate = $this->gate();
        $this->actor = new Actor(Actor::OTHER, 50);
        $this->states[10] = self::rea(null);
        $this->expectException(PermissionDeniedException::class);
        $this->expectExceptionMessage('solo lo cambian los perfiles REA');
        $gate->beforeHydrate(self::hydrate(self::entity('Omeka\Entity\Item', 10), Request::UPDATE));
    }

    public function testGateRefusesOneItemWithoutTouchingOthers(): void
    {
        $gate = $this->gate();
        $this->actor = new Actor(Actor::OTHER, 50);
        $this->states[10] = self::rea('Propuesto');
        $this->states[11] = new ReaState(11, 'dctype:Text', [9], null, true, 50);
        $gate->beforeHydrate(self::hydrate(self::entity('Omeka\Entity\Item', 11), Request::UPDATE));
        $this->expectException(PermissionDeniedException::class);
        $gate->beforeHydrate(self::hydrate(self::entity('Omeka\Entity\Item', 10), Request::UPDATE));
    }

    public function testStandaloneMediaCreateIsDecidedOnTheTargetItem(): void
    {
        $gate = $this->gate();
        $this->actor = new Actor(Actor::PROPOSER, 3);
        $this->states[10] = self::rea('Propuesto');
        $this->expectException(PermissionDeniedException::class);
        $gate->beforeHydrate(self::hydrate(
            self::entity('Omeka\Entity\Media', null),
            Request::CREATE,
            ['o:item' => ['o:id' => 10]]
        ));
    }

    public function testNestedMediaOfANewItemAndNewItemsAreNotCheckedHere(): void
    {
        $gate = $this->gate();
        $this->actor = new Actor(Actor::OTHER, 50);
        $gate->beforeHydrate(self::hydrate(self::entity('Omeka\Entity\Media', null), Request::CREATE));
        $gate->beforeHydrate(self::hydrate(self::entity('Omeka\Entity\Item', null), Request::CREATE));
        $this->addToAssertionCount(1);
    }

    public function testDeleteOfAnotherProposersDraftIsRefused(): void
    {
        $gate = $this->gate();
        $this->actor = new Actor(Actor::PROPOSER, 4);
        $this->states[10] = self::rea(null);
        $this->expectException(PermissionDeniedException::class);
        $gate->beforeDelete((new Event())->setParam('request', new Request(Request::DELETE, 'items', [], 10)));
    }

    public function testMediaDeleteFollowsTheItemState(): void
    {
        $gate = $this->gate();
        $this->actor = new Actor(Actor::PROPOSER, 3);
        $this->states[10] = self::rea('Rechazado');
        $gate->beforeDelete((new Event())->setParam('request', new Request(Request::DELETE, 'media', [], 110)));
        $this->addToAssertionCount(1);
    }

    public function testScopeLetsTheTransitionWrite(): void
    {
        $gate = $this->gate();
        $this->actor = new Actor(Actor::PROPOSER, 3);
        $this->states[10] = self::rea('Propuesto');
        $this->scope->run(10, fn () => $gate->beforeHydrate(
            self::hydrate(self::entity('Omeka\Entity\Item', 10), Request::UPDATE)
        ));
        $this->addToAssertionCount(1);
    }

    public function testAdministratorPasses(): void
    {
        $gate = $this->gate();
        $this->actor = new Actor(Actor::ADMIN, 1);
        $this->states[10] = self::rea('Descartado');
        $gate->beforeHydrate(self::hydrate(self::entity('Omeka\Entity\Item', 10), Request::UPDATE));
        $this->addToAssertionCount(1);
    }
}
```

- [ ] **Step 2: Run it and see it fail**

Run: `vendor/bin/phpunit -c test/phpunit.xml --filter ReaWriteGateTest`
Expected: errors, `Class "OERManager\Listener\ReaWriteGate" not found`.

- [ ] **Step 3: Implement**

`src/Listener/ReaWriteGate.php`:

```php
<?php

declare(strict_types=1);

namespace OERManager\Listener;

use OERManager\Service\ReaSite;
use OERManager\Service\Workflow\Actor;
use OERManager\Service\Workflow\ReaState;
use OERManager\Service\Workflow\ReaStateReader;
use OERManager\Service\Workflow\ReaWritePolicy;
use OERManager\Service\Workflow\WorkflowScope;
use Omeka\Api\Exception\PermissionDeniedException;

/**
 * Layer 2 of the REA write governance (spec §9.2): the authoritative check,
 * for EVERY role, on api.hydrate.pre (create and update of items and media)
 * and api.delete.pre. Layer 1 mirrors it for the REA roles so Omeka's UI
 * hides what this refuses; other roles keep their ACL rules untouched (spec
 * F12) and are refused here. Creates of governed items are decided after
 * hydration (ReaWriteGuard), since nothing is governed before.
 */
final class ReaWriteGate
{
    /** @param \Closure(): Actor $actor */
    public function __construct(
        private readonly ReaStateReader $reader,
        private readonly ReaSite $reaSite,
        private readonly WorkflowScope $scope,
        private readonly \Closure $actor,
        private readonly ?object $logger = null
    ) {
    }

    public function beforeHydrate(object $event): void
    {
        $entity = $event->getParam('entity');
        $request = $event->getParam('request');
        if (!is_object($entity) || !is_object($request)) {
            return;
        }
        $resourceId = method_exists($entity, 'getResourceId') ? $entity->getResourceId() : get_class($entity);
        if ('Omeka\Entity\Item' === $resourceId && null !== $entity->getId()) {
            $this->check(ReaWritePolicy::EDIT, $this->reader->item((int) $entity->getId()));
            return;
        }
        if ('Omeka\Entity\Media' === $resourceId) {
            $state = $this->mediaItem($entity, $request);
            if (null !== $state) {
                $this->check(ReaWritePolicy::MEDIA, $state);
            }
        }
    }

    public function beforeDelete(object $event): void
    {
        $request = $event->getParam('request');
        if (!is_object($request) || null === $request->getId()) {
            return;
        }
        $id = (int) $request->getId();
        match ($request->getResource()) {
            'items' => $this->check(ReaWritePolicy::DELETE, $this->reader->item($id)),
            'media' => $this->check(ReaWritePolicy::MEDIA, $this->reader->itemOfMedia($id)),
            default => null,
        };
    }

    private function mediaItem(object $media, object $request): ?ReaState
    {
        if (null !== $media->getId()) {
            return $this->reader->itemOfMedia((int) $media->getId());
        }
        $item = method_exists($media, 'getItem') ? $media->getItem() : null;
        $itemId = $item?->getId() ?? ($request->getValue('o:item')['o:id'] ?? null);
        return null === $itemId ? null : $this->reader->item((int) $itemId);
    }

    private function check(string $action, ReaState $state): void
    {
        if (!$state->governed($this->reaSite->governingSiteId()) || $this->scope->covers($state->id)) {
            return;
        }
        $actor = ($this->actor)();
        $code = ReaWritePolicy::denial($action, $state, $actor);
        if (null === $code) {
            return;
        }
        $this->logger?->warn(sprintf(
            'OERManager: REA write refused (user %s, %s, item %d, %s, %s)',
            $actor->userId ?? '-',
            $actor->kind,
            (int) $state->id,
            $action,
            $code
        ));
        throw new PermissionDeniedException(ReaWritePolicy::message($code));
    }
}
```

In `Module::attachListeners()`, add:

```php
        // ADR-0026 layer 2: the write policy for every role, before hydration
        // (original state) and before deletion.
        foreach (['Omeka\Api\Adapter\ItemAdapter', 'Omeka\Api\Adapter\MediaAdapter'] as $adapter) {
            $sharedEventManager->attach($adapter, 'api.hydrate.pre', fn ($event) => $this->getServiceLocator()
                ->get(Listener\ReaWriteGate::class)->beforeHydrate($event));
            $sharedEventManager->attach($adapter, 'api.delete.pre', fn ($event) => $this->getServiceLocator()
                ->get(Listener\ReaWriteGate::class)->beforeDelete($event));
        }
```

`Listener\ReaWriteGate` resolves to `OERManager\Listener\ReaWriteGate` inside `Module.php`'s namespace.

In `config/module.config.php`, add the factory:

```php
            Listener\ReaWriteGate::class => fn ($container) => new Listener\ReaWriteGate(
                $container->get(Service\Workflow\ReaStateReader::class),
                $container->get(Service\ReaSite::class),
                $container->get(Service\Workflow\WorkflowScope::class),
                $actor($container),
                $container->get('Omeka\Logger')
            ),
```

Update `test/ModuleRuntimeTest.php::testLifecycleAclAndListenerContracts` to expect the four new attachments.

- [ ] **Step 4: Run the tests and see them pass**

Run: `vendor/bin/phpunit -c test/phpunit.xml --filter 'ReaWriteGateTest|ModuleRuntimeTest|ModuleConfigTest'`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add src/Listener/ReaWriteGate.php test/Listener test/stubs Module.php config/module.config.php test/ModuleRuntimeTest.php
git commit -m "feat: every write path asks the REA write policy before hydrating or deleting (TASK-079)

Written with Claude Opus 5.5."
```

---

### Task 7: Layer 3, the write guard (visibility, media, boundary, owner, REA site)

**Files:**
- Create: `src/Listener/ReaWriteGuard.php`, `test/Listener/ReaWriteGuardTest.php`
- Modify: `Module.php::attachListeners()`, `config/module.config.php`, `test/ModuleRuntimeTest.php`

**Interfaces:**
- Consumes: `ReaStateReader` (Task 4), `ReaSite::governingSiteId`, `WorkflowScope::covers`, `GovernedRea::is`, `ReaWritePolicy`, `Actor`, `StatusGuard::fromEntityValues` and `StatusGuard::term` (existing).
- Produces:
  - `ReaWriteGuard::__construct(ReaStateReader $reader, ReaSite $reaSite, WorkflowScope $scope, \Closure $actor, \Closure $siteReference, ?object $logger = null)`, where `$siteReference` is `fn (int $siteId): object`, a Doctrine reference to `Omeka\Entity\Site`
  - `ReaWriteGuard::afterHydrateItem(object $event): void`
  - `ReaWriteGuard::afterHydrateMedia(object $event): void`
  - Errors go to `$event->getParam('errorStore')->addError(key, message)`, with key `o:is_public`, `o:resource_class` or `o:owner`.

The guard runs in this fixed order (spec §9.2):
1. REA site on create;
2. create permission and create normalisation;
3. boundary (`leave`, `enter-public`);
4. visibility;
5. owner;
6. media derivation;
7. `forget()` of the item's memo.

- [ ] **Step 1: Write the failing test**

`test/Listener/ReaWriteGuardTest.php`:

```php
<?php

declare(strict_types=1);

namespace OERManager\Test\Listener;

use Laminas\EventManager\Event;
use OERManager\Listener\ReaWriteGuard;
use OERManager\Service\ReaSite;
use OERManager\Service\Workflow\Actor;
use OERManager\Service\Workflow\ReaState;
use OERManager\Service\Workflow\ReaStateReader;
use OERManager\Service\Workflow\WorkflowScope;
use Omeka\Api\Request;
use PHPUnit\Framework\TestCase;

/** Layer 3 (spec §6, §9.2): changes that need the stored and the hydrated state. */
final class ReaWriteGuardTest extends TestCase
{
    private Actor $actor;

    /** @var array<int, ReaState> */
    private array $states = [];

    private WorkflowScope $scope;

    /** @var list<array{0:string,1:string}> */
    private array $errors = [];

    /** A vocabulary member as StatusGuard::term() reads it. */
    private static function member(?string $term): ?object
    {
        if (null === $term) {
            return null;
        }
        [$prefix, $local] = explode(':', $term);
        return new class ($prefix, $local) {
            public function __construct(private string $prefix, private string $local)
            {
            }

            public function getVocabulary(): object
            {
                return new class ($this->prefix) {
                    public function __construct(private string $p)
                    {
                    }

                    public function getPrefix(): string
                    {
                        return $this->p;
                    }
                };
            }

            public function getLocalName(): string
            {
                return $this->local;
            }
        };
    }

    private static function site(int $id): object
    {
        return new class ($id) {
            public function __construct(private int $id)
            {
            }

            public function getId(): int
            {
                return $this->id;
            }
        };
    }

    /**
     * The hydrated item: class, sites (a collection indexed by id), workflow
     * values, visibility, owner and media.
     *
     * @param list<string> $statusTexts
     * @param list<bool> $mediaPublic
     */
    private static function entity(
        ?int $id,
        ?string $class,
        array $siteIds,
        array $statusTexts,
        bool $public,
        ?int $ownerId,
        array $mediaPublic = []
    ): object {
        $sites = new class (array_combine($siteIds, array_map([self::class, 'site'], $siteIds)) ?: []) implements \IteratorAggregate {
            public function __construct(private array $sites)
            {
            }

            public function containsKey($key): bool
            {
                return isset($this->sites[$key]);
            }

            public function set($key, $value): void
            {
                $this->sites[$key] = $value;
            }

            public function getIterator(): \ArrayIterator
            {
                ksort($this->sites);
                return new \ArrayIterator($this->sites);
            }
        };
        $values = array_map(fn (string $text) => new class (self::member('curation:status'), $text) {
            public function __construct(private object $property, private string $text)
            {
            }

            public function getProperty(): object
            {
                return $this->property;
            }

            public function getType(): string
            {
                return 'literal';
            }

            public function getValue(): string
            {
                return $this->text;
            }

            public function getUri(): ?string
            {
                return null;
            }

            public function getLang(): ?string
            {
                return null;
            }

            public function getValueResource(): ?object
            {
                return null;
            }

            public function isPublic(): bool
            {
                return false;
            }

            public function getValueAnnotation(): ?object
            {
                return null;
            }
        }, $statusTexts);
        $media = array_map(fn (bool $p) => new class ($p) {
            public function __construct(private bool $public)
            {
            }

            public function isPublic(): bool
            {
                return $this->public;
            }

            public function setIsPublic($public): void
            {
                $this->public = (bool) $public;
            }
        }, $mediaPublic);

        return new class ($id, self::member($class), $sites, $values, $public, $ownerId, $media) {
            public function __construct(
                private ?int $id,
                private ?object $class,
                private object $sites,
                private array $values,
                private bool $public,
                private ?int $ownerId,
                private array $media
            ) {
            }

            public function getId(): ?int
            {
                return $this->id;
            }

            public function getResourceClass(): ?object
            {
                return $this->class;
            }

            public function getSites(): object
            {
                return $this->sites;
            }

            public function getValues(): array
            {
                return $this->values;
            }

            public function isPublic(): bool
            {
                return $this->public;
            }

            public function setIsPublic($public): void
            {
                $this->public = (bool) $public;
            }

            public function getOwner(): ?object
            {
                return null === $this->ownerId ? null : new class ($this->ownerId) {
                    public function __construct(private int $id)
                    {
                    }

                    public function getId(): int
                    {
                        return $this->id;
                    }
                };
            }

            public function getMedia(): array
            {
                return $this->media;
            }

            /** @return list<int> */
            public function siteIds(): array
            {
                return array_map(fn ($s) => $s->getId(), array_values(iterator_to_array($this->sites)));
            }

            /** @return list<bool> */
            public function mediaVisibility(): array
            {
                return array_map(fn ($m) => $m->isPublic(), $this->media);
            }
        };
    }

    private function guard(?int $reaSite = 9): ReaWriteGuard
    {
        $this->scope = new WorkflowScope();
        $reader = $this->createStub(ReaStateReader::class);
        $reader->method('item')->willReturnCallback(fn (int $id) => $this->states[$id] ?? ReaState::none());
        $site = $this->createStub(ReaSite::class);
        $site->method('governingSiteId')->willReturn($reaSite);
        return new ReaWriteGuard($reader, $site, $this->scope, fn () => $this->actor, fn (int $id) => self::site($id));
    }

    private function hydrate(ReaWriteGuard $guard, object $entity, string $operation): void
    {
        $this->errors = [];
        $errors = &$this->errors;
        $store = new class ($errors) {
            public function __construct(private array &$errors)
            {
            }

            public function addError($key, $message): void
            {
                $this->errors[] = [(string) $key, (string) $message];
            }
        };
        $guard->afterHydrateItem((new Event())
            ->setParam('entity', $entity)
            ->setParam('request', new Request($operation, 'items'))
            ->setParam('errorStore', $store));
    }

    public function testCreateByProposerIsNormalisedToPrivate(): void
    {
        $this->actor = new Actor(Actor::PROPOSER, 3);
        $entity = self::entity(null, 'lrmi:LearningResource', [9], [], true, 3, [true, true]);
        $this->hydrate($this->guard(), $entity, Request::CREATE);
        $this->assertSame([], $this->errors);
        $this->assertFalse($entity->isPublic());
        $this->assertSame([false, false], $entity->mediaVisibility());
    }

    public function testCreateAddsTheReaSiteForReaRoles(): void
    {
        $this->actor = new Actor(Actor::CURATOR, 5);
        $entity = self::entity(null, 'lrmi:LearningResource', [4], [], false, 5);
        $this->hydrate($this->guard(), $entity, Request::CREATE);
        $this->assertSame([4, 9], $entity->siteIds());
    }

    public function testOtherRolesCannotCreateAGovernedRea(): void
    {
        $this->actor = new Actor(Actor::OTHER, 50);
        $this->hydrate($this->guard(), self::entity(null, 'lrmi:LearningResource', [9], [], false, 50), Request::CREATE);
        $this->assertSame('o:resource_class', $this->errors[0][0] ?? null);
    }

    public function testOtherSitesLearningResourcesAreUntouched(): void
    {
        $this->actor = new Actor(Actor::OTHER, 50);
        $entity = self::entity(null, 'lrmi:LearningResource', [4], [], true, 50, [true]);
        $this->hydrate($this->guard(), $entity, Request::CREATE);
        $this->assertSame([], $this->errors);
        $this->assertTrue($entity->isPublic());
        $this->assertSame([true], $entity->mediaVisibility());
    }

    public function testVisibilityChangeByHandIsRefusedEvenForCurators(): void
    {
        $this->actor = new Actor(Actor::CURATOR, 5);
        $this->states[10] = new ReaState(10, 'lrmi:LearningResource', [9], 'Propuesto', false, 3);
        $entity = self::entity(10, 'lrmi:LearningResource', [9], ['Propuesto'], true, 3);
        $this->hydrate($this->guard(), $entity, Request::UPDATE);
        $this->assertSame('o:is_public', $this->errors[0][0] ?? null);
    }

    public function testTheTransitionScopeChangesVisibilityAndMedia(): void
    {
        $this->actor = new Actor(Actor::CURATOR, 5);
        $this->states[10] = new ReaState(10, 'lrmi:LearningResource', [9], 'Propuesto', false, 3);
        $guard = $this->guard();
        $entity = self::entity(10, 'lrmi:LearningResource', [9], ['Publicado'], true, 3, [false]);
        $this->scope->run(10, fn () => $this->hydrate($guard, $entity, Request::UPDATE));
        $this->assertSame([], $this->errors);
        $this->assertSame([true], $entity->mediaVisibility());
    }

    public function testScopeOfAnotherItemDoesNotRelaxVisibility(): void
    {
        $this->actor = new Actor(Actor::CURATOR, 5);
        $this->states[10] = new ReaState(10, 'lrmi:LearningResource', [9], 'Propuesto', false, 3);
        $guard = $this->guard();
        $entity = self::entity(10, 'lrmi:LearningResource', [9], ['Propuesto'], true, 3);
        $this->scope->run(11, fn () => $this->hydrate($guard, $entity, Request::UPDATE));
        $this->assertSame('o:is_public', $this->errors[0][0] ?? null);
    }

    public function testProposerCannotLeaveByDroppingClassAndSiteAtOnce(): void
    {
        $this->actor = new Actor(Actor::PROPOSER, 3);
        $this->states[10] = new ReaState(10, 'lrmi:LearningResource', [9], null, false, 3);
        $this->hydrate($this->guard(), self::entity(10, 'dctype:Text', [], [], false, 3), Request::UPDATE);
        $this->assertSame('o:resource_class', $this->errors[0][0] ?? null);
    }

    public function testCuratorMayLeaveToUndoACataloguingMistake(): void
    {
        $this->actor = new Actor(Actor::CURATOR, 5);
        $this->states[10] = new ReaState(10, 'lrmi:LearningResource', [9], null, false, 3);
        $this->hydrate($this->guard(), self::entity(10, 'dctype:Text', [9], [], false, 3), Request::UPDATE);
        $this->assertSame([], $this->errors);
    }

    public function testAPublicItemCannotEnterGovernance(): void
    {
        $this->actor = new Actor(Actor::CURATOR, 5);
        $this->states[10] = new ReaState(10, 'dctype:Text', [9], null, true, 5);
        $this->hydrate($this->guard(), self::entity(10, 'lrmi:LearningResource', [9], [], true, 5), Request::UPDATE);
        $this->assertSame('o:resource_class', $this->errors[0][0] ?? null);
    }

    public function testOwnerChangeIsTheAdministratorsOnly(): void
    {
        $this->actor = new Actor(Actor::CURATOR, 5);
        $this->states[10] = new ReaState(10, 'lrmi:LearningResource', [9], 'Propuesto', false, 3);
        $entity = self::entity(10, 'lrmi:LearningResource', [9], ['Propuesto'], false, 5);
        $this->hydrate($this->guard(), $entity, Request::UPDATE);
        $this->assertSame('o:owner', $this->errors[0][0] ?? null);
    }

    public function testAdministratorMayCreateAPublicReaForTheImport(): void
    {
        $this->actor = new Actor(Actor::ADMIN, 1);
        $entity = self::entity(null, 'lrmi:LearningResource', [9], [], true, 1, [false]);
        $this->hydrate($this->guard(), $entity, Request::CREATE);
        $this->assertSame([], $this->errors);
        $this->assertTrue($entity->isPublic());
        $this->assertSame([true], $entity->mediaVisibility());
    }

    public function testWithoutReaSiteTheClassAloneGoverns(): void
    {
        $this->actor = new Actor(Actor::PROPOSER, 3);
        $entity = self::entity(null, 'lrmi:LearningResource', [], [], true, 3);
        $this->hydrate($this->guard(null), $entity, Request::CREATE);
        $this->assertFalse($entity->isPublic());
        $this->assertSame([], $entity->siteIds());
    }
}
```

The status fake carries the getters `StatusGuard::fromEntityValues` and `canonicalEntity` call (`getProperty`, `getType`, `getValue`, `getUri`, `getLang`, `getValueResource`, `isPublic`, `getValueAnnotation`). If `fromEntityValues` reads more, add the missing getters to the fake; do not change `StatusGuard`.

- [ ] **Step 2: Run it and see it fail**

Run: `vendor/bin/phpunit -c test/phpunit.xml --filter ReaWriteGuardTest`
Expected: errors, `Class "OERManager\Listener\ReaWriteGuard" not found`.

- [ ] **Step 3: Implement**

`src/Listener/ReaWriteGuard.php`:

```php
<?php

declare(strict_types=1);

namespace OERManager\Listener;

use OERManager\Service\ReaSite;
use OERManager\Service\Workflow\Actor;
use OERManager\Service\Workflow\GovernedRea;
use OERManager\Service\Workflow\ReaState;
use OERManager\Service\Workflow\ReaStateReader;
use OERManager\Service\Workflow\ReaWritePolicy;
use OERManager\Service\Workflow\StatusGuard;
use OERManager\Service\Workflow\WorkflowScope;

/**
 * Layer 3 of the REA write governance (spec §6, §9.2), on api.hydrate.post:
 * what needs the stored state AND the hydrated one. An error here makes
 * Omeka refresh the entity and refuse the write (AbstractEntityAdapter::
 * hydrateEntity); normalisations (born private, media following the item,
 * REA site on create) change the entity in place, like deriveSubject.
 */
final class ReaWriteGuard
{
    /**
     * @param \Closure(): Actor $actor
     * @param \Closure(int): object $siteReference
     */
    public function __construct(
        private readonly ReaStateReader $reader,
        private readonly ReaSite $reaSite,
        private readonly WorkflowScope $scope,
        private readonly \Closure $actor,
        private readonly \Closure $siteReference,
        private readonly ?object $logger = null
    ) {
    }

    public function afterHydrateItem(object $event): void
    {
        $entity = $event->getParam('entity');
        $request = $event->getParam('request');
        $errors = $event->getParam('errorStore');
        if (!is_object($entity) || !is_object($request) || !method_exists($entity, 'getSites')) {
            return;
        }
        $isCreate = 'create' === $request->getOperation();
        $id = null === $entity->getId() ? null : (int) $entity->getId();
        $before = null === $id ? ReaState::none() : $this->reader->item($id);
        $reaSiteId = $this->reaSite->governingSiteId();
        $actor = ($this->actor)();
        $class = StatusGuard::term($entity->getResourceClass());

        // 1. REA site on create (spec §9.3).
        if (
            $isCreate && null !== $reaSiteId && GovernedRea::CLASS_TERM === $class
            && in_array($actor->kind, [Actor::PROPOSER, Actor::CURATOR], true)
            && !$entity->getSites()->containsKey($reaSiteId)
        ) {
            $entity->getSites()->set($reaSiteId, ($this->siteReference)($reaSiteId));
        }

        $after = $this->hydrated($entity, $id, $class);
        $governedBefore = $before->governed($reaSiteId);
        $governedAfter = GovernedRea::is($after->classTerm, $after->siteIds, null !== $after->status, $reaSiteId);
        if (!$governedBefore && !$governedAfter) {
            return;
        }
        $scoped = $this->scope->covers($id);

        // 2. Create: permission, then born private (spec §6.1).
        if ($isCreate) {
            if ($this->refuse(ReaWritePolicy::CREATE, $before, $actor, $errors, 'o:resource_class', $id)) {
                return;
            }
            if (Actor::ADMIN !== $actor->kind && $entity->isPublic()) {
                $entity->setIsPublic(false);
            }
        }

        if (!$isCreate && !$scoped) {
            // 3. Boundary.
            if (
                $governedBefore && !$governedAfter
                && $this->refuse(ReaWritePolicy::LEAVE, $before, $actor, $errors, 'o:resource_class', $id)
            ) {
                return;
            }
            if (
                !$governedBefore && $before->isPublic
                && $this->refuse(ReaWritePolicy::ENTER_PUBLIC, $before, $actor, $errors, 'o:resource_class', $id)
            ) {
                return;
            }
            // 4. Visibility.
            if (
                $before->isPublic !== (bool) $entity->isPublic()
                && $this->refuse(ReaWritePolicy::VISIBILITY, $before, $actor, $errors, 'o:is_public', $id)
            ) {
                return;
            }
        }

        // 5. Owner.
        if (
            !$isCreate && $before->ownerId !== $after->ownerId
            && $this->refuse(ReaWritePolicy::OWNER, $before, $actor, $errors, 'o:owner', $id)
        ) {
            return;
        }

        // 6. Media follow the item (spec §6.2, D7).
        foreach ($entity->getMedia() as $media) {
            $media->setIsPublic((bool) $entity->isPublic());
        }

        // 7. The stored state changes with this write.
        if (null !== $id) {
            $this->reader->forget($id);
        }
    }

    public function afterHydrateMedia(object $event): void
    {
        $media = $event->getParam('entity');
        if (!is_object($media) || !method_exists($media, 'getItem')) {
            return;
        }
        $item = $media->getItem();
        if (!is_object($item) || null === $item->getId()) {
            return; // a new item: afterHydrateItem derives its media
        }
        $state = $this->reader->item((int) $item->getId());
        if ($state->governed($this->reaSite->governingSiteId())) {
            $media->setIsPublic($state->isPublic);
        }
    }

    private function hydrated(object $entity, ?int $id, ?string $class): ReaState
    {
        $siteIds = [];
        foreach ($entity->getSites() as $site) {
            $siteIds[] = (int) $site->getId();
        }
        $status = StatusGuard::fromEntityValues($entity->getValues())['curation:status'][0]['text'] ?? null;
        $owner = $entity->getOwner();
        return new ReaState($id, $class, $siteIds, $status, (bool) $entity->isPublic(), $owner ? (int) $owner->getId() : null);
    }

    private function refuse(string $action, ReaState $before, Actor $actor, ?object $errors, string $key, ?int $id): bool
    {
        $code = ReaWritePolicy::denial($action, $before, $actor);
        if (null === $code) {
            return false;
        }
        $this->logger?->warn(sprintf(
            'OERManager: REA write refused (user %s, %s, item %s, %s, %s)',
            $actor->userId ?? '-',
            $actor->kind,
            $id ?? 'new',
            $action,
            $code
        ));
        $errors?->addError($key, ReaWritePolicy::message($code));
        return true;
    }
}
```

**Notes for the implementer:**
- **Doctrine site collection.** Omeka's `getSites()` is a Doctrine `Collection` indexed by site id (`ItemAdapter::hydrate` uses `$sites->get($siteId)` and `->set($id, $site)`), so `containsKey()` and `set()` exist on it.
- **Media visibility on the media page.** A media update that layer 2 allows (a proposer's own Borrador) still has its visibility derived, so the media edit form's toggle has no effect. Task 10 locks it in the UI.
- **The workflow status after hydration.** `StatusGuard::fromEntityValues()` returns canonical arrays with the key `text`, so `['curation:status'][0]['text']` is the first status as hydrated.

In `Module::attachListeners()`, attach `afterHydrateItem` to `Omeka\Api\Adapter\ItemAdapter` and `afterHydrateMedia` to `Omeka\Api\Adapter\MediaAdapter`, on `api.hydrate.post`. Use the same lazy closure as Task 6, and place it **before** the existing `guardWorkflowValues` attachment.

In `config/module.config.php`:

```php
            Listener\ReaWriteGuard::class => fn ($container) => new Listener\ReaWriteGuard(
                $container->get(Service\Workflow\ReaStateReader::class),
                $container->get(Service\ReaSite::class),
                $container->get(Service\Workflow\WorkflowScope::class),
                $actor($container),
                fn (int $id) => $container->get('Omeka\EntityManager')->getReference(\Omeka\Entity\Site::class, $id),
                $container->get('Omeka\Logger')
            ),
```

Update `ModuleRuntimeTest::testLifecycleAclAndListenerContracts` with the two new attachments.

- [ ] **Step 4: Run the tests and see them pass**

Run: `vendor/bin/phpunit -c test/phpunit.xml --filter 'ReaWriteGuardTest|ModuleRuntimeTest'`, then `make test`.
Expected: PASS, with the whole suite green.

- [ ] **Step 5: Commit**

```bash
git add src/Listener/ReaWriteGuard.php test/Listener/ReaWriteGuardTest.php Module.php config/module.config.php test/ModuleRuntimeTest.php
git commit -m "feat: a REA's visibility, media, class, site and owner change only through the workflow (TASK-078, TASK-079)

Written with Claude Opus 5.5."
```

---

### Task 8: «Retirar propuesta»

**Files:**
- Modify:
  - `src/Service/Workflow/WorkflowStatus.php` (`canWithdraw`, `available`)
  - `src/Service/Workflow/WorkflowService.php` (`withdraw`)
  - `src/Controller/Admin/IndexController.php` (`withdrawProposalAction`, `myProposalsAction`)
  - `src/Permissions/ReaAcl.php` (`withdraw-proposal` for both roles)
  - `Module.php::addWorkflowActions()`
  - `view/oer-manager/common/workflow-actions.phtml`
  - `view/oer-manager/admin/index/my-proposals.phtml`
- Test:
  - `test/Service/Workflow/WorkflowStatusTest.php`
  - `test/Service/Workflow/WorkflowServiceTest.php`
  - `test/Controller/IndexControllerTest.php`
  - `test/Permissions/ReaAclTest.php`
  - `test/ModuleRuntimeTest.php`

**Interfaces:**
- Consumes: `WorkflowScope` (Task 3), `ReaWritePolicy` and `ReaState` (Tasks 1–2).
- Produces:
  - `WorkflowStatus::canWithdraw(?string $status): bool`
  - `available()` gains the key `canWithdraw`
  - `WorkflowService::withdraw(ItemRepresentation $item, string $contributor): array{updated:bool, status?:?string, error?:string}`
  - `WorkflowService::WITHDRAWN_NOTE`
  - route action `withdraw-proposal`

**Ruling on the history (spec §8):** Borrador carries no status value, so the withdrawal is recorded on a `curation:note` literal, annotated with `dcterms:contributor`, `dcterms:modified` and the provenance `OERManager flujo: retirada`, the same annotation shape the status value gets.
- «Proponer» clears `curation:note` again (`WorkflowService::propose`), so the note lives only while the REA is a withdrawn draft.
- No new curation-event operation is added. Curation events are undoable re-catalogue events (ADR-0015), and a withdrawal is not undone.

- [ ] **Step 1: Write the failing tests**

In `WorkflowStatusTest`:

```php
    public function testOnlyAProposedReaCanBeWithdrawn(): void
    {
        $this->assertTrue(WorkflowStatus::canWithdraw('Propuesto'));
        foreach ([null, 'Rechazado', 'Descartado', 'Publicado'] as $status) {
            $this->assertFalse(WorkflowStatus::canWithdraw($status), (string) $status);
        }
        $this->assertTrue(WorkflowStatus::available('Propuesto', false, fn () => true)['canWithdraw']);
        $this->assertFalse(
            WorkflowStatus::available('Propuesto', false, fn ($p) => 'withdraw-proposal' !== $p)['canWithdraw']
        );
    }
```

In `WorkflowServiceTest`, following the existing transition tests, which capture what the `CurationWriter` fake commits. Read the file first and use its helper names: this test calls them `itemWithStatus()` and `$this->committed`, so rename to match.

```php
    public function testWithdrawClearsTheStatusAndRecordsWhoWithdrew(): void
    {
        $result = $this->service->withdraw($this->itemWithStatus('Propuesto'), 'Ana');
        $this->assertSame(['updated' => true, 'status' => null], $result);
        $data = $this->committed['data'];
        $this->assertSame([], $data['curation:status']);
        $this->assertSame(WorkflowService::WITHDRAWN_NOTE, $data['curation:note'][0]['@value']);
        $this->assertArrayHasKey('@annotation', $data['curation:note'][0]);
        $this->assertArrayNotHasKey('o:is_public', $data);
    }

    public function testWithdrawRefusesAnyOtherState(): void
    {
        $this->assertSame(
            'invalid_transition',
            $this->service->withdraw($this->itemWithStatus('Rechazado'), 'Ana')['error']
        );
    }
```

In `IndexControllerTest`, following the existing `propose` action tests:
- the owner withdraws, and `updated` is true;
- a non-owner gets HTTP 403 and the message `ReaWritePolicy::message(ReaWritePolicy::NOT_OWNER)`.

In `ReaAclTest`, add `'withdraw-proposal'` to both roles' `EXPECTED` lists of `IndexController`.

In `ModuleRuntimeTest::testWorkflowActionsRenderOnlyEditableLearningResources`, add one assertion: the partial receives `canWithdraw` true for the owner of a Propuesto REA, and false for another user with the same role.

- [ ] **Step 2: Run them and see them fail**

Run: `vendor/bin/phpunit -c test/phpunit.xml --filter 'WorkflowStatusTest|WorkflowServiceTest|IndexControllerTest|ReaAclTest|ModuleRuntimeTest'`
Expected: failures, undefined method `canWithdraw` and the rest.

- [ ] **Step 3: Implement**

`WorkflowStatus`:

```php
    /** ADR-0026 §8: the owner takes back a proposal still in the queue. */
    public static function canWithdraw(?string $status): bool
    {
        return self::PROPOSED === $status;
    }
```

Add to `available()`: `'canWithdraw' => self::canWithdraw($status) && $allowed('withdraw-proposal'),`. Update its `@return` docblock with `canWithdraw:bool`.

`WorkflowService`:

```php
    public const WITHDRAWN_NOTE = 'Propuesta retirada por quien la propuso.'; // @translate

    /**
     * «Retirar propuesta» (ADR-0026 §8): Propuesto → Borrador, still private.
     * Borrador carries no status, so who withdrew and when are annotated on
     * a `curation:note`, which «Proponer» clears again.
     *
     * @return array{updated:bool, status?:?string, error?:string}
     */
    public function withdraw(ItemRepresentation $item, string $contributor): array
    {
        if (!WorkflowStatus::canWithdraw($this->statusOf($item))) {
            return self::invalid();
        }
        $statusPropertyId = $this->writer->propertyId(WorkflowStatus::STATUS_TERM);
        $notePropertyId = $this->writer->propertyId(WorkflowStatus::NOTE_TERM);
        if (null === $statusPropertyId || null === $notePropertyId) {
            return ['updated' => false, 'error' => 'missing_property'];
        }
        $note = $this->literal($notePropertyId, self::WITHDRAWN_NOTE);
        $note['@annotation'] = $this->writer->annotation(
            $contributor,
            $this->writer->stamp(),
            sprintf(self::PROVENANCE, 'retirada'),
            '',
            false
        );
        $data = [WorkflowStatus::STATUS_TERM => [], WorkflowStatus::NOTE_TERM => [$note]];
        $this->scope->run(
            (int) $item->id(),
            fn () => $this->writer->commit((int) $item->id(), [$statusPropertyId, $notePropertyId], $data)
        );
        return ['updated' => true, 'status' => null];
    }
```

`IndexController`, next to `proposeAction`:

```php
    /** «Retirar propuesta» (ADR-0026 §8): only the REA's owner. */
    public function withdrawProposalAction()
    {
        return $this->workflowTransition(
            'withdraw',
            false,
            function (ItemRepresentation $item, WorkflowReason $reason, string $who) {
                if (!$this->isOwner($item)) {
                    return ['updated' => false, 'error' => ReaWritePolicy::NOT_OWNER];
                }
                return $this->workflowService->withdraw($item, $who);
            }
        );
    }
```

Read `workflowTransition()`, `workflowApply()` and `workflowFailure()` (around lines 1691–1830) first. They map `error` codes to HTTP statuses and messages:
- add the `not_owner` code with HTTP 403 and `ReaWritePolicy::message(ReaWritePolicy::NOT_OWNER)`;
- add the success text for `withdraw`, «Propuesta retirada: el REA vuelve a borrador.» (`// @translate`), in the same table the other transitions use;
- add `use OERManager\Service\Workflow\ReaWritePolicy;` if the controller lacks it.

`ReaAcl::GRANTS`: add `'withdraw-proposal'`, with the comment `// ADR-0026 §8: the owner withdraws their own proposal.`, to the PROPOSER list and to the CURATOR list of `IndexController`.

`Module::addWorkflowActions()`, after the `canPropose` line:

```php
        $identity = $services->get('Omeka\AuthenticationService')->getIdentity();
        $buttons['canWithdraw'] = $buttons['canWithdraw']
            && null !== $identity && $item->owner() && (int) $item->owner()->id() === (int) $identity->getId();
```

Pass `'withdrawUrl' => $view->url('admin/oer-manager', ['action' => 'withdraw-proposal'])` to the partial.

`workflow-actions.phtml`:
- add `@var bool $canWithdraw` and `@var string $withdrawUrl` to the docblock;
- before the `canPropose` block, add:

```php
<?php if ($canWithdraw): ?>
    <form method="post" action="<?php echo $escape($withdrawUrl); ?>" class="oer-workflow-form">
        <?php echo $hidden(); ?>
        <button type="submit" class="button"><?php echo $translate('Retirar propuesta'); ?></button>
    </form>
<?php endif; ?>
```

`myProposalsAction()` builds two maps for the view:
- `canEdit[itemId] = null === ReaWritePolicy::denial(ReaWritePolicy::EDIT, $state, $actor)`;
- `canWithdraw[itemId] = WorkflowStatus::canWithdraw($status)`.

Build each item's `ReaState` from its representation: `resourceClass()?->term()`, `array_keys($item->sites())`, `$this->workflowService->statusOf($item)`, `isPublic()` and `owner()?->id()`. The `Actor` comes from `Actor::fromRole` with the identity.

In `my-proposals.phtml`:
- show the re-catalogue or continue link only when `canEdit[id]` is true;
- when it is false and the status is Propuesto, show the hint `ReaWritePolicy::message(ReaWritePolicy::PROPOSED)` and a «Retirar propuesta» form posting to `$this->url('admin/oer-manager', ['action' => 'withdraw-proposal'])`, with the CSRF field that template already uses for its forms. Read the template first to reuse its field name.

- [ ] **Step 4: Run the tests and see them pass**

Run: `vendor/bin/phpunit -c test/phpunit.xml --filter 'WorkflowStatusTest|WorkflowServiceTest|IndexControllerTest|ReaAclTest|ModuleRuntimeTest|ModuleConfigTest'`, then `make test`.
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add src Module.php view test
git commit -m "feat: «Retirar propuesta» returns a proposed REA to its proposer's draft (TASK-079)

Written with Claude Opus 5.5."
```

---

### Task 9: `set-visibility` stops acting on REA

**Files:**
- Modify:
  - `src/Controller/Admin/IndexController.php::setVisibilityAction`, its constructor and its factory in `config/module.config.php`
  - `view/oer-manager/admin/index/index.phtml` (remove the two `oer-batch-set-public` buttons)
  - `asset/js/ui/visibility.js` (report `skipped`)
- Test: `test/Controller/IndexControllerTest.php::testVisibilityAndTermSearch`

**Interfaces:**
- Consumes: `ReaStateReader::item`, `ReaSite::governingSiteId`, `ReaWritePolicy::message`.
- Produces: the JSON gains `skipped: list<int>` (governed REA, never sent to the API) and `message` (the policy's `visibility` message when anything was skipped, else '').

**Ruling (recorded here):**
- After Task 11 the master view lists only governed REA, so «Hacer público» and «Hacer privado» would only ever skip. They are removed from the selection bar.
- The endpoint stays, refusing governed REA, for any other caller (spec D3).
- The visibility column stays read-only.

- [ ] **Step 1: Write the failing test.** In `IndexControllerTest`, give the controller a `ReaStateReader` stub (add it to the test's constructor call), returning a governed `ReaState` for id 8 and `ReaState::none()` for 7. Give the `ReaSite` stub `governingSiteId()` → 9. Then extend `testVisibilityAndTermSearch`:

```php
        $this->params->post = [
            'resource_ids' => [7, 8], 'oer_visibility_csrf' => 'visibility', 'is_public' => '1',
        ];
        $data = $this->data('setVisibility');
        $this->assertSame([7], $data['updated']);
        $this->assertSame([8], $data['skipped']);
        $this->assertStringContainsString('flujo de curación', $data['message']);
```

Also assert that the API fake received no update for id 8: check how the test records API calls, with `grep -n "update" test/Controller/IndexControllerTest.php | head`.

- [ ] **Step 2: Run it and see it fail**

Run: `vendor/bin/phpunit -c test/phpunit.xml --filter testVisibilityAndTermSearch`
Expected: FAIL, undefined index `skipped`.

- [ ] **Step 3: Implement**

- **Controller.** Inject `Service\Workflow\ReaStateReader $reaStateReader`. Inside the loop of `setVisibilityAction`, before the API call, add:

```php
            if ($this->reaStateReader->item($resourceId)->governed($this->reaSite->governingSiteId())) {
                $skipped[] = $resourceId;
                continue;
            }
```

  Initialise `$skipped = [];`. Catch `\Omeka\Api\Exception\ValidationException` next to `PermissionDeniedException`, into `$denied`, so a layer-3 refusal never becomes a 500. Return:

```php
        return new JsonModel([
            'is_public' => $isPublic,
            'updated' => $updated,
            'denied' => $denied,
            'skipped' => $skipped,
            'message' => $skipped ? ReaWritePolicy::message(ReaWritePolicy::VISIBILITY_CODE) : '',
        ]);
```

  Add the `ReaStateReader` argument to the `IndexController` factory in `config/module.config.php`, and to the test's constructor call.
- **View.** Delete the two `oer-batch-set-public` buttons from `index.phtml`.
- **JavaScript.** In `visibility.js`, after the `denied` alert, add:

```js
            if (response.skipped && response.skipped.length) {
                window.alert(response.message);
            }
```

  The click handler for `.oer-batch-set-public` now finds no button and is inert. Leave it, so the row-level column repaint (`paintUpdated`) still works for any caller.

- [ ] **Step 4: Run the tests and see them pass**

Run: `vendor/bin/phpunit -c test/phpunit.xml --filter IndexControllerTest`, then `make test` and `make test-js`.
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add src/Controller/Admin/IndexController.php config/module.config.php view/oer-manager/admin/index/index.phtml asset/js/ui/visibility.js test/Controller
git commit -m "fix: the master view's visibility toggle no longer acts on REA (TASK-078)

Written with Claude Opus 5.5."
```

---

### Task 10: The native admin says why

**Files:**
- Create: `asset/js/governed-lock.js`, `test/js/governedLock.test.js`
- Modify: `Module.php` (three listeners: item page notice, form lock, batch notice)
- Test: `test/ModuleRuntimeTest.php`

**Interfaces:**
- Consumes: the event names and markup recorded in spec §17 (Task 0, steps 3–4), `ReaStateReader`, `ReaSite::governingSiteId`, `ReaWritePolicy`, `Actor`.
- Produces:
  - `Module::addGovernedNotice(object $event): void` (item show page, other roles)
  - `Module::lockGovernedVisibility(object $event): void` (item add/edit and media edit forms)
  - `Module::addBatchNotice(object $event): void` (batch edit form)
  - `asset/js/governed-lock.js` exports `lockVisibility(root): number`, which returns how many visibility inputs it locked

- [ ] **Step 1: Write the failing JS test**

`test/js/governedLock.test.js`. The fake mirrors the markup recorded in §17: a hidden `o:is_public` input next to its toggle button. Adapt the selectors in the test and the module if §17 shows other markup.

```js
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { lockVisibility } from '../../asset/js/governed-lock.js';

function element(name) {
  const el = {
    name,
    attrs: {},
    listeners: [],
    setAttribute(k, v) { this.attrs[k] = v; },
    addEventListener(type, fn) { this.listeners.push(type); },
  };
  return el;
}

test('locks the item and media visibility controls of a governed REA', () => {
  const toggle = element('button');
  const itemInput = { ...element('o:is_public'), parentElement: { querySelector: () => toggle } };
  const mediaInput = { ...element('o:media[0][o:is_public]'), parentElement: { querySelector: () => null } };
  const root = { querySelectorAll: () => [itemInput, mediaInput] };

  assert.equal(lockVisibility(root), 2);
  assert.equal(itemInput.attrs['aria-disabled'], 'true');
  assert.equal(toggle.attrs['aria-disabled'], 'true');
  assert.equal(toggle.attrs.title, 'La visibilidad la decide el flujo de curación.');
  assert.deepEqual(toggle.listeners, ['click']);
});

test('does nothing on a page without visibility controls', () => {
  assert.equal(lockVisibility({ querySelectorAll: () => [] }), 0);
});
```

Check how `make test-js` discovers files (`sed -n 68,82p Makefile`). It runs `node --test` over `test/js`, so the new file is picked up.

- [ ] **Step 2: Run it and see it fail**

Run: `make test-js`
Expected: FAIL, the module is not found.

- [ ] **Step 3: Implement**

`asset/js/governed-lock.js`:

```js
/**
 * ADR-0026 §6.4: on a governed REA's native forms the visibility belongs to
 * the curation workflow. The server refuses or normalises it anyway; this
 * only stops offering a control that cannot work.
 */
export const NOTE = 'La visibilidad la decide el flujo de curación.';

export function lockVisibility(root) {
  const inputs = Array.from(root.querySelectorAll('input[name="o:is_public"], input[name$="[o:is_public]"]'));
  for (const input of inputs) {
    input.setAttribute('aria-disabled', 'true');
    const toggle = input.parentElement?.querySelector?.('button, a');
    if (toggle) {
      toggle.setAttribute('aria-disabled', 'true');
      toggle.setAttribute('title', NOTE);
      toggle.addEventListener('click', (event) => {
        event.preventDefault();
        event.stopImmediatePropagation();
      }, true);
    }
  }
  return inputs.length;
}

if (typeof document !== 'undefined') {
  document.addEventListener('DOMContentLoaded', () => lockVisibility(document));
}
```

In `Module::attachListeners()`:
- **`lockGovernedVisibility`** attaches to `Omeka\Controller\Admin\Item` on `view.add.before` and `view.edit.before`, and to `Omeka\Controller\Admin\Media` on the media edit event recorded in §17.
  - On **add**, it runs for every actor except `admin` (every new REA is born private), but only when the form is for the REA template or class: check `$view->resource`, or the query's `resource_template_id`, against `oermanager_rea_template_id`. If nothing identifies a REA form, it does nothing, because the server still normalises.
  - On **edit**, it runs when the item (`$view->item` or `$view->media->item()`) is governed and the actor is not `admin`.
  - It appends `$view->headScript()->appendFile($view->assetUrl('js/governed-lock.js', 'OERManager'), 'module')`.
- **`addGovernedNotice`** attaches to `Omeka\Controller\Admin\Item` on `view.show.page_actions`, with priority `-10`, after `addWorkflowActions`. When the item is governed and the actor is `other`, it echoes:

```php
        echo '<p class="oer-governed-note">' . $view->escapeHtml(
            $view->translate(Service\Workflow\ReaWritePolicy::message(Service\Workflow\ReaWritePolicy::ROLE))
        ) . '</p>';
```

- **`addBatchNotice`** attaches to the batch-edit event recorded in §17. When any id in the request's `resource_ids[]` is governed, it echoes «Los REA de la selección siguen el flujo de curación: se omitirán y quedarán en el registro del trabajo.» (`// @translate`). With «all», the selection is a query, so it shows the note whenever the query does not filter out `lrmi:LearningResource`.

Each listener reads «governed» as `ReaStateReader::item($id)->governed($reaSite->governingSiteId())`, and the actor through the same identity → `Actor::fromRole` mapping.

In `ModuleRuntimeTest`, add one test per listener on the existing view fakes:
- the note appears for an `editor` on a governed REA, and not for `rea_curador`;
- the script is appended for a proposer on edit of a governed REA, and not for `global_admin`;
- the batch note appears when one selected id is governed, and not otherwise.

- [ ] **Step 4: Run the tests and see them pass**

Run: `make test` and `make test-js`.
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add asset/js/governed-lock.js test/js/governedLock.test.js Module.php test/ModuleRuntimeTest.php
git commit -m "feat: the native admin explains why a REA cannot be edited or made public by hand (TASK-078, TASK-079)

Written with Claude Opus 5.5."
```

---

### Task 11: One definition for the catalogue

**Files:**
- Create: `src/Listener/GovernedSearch.php`, `test/Listener/GovernedSearchTest.php`
- Modify:
  - `src/Service/MasterViewQuery.php::buildSearchParams`
  - `src/Service/Stats/CatalogSnapshot.php::walk`
  - `Module.php::attachListeners`
  - `config/module.config.php`
- Test: the existing tests of `MasterViewQuery` and `CatalogSnapshot` (`grep -rln "MasterViewQuery\|CatalogSnapshot" test`)

**Interfaces:**
- Consumes: `ReaSite::governingSiteId`.
- Produces:
  - the item search key `oermanager_governed=1`, which restricts results to governed REA;
  - `GovernedSearch::__construct(ReaSite $reaSite, \Closure $statusPropertyId)`, where `$statusPropertyId` is `fn (): ?int`;
  - `GovernedSearch::onSearchQuery(object $event): void`.

Omeka's search cannot OR across filters (project memory, TASK-070). The predicate «in the REA site OR has a status» becomes one DQL condition added through `api.search.query`, the extension point Omeka gives modules.

- [ ] **Step 1: Write the failing test**

`test/Listener/GovernedSearchTest.php`:

```php
<?php

declare(strict_types=1);

namespace OERManager\Test\Listener;

use Laminas\EventManager\Event;
use OERManager\Listener\GovernedSearch;
use OERManager\Service\ReaSite;
use Omeka\Api\Request;
use PHPUnit\Framework\TestCase;

final class GovernedSearchTest extends TestCase
{
    private function run(?int $siteId, ?int $propertyId, array $query): object
    {
        $qb = new class {
            public array $wheres = [];

            public function andWhere(string $where): self
            {
                $this->wheres[] = $where;
                return $this;
            }
        };
        $adapter = new class {
            public array $parameters = [];

            private int $alias = 0;

            public function createAlias(): string
            {
                return 'oer_' . ++$this->alias;
            }

            public function createNamedParameter($qb, $value): string
            {
                $this->parameters[] = $value;
                return ':p' . count($this->parameters);
            }
        };
        $site = $this->createStub(ReaSite::class);
        $site->method('governingSiteId')->willReturn($siteId);
        (new GovernedSearch($site, fn () => $propertyId))->onSearchQuery((new Event())
            ->setTarget($adapter)
            ->setParam('queryBuilder', $qb)
            ->setParam('request', new Request('search', 'items', $query)));
        return (object) ['wheres' => $qb->wheres, 'parameters' => $adapter->parameters];
    }

    public function testGovernedKeyAddsSiteOrStatus(): void
    {
        $out = $this->run(9, 77, ['oermanager_governed' => '1']);
        $this->assertCount(1, $out->wheres);
        $this->assertStringContainsString(' OR ', $out->wheres[0]);
        $this->assertSame([9, 77], $out->parameters);
    }

    public function testWithoutTheKeyNothingIsAdded(): void
    {
        $this->assertSame([], $this->run(9, 77, [])->wheres);
    }

    public function testWithoutReaSiteTheClassFilterAloneStays(): void
    {
        $this->assertSame([], $this->run(null, 77, ['oermanager_governed' => '1'])->wheres);
    }

    public function testWithoutStatusPropertyOnlyTheSiteCounts(): void
    {
        $out = $this->run(9, null, ['oermanager_governed' => '1']);
        $this->assertStringNotContainsString(' OR ', $out->wheres[0]);
        $this->assertSame([9], $out->parameters);
    }
}
```

In the `MasterViewQuery` test, assert that `buildSearchParams([])` contains `'oermanager_governed' => 1`. In the `CatalogSnapshot` test, assert that the searched parameters carry the key.

- [ ] **Step 2: Run them and see them fail**

Run: `vendor/bin/phpunit -c test/phpunit.xml --filter 'GovernedSearchTest|MasterViewQuery|CatalogSnapshot'`
Expected: FAIL.

- [ ] **Step 3: Implement**

`src/Listener/GovernedSearch.php`:

```php
<?php

declare(strict_types=1);

namespace OERManager\Listener;

use OERManager\Service\ReaSite;

/**
 * `oermanager_governed=1` on an item search (ADR-0026, spec §10): the REA the
 * workflow governs — the caller keeps the class filter — restricted to the
 * REA site OR to items that carry curation:status. Omeka's filters cannot
 * express the OR, so it is one DQL condition on api.search.query. Without a
 * REA site the class alone decides and nothing is added.
 */
final class GovernedSearch
{
    /** @param \Closure(): ?int $statusPropertyId */
    public function __construct(private readonly ReaSite $reaSite, private readonly \Closure $statusPropertyId)
    {
    }

    public function onSearchQuery(object $event): void
    {
        $request = $event->getParam('request');
        $query = is_object($request) ? (array) $request->getContent() : [];
        if (empty($query['oermanager_governed'])) {
            return;
        }
        $siteId = $this->reaSite->governingSiteId();
        if (null === $siteId) {
            return;
        }
        $adapter = $event->getTarget();
        $qb = $event->getParam('queryBuilder');
        $item = $adapter->createAlias();
        $site = $adapter->createAlias();
        $parts = [sprintf(
            'omeka_root.id IN (SELECT %1$s.id FROM Omeka\Entity\Item %1$s JOIN %1$s.sites %2$s WHERE %2$s.id = %3$s)',
            $item,
            $site,
            $adapter->createNamedParameter($qb, $siteId)
        )];
        $propertyId = ($this->statusPropertyId)();
        if (null !== $propertyId) {
            $value = $adapter->createAlias();
            $parts[] = sprintf(
                'omeka_root.id IN (SELECT IDENTITY(%1$s.resource) FROM Omeka\Entity\Value %1$s WHERE %1$s.property = %2$s)',
                $value,
                $adapter->createNamedParameter($qb, $propertyId)
            );
        }
        $qb->andWhere('(' . implode(' OR ', $parts) . ')');
    }
}
```

The DQL runs on Omeka's Doctrine only in the container. Task 12 row 28 checks it. If Doctrine refuses a form, adjust only the subquery text, keeping the two `IN` parts joined by `OR`, and keep the host test, which pins the OR, the parameters and the no-op cases.

In `Module::attachListeners()`, attach `GovernedSearch::onSearchQuery` to `Omeka\Api\Adapter\ItemAdapter` on `api.search.query`, with the lazy service-locator closure. In `config/module.config.php`:

```php
            Listener\GovernedSearch::class => fn ($container) => new Listener\GovernedSearch(
                $container->get(Service\ReaSite::class),
                fn () => $container->get(Service\Curation\CurationWriter::class)->propertyId('curation:status')
            ),
```

Check that `CurationWriter` is a registered service (`grep -n "CurationWriter::class" config/module.config.php`). If not, resolve the property id with `$container->get('Omeka\ApiManager')->search('properties', ['term' => 'curation:status'], ['returnScalar' => 'id'])`, taking the first result.

In `MasterViewQuery::buildSearchParams()`, add `'oermanager_governed' => 1` next to `resource_class_id`. Every caller that starts from `buildSearchParams()` inherits it: the queue (`QueueCounter`), «Mis propuestas», `IdConstraintResolver`, `BatchSelection` and `ResyncDerivedSubjects`. List them with `grep -rn "buildSearchParams" src`. If any of them rebuilds the parameters by hand, add the key there too.

In `CatalogSnapshot::walk()`, add `'oermanager_governed' => 1` to the search parameters.

`IntegrityChecker`'s «REA sin sitio REA» needs no change: it is computed per item, and it now only meets governed REA, which outside the site necessarily carry a status (spec §10).

- [ ] **Step 4: Run the tests and see them pass**

Run: `make test`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add src/Listener/GovernedSearch.php src/Service/MasterViewQuery.php src/Service/Stats/CatalogSnapshot.php Module.php config/module.config.php test
git commit -m "feat: master view, queue and statistics use the governed-REA definition (TASK-079)

Written with Claude Opus 5.5."
```

---

### Task 12: Container and browser verification

**Files:**
- Create: `test/container/rea-write-check.php`
- Read first: `test/container/rea-roles-check.php`, the pattern to copy: bootstrap, HTTPS refusal, disposable users and items, cleanup in `finally`, `OK`/`FAIL` lines, exit code

**Interfaces:**
- Consumes: everything above, through Omeka's real API, ACL and IsolatedSites.

- [ ] **Step 1: Write the harness** on the pattern of `rea-roles-check.php`, with the same flag style, refusing to run over HTTP and deleting everything it creates.

**Disposable fixture:**
- users: `rea_proponente` A and B, `rea_curador` C, `site_editor` E with a permission on the REA site, `editor` D, and `site_editor` F of a second disposable site S2;
- REA owned by A, one per state, built through `WorkflowService` as C: Borrador, Propuesto, Rechazado, Publicado, Descartado;
- Fuera del flujo, made as `global_admin` by setting `o:is_public` on another Borrador;
- a learning resource of F in S2, public;
- a plain item of the REA site, public.

**For each row, authenticate as the actor** (`AuthenticationService::getStorage()->write($user)`, as the existing harnesses do), call the real API, and print `OK` or `FAIL` with the expected and actual outcome:

| # | Actor | Write | Expected |
| --- | --- | --- | --- |
| 1 | A | update own Borrador title | ok |
| 2 | A | update own Propuesto title | PermissionDenied |
| 3 | A | `withdraw` own Propuesto (WorkflowService) | ok; status null; note annotated |
| 4 | A | update own Rechazado | ok |
| 5 | A | update own Publicado | PermissionDenied |
| 6 | B | update A's Borrador | PermissionDenied |
| 7 | A | `o:is_public = true` on own Borrador | ValidationException on `o:is_public` |
| 8 | A | create LR item with `o:is_public = true`, no `o:site`, one media | created private, in the REA site, media private |
| 9 | A | standalone media create on own Propuesto | PermissionDenied |
| 10 | A | standalone media create on own Borrador with `o:is_public = true` | created, media private |
| 11 | A | remove class and REA site of own Borrador in one update | ValidationException on `o:resource_class` |
| 12 | A | delete own Borrador | ok |
| 13 | A | delete own Rechazado | PermissionDenied |
| 14 | C | update Publicado title | ok |
| 15 | C | `o:is_public = false` on Publicado by hand | ValidationException on `o:is_public` |
| 16 | C | `unpublish` Publicado | Propuesto, private, media private |
| 17 | C | `publish` Propuesto | Publicado, public, media public |
| 18 | C | delete a Borrador | PermissionDenied |
| 19 | C | change owner of a REA | ValidationException on `o:owner` |
| 20 | C | add class LR to the public plain item | ValidationException on `o:resource_class` |
| 21 | E, D | update any REA of the fixture | PermissionDenied |
| 22 | E | update the plain item of the REA site | ok |
| 23 | F | update and set public own LR item in S2 | ok (not governed, G4) |
| 24 | E | `batchUpdate` with `continueOnError` over [plain item, a REA] | plain item updated, REA unchanged |
| 25 | A | `userIsAllowed($ownPropuesto, 'update')` | false (layer 1) |
| 26 | A | `userIsAllowed($ownBorrador, 'update')` | true |
| 27 | C | search `items` with `resource_class_id` and `oermanager_governed=1` | contains the fixture REA, not F's LR item |
| 28 | C | the same search | no Doctrine error |

**Regression:** run the existing harnesses with their usual flags on the same stack:
- `rea-roles-check.php`
- `wizard-check.php` (its media must now come out private)
- `batch-ai-check.php`
- the queue harness of TASK-070, if present (`ls test/container`)

- [ ] **Step 2: Run it** with the invocation `rea-roles-check.php` documents in its header, on the disposable fixture.
Expected: 28 `OK`, 0 `FAIL`, every created item, site and user deleted, and the regression harnesses with their previous counts. Fix any `FAIL` with superpowers:systematic-debugging before going on.

- [ ] **Step 3: Browser check** with the headless Chrome CLI (`--headless=new --screenshot`), as in TASK-077. Use disposable users the harness leaves behind with a keep flag, deleted afterwards:
- `rea_proponente`: «Editar ítem» is absent on their Propuesto REA; «Retirar propuesta» returns it to Borrador in «Mis propuestas»; the visibility toggle is locked on a Borrador's edit form;
- `editor`: sees the note on a REA's page.

Save screenshots in the session scratchpad and describe them in the PR.

- [ ] **Step 4: Commit**

```bash
git add test/container/rea-write-check.php
git commit -m "test: container check of every REA write path by state and role (TASK-078, TASK-079)

Written with Claude Opus 5.5."
```

---

### Task 13: Governance closure

**Files:**
- Create: `docs/decisions/0026-rea-write-governance.md`
- Modify:
  - `docs/backlog.md` (rows TASK-078 and TASK-079; TASK-038 status)
  - `docs/traceability.md`
  - `docs/project-memory.md`
  - `docs/decisions/0023-profiles-workflow-shared-mediateca.md` (a pointer «Amended by ADR-0026» under §2, Consecuencias and addendum 2)
  - the spec header (`Status: approved 2026-11-28; implemented`)

- [ ] **Step 1: Write ADR-0026** in the format of ADR-0023, with sections Contexto, Decisión, Alternativas, Consecuencias and Fuentes:
- **Decision:** the spec §4–§9 in short:
  - the governed predicate;
  - the matrix;
  - the four layers;
  - the per-item scope;
  - «Retirar propuesta»;
  - media following the item;
  - `set-visibility` withdrawn for REA;
  - other roles read-only.
- **Alternatives:**
  - detection only (ADR-0023 §2), rejected by the owner on 2026-11-27;
  - class alone, rejected for the shared mediateca;
  - class and site without the status clause, rejected for spec F8;
  - ACL rules on inherited roles, impossible by spec F12.
- **Consequences:** the residual risks of spec §12, and that the TASK-071 runbook must list the SQL writers recorded in §17.
- **Sources:** spec F1–F15 and the owner decisions of 2026-11-27 and 2026-11-28.

- [ ] **Step 2: Backlog rows.** Add, after TASK-077:
- **TASK-078** «A REA's visibility changes only through the workflow», status `hecha`;
- **TASK-079** «Who writes a REA, by state and role, on every write path», status `hecha`.

Both link to the spec, this plan, ADR-0026 and the test and harness counts of the final run, in the TASK-077 row's style. In the TASK-038 row, append «**Closed on 2026-11-28 by TASK-078 (ADR-0026): prevented, not only detected.**» and set its status to `hecha`.

- [ ] **Step 3: Traceability and memory.**
- **Traceability:** add a row «Visibility and writes of a REA follow the workflow on every path» with RF-016, NFR-002, NFR-003 and NFR-010, ADR-0026, TASK-078 and TASK-079, and the verification (harness counts).
- **Project memory:** add a «done» entry with the lessons:
  1. Laminas ACL keeps one rule per triple, so module rules go only on the module's roles;
  2. `UpdateSiteItems` writes `item_site` with raw SQL, hence the status clause;
  3. media are public by default and their visibility is independent of the item's;
  4. the native batch edit skips refused items through `continueOnError`.

- [ ] **Step 4: Run the full checks**

Run: `make lint && make test && make test-js`
Expected: all green. Record the counts in the backlog rows.

- [ ] **Step 5: Commit**

```bash
git add docs
git commit -m "docs: ADR-0026 and the closure of TASK-078 and TASK-079

Written with Claude Opus 5.5."
```

---

## Self-review

- **Spec coverage:**

| Spec section | Task |
| --- | --- |
| §4 | 1, 11 |
| §5 | 2 |
| §6.1 | 7 |
| §6.2 | 7 |
| §6.3 | 9 |
| §6.4 | 10 |
| §7 | 3 |
| §8 | 8 |
| §9.1–9.3 | 4–7 |
| §9.4 | 12 |
| §10 | 11 |
| §11 | 6, 7 (logging), 8 («Mis propuestas»), 10 |
| §12 | 13 (ADR consequences) |
| §13 | tests in 1–12 |
| §15 S0–S5 | 0, 1–4, 7/9/10, 5–8/10, 11, 12–13 |

- **Rulings recorded in the tasks:**
  - `RecatalogRule` is kept and pinned equal to the policy instead of being rewritten (Task 2). The spec said «becomes a view of»; the agreement test makes it one without churn in the panel and the wizard.
  - Media visibility is derived for everyone, `global_admin` included (Task 7), as spec §6.2 says.
  - The master view's batch visibility buttons are removed (Task 9).
  - The withdrawal history is an annotated `curation:note` (Task 8).
  - A null identity is `other`, which fails closed (Task 2). The module's own background writes run as their Job's owner (spec F15).
  - `ReaStateReader` is memoised per request (Task 4), as spec §9.1 says; the guard forgets an item after hydrating it.
- **Type consistency:**
  - `ReaState(id, classTerm, siteIds, status, isPublic, ownerId)` everywhere;
  - `Actor(kind, userId)`;
  - `ReaWritePolicy::denial(action, ReaState, Actor)`;
  - `WorkflowScope::run(int, callable)` and `covers(?int)`;
  - `ReaStateReader::item(int)`, `itemOfMedia(int)` and `forget(int)`;
  - `ReaSite::governingSiteId()`;
  - the listener methods `beforeHydrate`, `beforeDelete`, `afterHydrateItem`, `afterHydrateMedia` and `onSearchQuery`.
