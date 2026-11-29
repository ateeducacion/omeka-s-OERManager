<?php

declare(strict_types=1);

namespace OERManager\Test\Service\Workflow;

use OERManager\Service\Workflow\Actor;
use PHPUnit\Framework\TestCase;

final class ActorResolverTest extends TestCase
{
    private static function auth(?object $identity): object
    {
        return new class ($identity) {
            public function __construct(public ?object $identity)
            {
            }

            public function getIdentity(): ?object
            {
                return $this->identity;
            }
        };
    }

    private static function identity(string $role, int $id): object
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

    public function testResolvesTheRoleAndIdOfTheIdentity(): void
    {
        $actor = Actor::resolver(self::auth(self::identity('rea_curador', 5)))();
        $this->assertSame(Actor::CURATOR, $actor->kind);
        $this->assertSame(5, $actor->userId);
    }

    public function testNoIdentityIsOther(): void
    {
        $actor = Actor::resolver(self::auth(null))();
        $this->assertSame(Actor::OTHER, $actor->kind);
        $this->assertNull($actor->userId);
    }

    public function testTheSameClosureSeesLaterIdentityChanges(): void
    {
        $auth = self::auth(null);
        $resolve = Actor::resolver($auth);
        $this->assertSame(Actor::OTHER, $resolve()->kind);
        $auth->identity = self::identity('rea_proponente', 3);
        $this->assertSame(Actor::PROPOSER, $resolve()->kind);
        $this->assertSame(3, $resolve()->userId);
    }
}
