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

    public function testUnknownActionIsRefusedForEveryoneIncludingAdministrators(): void
    {
        $draft = self::rea(ReaState::DRAFT);
        $this->assertSame(P::ROLE, P::denial('bogus', $draft, self::actor(Actor::ADMIN)));
        $this->assertSame(P::ROLE, P::denial('bogus', $draft, self::actor(Actor::CURATOR)));
        $this->assertSame(P::ROLE, P::denial('bogus', $draft, self::actor(Actor::PROPOSER)));
    }

    public function testActorRejectsAnUnknownKind(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Actor('bogus', 1);
    }

    public function testProposerWithoutIdentityCannotEditAnOwnerlessDraft(): void
    {
        $ownerless = new ReaState(10, 'lrmi:LearningResource', [9], null, false, null);
        $this->assertSame(P::NOT_OWNER, P::denial(P::EDIT, $ownerless, new Actor(Actor::PROPOSER, null)));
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
