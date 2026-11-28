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
            fn () => $this->actor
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
