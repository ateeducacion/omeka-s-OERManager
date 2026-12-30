<?php

declare(strict_types=1);

namespace OERManager\Test\Job;

use OERManager\Job\ImportLotJob;
use OERManager\Service\Import\LotImporter;
use OERManager\Service\Import\PackedJson;
use OERManager\Test\Support\JobHarness;
use Omeka\Api\Manager;
use Omeka\Api\Response;
use PHPUnit\Framework\TestCase;

/** TASK-118: the import of oer:import-lot, as a job launched from the administration. */
final class ImportLotJobTest extends TestCase
{
    use JobHarness;

    private const LOT = [
        'format' => 'oermanager-lot/1',
        'lot' => ['key' => 'rd-01', 'title' => 'Lote 1'],
        'resources' => [['key' => 'formidable:1', 'dcterms:title' => 'Uno']],
    ];

    private ?int $owner = null;
    private ?array $options = null;
    /** @var list<string> */
    private array $sql = [];
    private mixed $lockAnswer = 1;
    private string $role = 'rea_curador';
    private bool $active = true;
    private ?\Throwable $importFails = null;

    private function runJob(array $args = []): void
    {
        $importer = $this->createMock(LotImporter::class);
        $importer->method('import')->willReturnCallback(function (array $parsed, array $options): array {
            $this->options = $options;
            if (null !== $this->importFails) {
                throw $this->importFails;
            }
            $row = ['key' => $parsed['records'][0]['key'], 'outcome' => 'created', 'item' => 12];
            $options['onRow']($row, 1, 1);
            return ['format' => LotImporter::RESULT_FORMAT, 'lot' => 'rd-01', 'resources' => [$row]];
        });
        $user = new class ($this->role, $this->active) {
            public function __construct(private string $role, private bool $active)
            {
            }
            public function id(): int
            {
                return 42;
            }
            public function name(): string
            {
                return 'Curadora';
            }
            public function role(): string
            {
                return $this->role;
            }
            public function isActive(): bool
            {
                return $this->active;
            }
        };
        $api = $this->createMock(Manager::class);
        $api->method('read')->willReturn(new Response($user));
        $connection = new class (function (string $sql): mixed {
            $this->sql[] = $sql;
            if ($this->lockAnswer instanceof \Throwable) {
                throw $this->lockAnswer;
            }
            return $this->lockAnswer;
        }) {
            public function __construct(private \Closure $answer)
            {
            }
            public function fetchOne(string $sql): mixed
            {
                return ($this->answer)($sql);
            }
        };
        $this->performJob(ImportLotJob::class, $args + [
            'lot_key' => 'rd-01', 'lot' => PackedJson::pack(self::LOT), 'dry_run' => false, 'site' => 3,
            'curator' => 42, 'hosts' => ['.gobiernodecanarias.org'], 'max_mb' => 50,
        ], [
            'Omeka\ApiManager' => $api,
            'Omeka\Connection' => $connection,
            LotImporter::FACTORY => function (int $owner) use ($importer): LotImporter {
                $this->owner = $owner;
                return $importer;
            },
        ]);
    }

    public function testImportsAsTheCuratorAndKeepsTheReportInItsArguments(): void
    {
        $this->runJob();

        $this->assertSame(42, $this->owner);
        $this->assertSame([3, 'Curadora', 50 * 1024 * 1024, false], [$this->options['site'],
            $this->options['contributor'], $this->options['maxBytes'], $this->options['dryRun']]);
        $this->assertNull($this->options['policy']->refusal('https://www3.gobiernodecanarias.org/a.pdf'));
        $this->assertSame('host not allowed', $this->options['policy']->refusal('https://example.org/a.pdf'));
        $this->assertFalse($this->options['shouldStop']());

        $this->assertSame('created', PackedJson::unpack($this->jobArgs['result'])['resources'][0]['outcome']);
        $this->assertSame(['created' => 1], $this->jobArgs['counts']);
        $this->assertSame('rd-01', $this->jobArgs['lot_key'], 'the arguments it came with stay');
        $this->assertSame([['info', '1/1 formidable:1: created, item 12']], $this->jobLog);
    }

    /** Two imports at once could both miss the other's resources and create them twice. */
    public function testOnlyOneImportWritesAtATime(): void
    {
        $this->lockAnswer = 0;
        try {
            $this->runJob();
            $this->fail('expected a refusal');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('another import', $e->getMessage());
        }
        $this->assertNull($this->options);
    }

    /** GET_LOCK answers NULL on an error, and a broken connection throws: neither is a lock. */
    public function testALockThatFailsStopsTheImport(): void
    {
        foreach ([null, new \RuntimeException('MySQL server has gone away')] as $this->lockAnswer) {
            try {
                $this->runJob();
                $this->fail('expected a refusal');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('Nothing was imported', $e->getMessage());
            }
        }
        $this->assertNull($this->options);
    }

    public function testTheLockIsReleasedAlsoWhenTheImportFails(): void
    {
        $this->importFails = new \LogicException('broken');
        try {
            $this->runJob();
            $this->fail('expected the failure of the import');
        } catch (\LogicException $e) {
        }
        $this->assertStringContainsString('GET_LOCK', $this->sql[0]);
        $this->assertStringContainsString('RELEASE_LOCK', $this->sql[1]);
    }

    /** The development database (SQLite) has no such lock; the screen already refuses a second import. */
    public function testADatabaseWithoutLocksImportsAnyway(): void
    {
        $this->lockAnswer = new \RuntimeException('no such function: GET_LOCK');
        $this->runJob();
        $this->assertArrayHasKey('result', $this->jobArgs);
    }

    public function testASimulationChecksTheFilesAndNeedsNoLock(): void
    {
        $this->runJob(['dry_run' => true]);
        $this->assertTrue($this->options['dryRun']);
        $this->assertTrue($this->options['probe']);
        $this->assertSame([], $this->sql);
    }

    /** The person may have lost the role between the simulation and the import. */
    public function testRefusesAnOwnerWhoIsNoLongerACurator(): void
    {
        foreach ([['editor', true], ['rea_curador', false]] as [$this->role, $this->active]) {
            try {
                $this->runJob();
                $this->fail('expected a refusal');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('curator', $e->getMessage());
            }
        }
        $this->assertNull($this->options);
    }

    public function testRefusesALotItCannotRead(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->runJob(['lot' => 'broken']);
    }
}
