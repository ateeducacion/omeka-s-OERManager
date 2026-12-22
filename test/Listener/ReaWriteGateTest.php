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
        $this->expectExceptionMessage('solo lo cambian los perfiles de recursos educativos');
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

    private static function deleteEvent(string $resource, mixed $id): Event
    {
        return (new Event())->setParam('request', new Request(Request::DELETE, $resource, [], $id));
    }

    public function testDeleteWithCriteriaArrayIdIsGatedOnThatItem(): void
    {
        $gate = $this->gate();
        $this->actor = new Actor(Actor::PROPOSER, 3);
        $this->states[10] = self::rea('Propuesto');
        $this->expectException(PermissionDeniedException::class);
        $gate->beforeDelete(self::deleteEvent('items', ['id' => 10]));
    }

    public function testDeleteWithOtherCriteriaShapesIsRefusedForNonAdmins(): void
    {
        $gate = $this->gate();
        $this->actor = new Actor(Actor::PROPOSER, 3);
        $this->expectException(PermissionDeniedException::class);
        $gate->beforeDelete(self::deleteEvent('items', ['o:title' => 'x']));
    }

    public function testDeleteWithStringIdIsGatedAsThatItem(): void
    {
        $gate = $this->gate();
        $this->actor = new Actor(Actor::PROPOSER, 3);
        $this->states[10] = self::rea('Propuesto');
        $this->expectException(PermissionDeniedException::class);
        $gate->beforeDelete(self::deleteEvent('items', '10'));
    }

    public function testAdministratorMayDeleteWithAnArrayId(): void
    {
        $gate = $this->gate();
        $this->actor = new Actor(Actor::ADMIN, 1);
        $this->states[10] = self::rea('Propuesto');
        $gate->beforeDelete(self::deleteEvent('items', ['o:title' => 'x']));
        $gate->beforeDelete(self::deleteEvent('items', ['id' => 10]));
        $this->addToAssertionCount(1);
    }
}
