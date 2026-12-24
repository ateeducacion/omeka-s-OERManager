<?php

declare(strict_types=1);

namespace OERManager\Test\Listener;

use Laminas\EventManager\Event;
use OERManager\Listener\ReaWriteGuard;
use OERManager\Service\Curriculum\CurriculumProtection;
use OERManager\Service\Curriculum\CurriculumSite;
use OERManager\Service\Curriculum\CurriculumTerms;
use OERManager\Service\CurriculumSearch;
use OERManager\Service\ReaSite;
use OERManager\Service\Workflow\Actor;
use OERManager\Service\Workflow\ReaState;
use OERManager\Service\Workflow\ReaStateReader;
use OERManager\Service\Workflow\WorkflowScope;
use Omeka\Api\Request;
use Omeka\Settings\Settings;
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
        array $mediaPublic = [],
        array $itemSetIds = [],
        ?int $axesSetId = null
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
        if (null !== $axesSetId) {
            $values[] = new class (self::member('schema:inDefinedTermSet'), self::site($axesSetId)) {
                public function __construct(private object $property, private object $target)
                {
                }

                public function getProperty(): object
                {
                    return $this->property;
                }

                public function getValueResource(): object
                {
                    return $this->target;
                }
            };
        }
        $itemSets = array_map([self::class, 'site'], $itemSetIds);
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

        return new class ($id, self::member($class), $sites, $values, $public, $ownerId, $media, $itemSets) {
            public function __construct(
                private ?int $id,
                private ?object $class,
                private object $sites,
                private array $values,
                private bool $public,
                private ?int $ownerId,
                private array $media,
                private array $itemSets
            ) {
            }

            public function getItemSets(): array
            {
                return $this->itemSets;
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

    /** Site 13 is «Currículo», item set 40 the curriculum and item 50 the set of axes (ADR-0039). */
    private static function curriculum(): CurriculumProtection
    {
        $settings = new Settings();
        $settings->set(CurriculumSite::SETTING, 13);
        $settings->set(CurriculumTerms::SCHEME_SETTING, 40);
        $settings->set(CurriculumSearch::AXIS_SETTING, 50);
        return new CurriculumProtection($settings);
    }

    private function guard(?int $reaSite = 9, ?ReaStateReader $reader = null): ReaWriteGuard
    {
        $this->scope = new WorkflowScope();
        $reader ??= $this->createStub(ReaStateReader::class);
        $reader->method('item')->willReturnCallback(fn (int $id) => $this->states[$id] ?? ReaState::none());
        $site = $this->createStub(ReaSite::class);
        $site->method('governingSiteId')->willReturn($reaSite);
        return new ReaWriteGuard(
            $reader,
            $site,
            $this->scope,
            fn () => $this->actor,
            fn (int $id) => self::site($id),
            self::curriculum()
        );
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

    /** @return array<string, array{0:?string,1:list<int>,2:list<int>,3:?int,4:bool}> */
    public static function forgedTerms(): array
    {
        return [
            'a cur: class' => ['cur:SaberBasico', [9], [], null, true],
            'in the «Currículo» site' => ['dctype:Text', [13], [], null, true],
            'in the curriculum item set' => ['dctype:Text', [9], [40], null, true],
            'an axis of the REA site' => ['schema:DefinedTerm', [9], [], 50, true],
            'a REA made an axis' => ['lrmi:LearningResource', [9], [], 50, true],
            'a term of another set' => ['schema:DefinedTerm', [9], [41], 51, false],
            'a REA also in the «Currículo» site' => ['lrmi:LearningResource', [13], [], null, false],
        ];
    }

    /** ADR-0039: terms and axes come only from an administrator or EducationalCurriculum. */
    #[\PHPUnit\Framework\Attributes\DataProvider('forgedTerms')]
    public function testReaRolesCannotForgeATermOrAnAxis(
        ?string $class,
        array $sites,
        array $itemSets,
        ?int $axesSet,
        bool $refused
    ): void {
        $entity = static fn (?int $id) => self::entity($id, $class, $sites, [], false, 3, [], $itemSets, $axesSet);
        $expected = $refused ? [['o:resource_class', CurriculumProtection::MESSAGE]] : [];
        $this->states[10] = 'lrmi:LearningResource' === $class
            ? new ReaState(10, $class, [9], null, false, 3)
            : new ReaState(10, 'dctype:Text', [9], null, false, 3);
        foreach ([Actor::PROPOSER, Actor::CURATOR] as $kind) {
            $this->actor = new Actor($kind, 3);
            $this->hydrate($this->guard(), $entity(null), Request::CREATE);
            $this->assertSame($expected, $this->errors, "{$kind} creates");
            if ($refused) {
                $this->hydrate($this->guard(), $entity(10), Request::UPDATE);
                $this->assertSame($expected, $this->errors, "{$kind} updates");
            }
        }
        $this->actor = new Actor(Actor::ADMIN, 1);
        $this->hydrate($this->guard(), $entity(null), Request::CREATE);
        $this->assertSame([], $this->errors);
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

    public function testOtherRoleCannotTurnAnExistingItemIntoARea(): void
    {
        $this->actor = new Actor(Actor::OTHER, 50);
        $this->states[10] = new ReaState(10, 'dctype:Text', [9], null, false, 50);
        $this->hydrate($this->guard(), self::entity(10, 'lrmi:LearningResource', [9], [], false, 50), Request::UPDATE);
        $this->assertSame('o:resource_class', $this->errors[0][0] ?? null);
    }

    public function testOtherRoleCannotAddTheReaSiteToAnExistingLearningResource(): void
    {
        $this->actor = new Actor(Actor::OTHER, 50);
        $this->states[10] = new ReaState(10, 'lrmi:LearningResource', [4], null, false, 50);
        $this->hydrate($this->guard(), self::entity(10, 'lrmi:LearningResource', [4, 9], [], false, 50), Request::UPDATE);
        $this->assertSame('o:resource_class', $this->errors[0][0] ?? null);
    }

    public function testCuratorAndAdminMayTurnAnExistingPrivateItemIntoARea(): void
    {
        foreach ([new Actor(Actor::CURATOR, 5), new Actor(Actor::ADMIN, 1)] as $actor) {
            $this->actor = $actor;
            $this->states[10] = new ReaState(10, 'dctype:Text', [9], null, false, 3);
            $this->hydrate($this->guard(), self::entity(10, 'lrmi:LearningResource', [9], [], false, 3), Request::UPDATE);
            $this->assertSame([], $this->errors, $actor->kind);
        }
    }

    public function testTheMemoIsForgottenEvenWhenTheItemIsNotGoverned(): void
    {
        $this->actor = new Actor(Actor::OTHER, 50);
        $reader = $this->createMock(ReaStateReader::class);
        $reader->method('item')->willReturn(ReaState::none());
        $reader->expects($this->once())->method('forget')->with(10);
        $this->hydrate($this->guard(9, $reader), self::entity(10, 'dctype:Text', [4], [], true, 50), Request::UPDATE);
        $this->assertSame([], $this->errors);
    }

    public function testWithoutAnErrorStoreARefusalThrows(): void
    {
        $this->actor = new Actor(Actor::OTHER, 50);
        $guard = $this->guard();
        $this->expectException(\Omeka\Api\Exception\PermissionDeniedException::class);
        $guard->afterHydrateItem((new Event())
            ->setParam('entity', self::entity(null, 'lrmi:LearningResource', [9], [], false, 50))
            ->setParam('request', new Request(Request::CREATE, 'items')));
    }

    private static function mediaOf(?object $item, bool $public): object
    {
        return new class ($item, $public) {
            public function __construct(private ?object $item, private bool $public)
            {
            }

            public function getItem(): ?object
            {
                return $this->item;
            }

            public function isPublic(): bool
            {
                return $this->public;
            }

            public function setIsPublic($public): void
            {
                $this->public = (bool) $public;
            }
        };
    }

    private function hydrateMedia(ReaWriteGuard $guard, object $media): void
    {
        $guard->afterHydrateMedia((new Event())->setParam('entity', $media));
    }

    public function testMediaOfAGovernedPrivateItemStaysPrivate(): void
    {
        $this->actor = new Actor(Actor::PROPOSER, 3);
        $this->states[10] = new ReaState(10, 'lrmi:LearningResource', [9], 'Propuesto', false, 3);
        $media = self::mediaOf(self::entity(10, 'lrmi:LearningResource', [9], [], false, 3), true);
        $this->hydrateMedia($this->guard(), $media);
        $this->assertFalse($media->isPublic());
    }

    public function testMediaOfANewItemIsUntouched(): void
    {
        $this->actor = new Actor(Actor::PROPOSER, 3);
        $media = self::mediaOf(self::entity(null, 'lrmi:LearningResource', [9], [], false, 3), true);
        $this->hydrateMedia($this->guard(), $media);
        $this->assertTrue($media->isPublic());
    }

    public function testMediaOfANonGovernedItemIsUntouched(): void
    {
        $this->actor = new Actor(Actor::OTHER, 50);
        $this->states[10] = new ReaState(10, 'dctype:Text', [4], null, false, 50);
        $media = self::mediaOf(self::entity(10, 'dctype:Text', [4], [], false, 50), true);
        $this->hydrateMedia($this->guard(), $media);
        $this->assertTrue($media->isPublic());
    }
}
