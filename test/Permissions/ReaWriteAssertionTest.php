<?php

declare(strict_types=1);

namespace OERManager\Test\Permissions;

use OERManager\Permissions\ReaAcl;
use OERManager\Permissions\ReaWriteAssertion;
use OERManager\Service\Curriculum\CurriculumProtection;
use OERManager\Service\Curriculum\CurriculumSite;
use OERManager\Service\ReaSite;
use OERManager\Service\Workflow\Actor;
use OERManager\Service\Workflow\ReaState;
use OERManager\Service\Workflow\ReaStateReader;
use OERManager\Service\Workflow\WorkflowScope;
use Omeka\Api\Manager;
use Omeka\Permissions\Acl;
use Omeka\Settings\Settings;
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

    /** Site 13 is «Currículo» (ADR-0039). */
    private static function curriculum(): CurriculumProtection
    {
        $settings = new Settings();
        $settings->set(CurriculumSite::SETTING, 13);
        return new CurriculumProtection($settings);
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
        ReaAcl::register($acl, new ReaWriteAssertion($reader, $site, $this->scope, fn () => $this->actor, self::curriculum()));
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

    /**
     * Regression (Task 12): over HTTP the first check of a request resolved
     * the REA site with an API read, whose own ACL check ran inside the
     * in-progress Laminas isAllowed() and corrupted its answer. A real
     * ReaSite, cold, whose API would call back into the ACL: the assertion
     * must answer from SQL alone (controller ruling R8).
     */
    public function testTheAssertionMakesNoApiCallOrAclCheck(): void
    {
        $acl = Acl::core();
        $acl->addRole('site_editor', 'editor');
        $acl->allow('editor', ReaAcl::WRITE_RESOURCES, ['update', 'delete']);
        $acl->allow('editor', 'Omeka\Entity\Site', 'read');
        $api = $this->createStub(Manager::class);
        $api->method('read')->willReturnCallback(
            fn () => $acl->isAllowed('rea_proponente', 'Omeka\Entity\Site', 'read')
        );
        $api->method('search')->willReturnCallback(
            fn () => $acl->isAllowed('rea_proponente', 'Omeka\Entity\Item', 'search')
        );
        $settings = new Settings();
        $settings->set(ReaSite::SETTING, '9');
        $connection = new class () {
            public int $queries = 0;

            public function fetchOne(string $sql, array $params = []): mixed
            {
                $this->queries++;
                return 9 === (int) ($params[0] ?? 0) ? 1 : false;
            }
        };
        $reader = $this->createStub(ReaStateReader::class);
        $reader->method('item')->willReturnCallback(fn (int $id) => $this->states[$id] ?? ReaState::none());
        $this->scope = new WorkflowScope();
        ReaAcl::register($acl, new ReaWriteAssertion(
            $reader,
            new ReaSite($api, $settings, $connection),
            $this->scope,
            fn () => $this->actor,
            self::curriculum()
        ));
        $this->actor = new Actor(Actor::PROPOSER, 3);
        $this->states[10] = self::rea(null, false);
        $this->states[11] = self::rea('Propuesto', false);
        $this->assertTrue($acl->isAllowed('rea_proponente', self::entity('Omeka\Entity\Item', 10), 'update'));
        $this->assertFalse($acl->isAllowed('rea_proponente', self::entity('Omeka\Entity\Item', 11), 'update'));
        $this->assertTrue($acl->isAllowed('rea_proponente', self::entity('Omeka\Entity\Item', 10), 'update'));
        $this->assertSame(0, $acl->reentrantChecks, 'no ACL check inside the assertion');
        $this->assertSame(1, $connection->queries, 'the site existence is read once per request');
    }

    /** The assertion alone: true means the DENY rule applies. */
    private function assertion(): ReaWriteAssertion
    {
        $this->scope = new WorkflowScope();
        $reader = $this->createStub(ReaStateReader::class);
        $reader->method('item')->willReturnCallback(fn (int $id) => $this->states[$id] ?? ReaState::none());
        $reader->method('itemOfMedia')->willReturnCallback(fn (int $id) => $this->states[$id - 100] ?? ReaState::none());
        $site = $this->createStub(ReaSite::class);
        $site->method('governingSiteId')->willReturn(9);
        return new ReaWriteAssertion($reader, $site, $this->scope, fn () => $this->actor, self::curriculum());
    }

    /** Omeka's User entity as Laminas hands it to the assertion (getRole/getId). */
    private static function user(string $role, int $id): object
    {
        return new class ($role, $id) {
            public function __construct(private string $role, private int $id)
            {
            }

            public function getRole(): string
            {
                return $this->role;
            }

            public function getId(): int
            {
                return $this->id;
            }
        };
    }

    /** R10: the assertion judges the role it is asked about, not the logged-in identity. */
    public function testTheAssertionJudgesTheUserItIsAskedAbout(): void
    {
        $assertion = $this->assertion();
        $acl = Acl::core();
        $this->actor = new Actor(Actor::PROPOSER, 3); // the identity owns the draft
        $this->states[10] = self::rea(null, false, 3);
        $item = self::entity('Omeka\Entity\Item', 10);
        $this->assertFalse($assertion->assert($acl, self::user('rea_proponente', 3), $item, 'update'));
        $this->assertTrue(
            $assertion->assert($acl, self::user('rea_proponente', 4), $item, 'update'),
            'another proposer is refused even while the owner is logged in'
        );
        $this->assertFalse($assertion->assert($acl, self::user('global_admin', 4), $item, 'delete'));
        // A role that is not a user (a role id, a GenericRole) falls back to the identity.
        $this->assertFalse($assertion->assert($acl, 'rea_proponente', $item, 'update'));
        $this->actor = new Actor(Actor::PROPOSER, 4);
        $this->assertTrue($assertion->assert($acl, 'rea_proponente', $item, 'update'));
    }

    public function testAnEntityWithoutIdIsNotDenied(): void
    {
        $assertion = $this->assertion();
        $this->actor = new Actor(Actor::OTHER, 4);
        $entity = new class () {
            public function getId(): ?int
            {
                return null;
            }

            public function getResourceId(): string
            {
                return 'Omeka\Entity\Item';
            }
        };
        $this->assertFalse($assertion->assert(Acl::core(), 'rea_proponente', $entity, 'update'));
    }

    public function testAnUnknownEntityClassIsNotDenied(): void
    {
        $assertion = $this->assertion();
        $this->actor = new Actor(Actor::OTHER, 4);
        $this->states[10] = self::rea('Propuesto', false);
        foreach (['update', 'delete'] as $privilege) {
            $this->assertFalse(
                $assertion->assert(Acl::core(), 'rea_proponente', self::entity('Omeka\Entity\ItemSet', 10), $privilege)
            );
        }
    }

    public function testProposerCannotDeleteMediaOfTheirProposedRea(): void
    {
        $acl = $this->acl();
        $this->actor = new Actor(Actor::PROPOSER, 3);
        $this->states[10] = self::rea('Propuesto', false);
        $this->assertFalse($acl->isAllowed('rea_proponente', self::entity('Omeka\Entity\Media', 110), 'delete'));
    }

    public function testTheAdminIsNeverDenied(): void
    {
        $assertion = $this->assertion();
        $this->actor = new Actor(Actor::ADMIN, 1);
        foreach (['Propuesto', 'Publicado', 'Descartado', null] as $status) {
            $this->states[10] = self::rea($status, 'Publicado' === $status);
            foreach (['update', 'delete'] as $privilege) {
                $this->assertFalse(
                    $assertion->assert(Acl::core(), 'global_admin', self::entity('Omeka\Entity\Item', 10), $privilege),
                    "$status $privilege"
                );
                $this->assertFalse(
                    $assertion->assert(Acl::core(), 'global_admin', self::entity('Omeka\Entity\Media', 110), $privilege)
                );
            }
        }
    }

    public function testCuratorCannotUpdateADiscardedRea(): void
    {
        $acl = $this->acl();
        $this->actor = new Actor(Actor::CURATOR, 5);
        $this->states[10] = self::rea('Descartado', false);
        $this->assertFalse($acl->isAllowed('rea_curador', self::entity('Omeka\Entity\Item', 10), 'update'));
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

    public function testOmekaOffersNoEditOfTheCurriculumToTheReaRoles(): void
    {
        $acl = $this->acl();
        $cases = [
            'a term' => [new ReaState(10, 'cur:Criterio', [13], null, true, 1), false],
            'a term outside the site' => [new ReaState(10, 'cur:Criterio', [], null, true, 1), false],
            'an axis' => [new ReaState(10, 'schema:DefinedTerm', [13], null, true, 1), false],
            'an item of another site' => [new ReaState(10, 'schema:DefinedTerm', [4], null, true, 1), true],
            'a REA draft also in the site' => [self::rea(null, false, 3, [9, 13]), true],
        ];
        foreach ($cases as $case => [$state, $allowed]) {
            $this->states[10] = $state;
            foreach (['rea_proponente' => Actor::PROPOSER, 'rea_curador' => Actor::CURATOR] as $role => $kind) {
                $this->actor = new Actor($kind, 3);
                $item = self::entity('Omeka\Entity\Item', 10);
                $this->assertSame($allowed, $acl->isAllowed($role, $item, 'update'), "{$role}, {$case}");
            }
        }
    }
}
