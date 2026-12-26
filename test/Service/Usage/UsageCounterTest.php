<?php

declare(strict_types=1);

namespace OERManager\Test\Service\Usage;

use Laminas\Http\Response;
use OERManager\Controller\Site\UsageController;
use OERManager\Service\GovernanceSettings;
use OERManager\Service\ReaSite;
use OERManager\Service\Usage\UsageCounter;
use OERManager\Service\Usage\UsageStore;
use OERManager\Service\Workflow\ReaState;
use OERManager\Service\Workflow\ReaStateReader;
use Omeka\Settings\Settings;
use PHPUnit\Framework\TestCase;

/** TASK-112, ADR-0051: what counts as a use, and what the public address accepts. */
final class UsageCounterTest extends TestCase
{
    /** @var list<array{string,int}> */
    private array $added = [];

    private function counter(bool $on = true, bool $public = true, array $sites = [9]): UsageCounter
    {
        $settings = new Settings();
        $settings->set(GovernanceSettings::COUNT_USAGE, $on);
        $store = $this->createMock(UsageStore::class);
        $store->method('add')->willReturnCallback(function (string $kind, int $id): bool {
            $this->added[] = [$kind, $id];
            return true;
        });
        $store->method('totals')->willReturn([7 => ['open' => 1, 'download' => 0]]);
        $states = $this->createMock(ReaStateReader::class);
        $states->method('item')->willReturnCallback(static fn (int $id): ReaState => 7 === $id
            ? new ReaState(7, 'lrmi:LearningResource', $sites, 'Publicado', $public, 3)
            : ReaState::none());
        $site = $this->createMock(ReaSite::class);
        $site->method('governingSiteId')->willReturn(9);
        return new UsageCounter($settings, $store, $states, $site);
    }

    private static function user(int $id, string $role): object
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

    public function testItIsOffUntilTurnedOn(): void
    {
        $counter = $this->counter(false);
        $this->assertFalse($counter->counts(7, null));
        $this->assertNull($counter->totals());
        $this->assertSame([7 => ['open' => 1, 'download' => 0]], $this->counter()->totals());
    }

    public function testOnlyAPublicReaCounts(): void
    {
        $this->assertTrue($this->counter()->counts(7, null));
        $this->assertFalse($this->counter()->counts(8, null));
        $this->assertFalse($this->counter()->counts(0, null));
        $this->assertFalse($this->counter(true, false)->counts(7, null));
    }

    public function testNeitherItsOwnerNorTheTeamCount(): void
    {
        $counter = $this->counter();
        $this->assertFalse($counter->counts(7, self::user(3, 'rea_proponente')));
        $this->assertTrue($counter->counts(7, self::user(4, 'rea_proponente')));
        $this->assertFalse($counter->counts(7, self::user(4, 'rea_curador')));
        $this->assertFalse($counter->counts(7, self::user(1, 'global_admin')));
    }

    /** @return iterable<string, array{bool, ?string, int}> */
    public static function requests(): iterable
    {
        yield 'the page itself' => [true, 'same-origin', 1];
        yield 'a browser without the header' => [true, null, 1];
        yield 'another site' => [true, 'cross-site', 0];
        yield 'a link' => [false, 'same-origin', 0];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('requests')]
    public function testTheAddressAnswersTheSameToEverybody(bool $post, ?string $site, int $expected): void
    {
        $controller = new UsageController($this->counter());
        $controller->plugins = [
            'request' => new class ($post, $site) {
                public function __construct(private bool $post, private ?string $site)
                {
                }
                public function isPost(): bool
                {
                    return $this->post;
                }
                public function getHeader(string $name): object|false
                {
                    return null === $this->site ? false : new class ($this->site) {
                        public function __construct(private string $value)
                        {
                        }
                        public function getFieldValue(): string
                        {
                            return $this->value;
                        }
                    };
                }
            },
            'response' => new Response(),
            'params' => new class {
                public function fromPost(string $key): string
                {
                    return ['kind' => 'o', 'id' => '7'][$key];
                }
            },
            'identity' => null,
        ];
        $controller->indexAction();
        $this->assertCount($expected, $this->added);
    }
}
