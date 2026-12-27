<?php

declare(strict_types=1);

namespace OERManager\Test\Listener;

use OERManager\Listener\ReaTeamAccess;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReaTeamAccessTest extends TestCase
{
    private object $connection;

    /** @var list<list<string>> */
    private array $notices = [];

    protected function setUp(): void
    {
        $this->connection = new class {
            public array $roles = [5 => 'site_editor', 9 => 'rea_proponente'];
            public array $sites = [1 => 'REA', 13 => 'Currículo'];
            public array $permissions = [];
            public function fetchOne(string $sql, array $params): mixed
            {
                return match (true) {
                    str_contains($sql, 'FROM user') => $this->roles[$params[0]] ?? false,
                    str_contains($sql, 'FROM site_permission') => isset($this->permissions["$params[0]-$params[1]"])
                        ? 1 : false,
                    default => $this->sites[$params[0]] ?? false,
                };
            }
            public function delete(string $table, array $row): int
            {
                $key = "$row[site_id]-$row[user_id]";
                if (($this->permissions[$key] ?? null) !== $row['role']) {
                    return 0;
                }
                unset($this->permissions[$key]);
                return 1;
            }
            /** The INSERT … SELECT: only for whoever has a REA role in the database and no permission yet. */
            public function executeStatement(string $sql, array $params): int
            {
                [$site, $permission, $user, $proposer, $curator] = $params;
                $isTeam = in_array($this->roles[$user] ?? null, [$proposer, $curator], true);
                if (!$isTeam || isset($this->permissions["$site-$user"])) {
                    return 0;
                }
                $this->permissions["$site-$user"] = $permission;
                return 1;
            }
        };
    }

    public function testANewProposerGetsBothSites(): void
    {
        $this->access()->afterSave($this->event('create', $this->user(9, 'rea_proponente')));

        $this->assertSame(['1-9' => 'viewer', '13-9' => 'viewer'], $this->connection->permissions);
        $this->assertSame([['REA', 'Currículo', 'abierto']], $this->notices);
    }

    public function testAnExistingUserGetsWhatIsMissingWhenTheRoleIsGiven(): void
    {
        $this->connection->permissions = ['1-5' => 'editor'];
        $this->save(5, 'rea_curador');

        $this->assertSame(['1-5' => 'editor', '13-5' => 'viewer'], $this->connection->permissions);
    }

    /** What an administrator removes stays removed when the person saves their profile. */
    public function testSavingAUserWhoAlreadyHadTheRoleGivesNothing(): void
    {
        $this->connection->roles[5] = 'rea_proponente';
        $this->save(5, 'rea_proponente');

        $this->assertSame([], $this->connection->permissions);
        $this->assertSame([], $this->notices);
    }

    /** Issue #191: whoever changes duties is already in the team; what was removed stays removed. */
    #[DataProvider('roleSwitches')]
    public function testSwitchingRoleWithinTheTeamChangesNoPermission(string $before, string $now): void
    {
        $this->connection->roles[5] = $before;
        $this->connection->permissions = ['1-5' => 'viewer'];
        $this->save(5, $now);

        $this->assertSame(['1-5' => 'viewer'], $this->connection->permissions);
        $this->assertSame([], $this->notices);
    }

    /** @return array<string, array{string, string}> */
    public static function roleSwitches(): array
    {
        return [
            'proposer to curator' => ['rea_proponente', 'rea_curador'],
            'curator to proposer' => ['rea_curador', 'rea_proponente'],
        ];
    }

    /** ADR-0039: whoever keeps it without the role could edit the curriculum. */
    public function testLeavingTheTeamClosesOnlyTheCurriculum(): void
    {
        $this->connection->roles[5] = 'rea_curador';
        $this->connection->permissions = ['1-5' => 'editor', '13-5' => 'viewer'];
        $this->save(5, 'site_editor');

        $this->assertSame(['1-5' => 'editor'], $this->connection->permissions);
        $this->assertSame([['Currículo', 'cerrado']], $this->notices);

        $this->connection->roles[5] = 'author';
        $this->connection->permissions = ['13-5' => 'viewer'];
        $this->save(5, 'site_editor');
        $this->assertSame(['13-5' => 'viewer'], $this->connection->permissions, 'never had a REA role');
    }

    /** Somebody else takes the role away between the save and the permission. */
    public function testARoleAlreadyTakenAwayOpensNothing(): void
    {
        $access = $this->access();
        $event = $this->event('update', $this->user(5, 'rea_curador'));
        $access->afterHydrate($event);
        $this->connection->roles[5] = 'author';
        $access->afterSave($event);

        $this->assertSame([], $this->connection->permissions);
        $this->assertSame([], $this->notices);
    }

    public function testOtherRolesAndMissingSitesAreLeftAlone(): void
    {
        $this->access()->afterSave($this->event('create', $this->user(9, 'editor')));
        $this->assertSame([], $this->connection->permissions);

        $this->connection->sites = [1 => 'REA'];
        $this->access()->afterSave($this->event('create', $this->user(9, 'rea_proponente')));
        $this->assertSame(['1-9' => 'viewer'], $this->connection->permissions);
    }

    private function save(int $id, string $role): void
    {
        $access = $this->access();
        $event = $this->event('update', $this->user($id, $role));
        $access->afterHydrate($event);
        $this->connection->roles[$id] = $role;
        $access->afterSave($event);
    }

    private function access(): ReaTeamAccess
    {
        return new ReaTeamAccess(
            $this->connection,
            static fn (): int => 1,
            static fn (): int => 13,
            function (array $titles, bool $opened): void {
                $this->notices[] = [...$titles, $opened ? 'abierto' : 'cerrado'];
            }
        );
    }

    private function user(int $id, string $role): object
    {
        return new class ($id, $role) {
            public function __construct(private int $id, private string $role)
            {
            }
            public function getId(): int
            {
                return $this->id;
            }
            public function getRole(): string
            {
                return $this->role;
            }
        };
    }

    private function event(string $operation, object $user): object
    {
        $request = new class ($operation) {
            public function __construct(private string $operation)
            {
            }
            public function getOperation(): string
            {
                return $this->operation;
            }
        };
        $response = new class ($user) {
            public function __construct(private object $user)
            {
            }
            public function getContent(): object
            {
                return $this->user;
            }
        };
        return new class (['entity' => $user, 'request' => $request, 'response' => $response]) {
            public function __construct(private array $params)
            {
            }
            public function getParam(string $name): mixed
            {
                return $this->params[$name] ?? null;
            }
        };
    }
}
