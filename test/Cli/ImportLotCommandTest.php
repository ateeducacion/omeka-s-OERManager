<?php

declare(strict_types=1);

namespace OERManager\Test\Cli;

use OERManager\Cli\ImportLotCommand;
use OERManager\Service\Import\LotImporter;
use OERManager\Service\Import\LotUrlPolicy;
use OERManager\Test\Support\CliHarness;
use Omeka\Api\Exception\NotFoundException;
use Omeka\Api\Manager;
use Omeka\Api\Response;
use PHPUnit\Framework\TestCase;

/** TASK-072: oer:import-lot (spec 2026-12-18, section 5). */
final class ImportLotCommandTest extends TestCase
{
    private string $dir;
    private ?array $received = null;
    private ?int $owner = null;
    private array $outcomes = ['created'];
    /** @var list<string> */
    private array $sql = [];
    private int $lockAnswer = 1;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/oer_import_lot_' . bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*') ?: []);
        rmdir($this->dir);
    }

    private function lotFile(string $name = 'lote.json', ?array $lot = null): string
    {
        $path = $this->dir . '/' . $name;
        file_put_contents($path, json_encode($lot ?? [
            'format' => 'oermanager-lot/1',
            'lot' => ['key' => 'rd-01', 'title' => 'Lote 1'],
            'resources' => [['key' => 'formidable:1', 'dcterms:title' => 'Uno']],
        ]));
        return $path;
    }

    private function cli(string $role = 'rea_curador'): CliHarness
    {
        // The command reads only id(), name() and role() (UserRepresentation has no test stub).
        $user = new class ($role) {
            public function __construct(private string $role)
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
        };
        $api = $this->createMock(Manager::class);
        $api->method('search')->willReturnCallback(static fn (string $r, array $q) => new Response(
            'users' === $r && 'cur@example.org' === ($q['email'] ?? null) ? [$user] : []
        ));
        $api->method('read')->willReturnCallback(static function (string $r, $id) {
            if ('sites' === $r && 3 === (int) $id) {
                return new Response((object) ['id' => 3]);
            }
            throw new NotFoundException('missing');
        });
        $importer = $this->createMock(LotImporter::class);
        $importer->method('import')->willReturnCallback(function (array $parsed, array $options) {
            $this->received = $options;
            return ['format' => LotImporter::RESULT_FORMAT, 'lot' => 'rd-01', 'item_set' => 812, 'dry_run' => false,
                'unknown_keys' => [], 'resources' => array_map(
                    static fn (string $o): array => ['key' => 'formidable:1', 'outcome' => $o],
                    $this->outcomes
                )];
        });
        $connection = new class (function (string $sql): int {
            $this->sql[] = $sql;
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
        return new CliHarness([
            'Omeka\\ApiManager' => $api,
            'Omeka\\Connection' => $connection,
            LotImporter::FACTORY => function (int $ownerId) use ($importer) {
                $this->owner = $ownerId;
                return $importer;
            },
        ]);
    }

    private static function input(string $file, array $extra = []): array
    {
        return $extra + ['source' => $file, 'site' => '3', 'as' => 'cur@example.org',
            'allowHost' => 'www3.gobiernodecanarias.org,.gobiernodecanarias.org'];
    }

    public function testImportsAsTheCuratorAndWritesTheResultNextToTheLot(): void
    {
        $cli = $this->cli();
        $file = $this->lotFile();
        $this->assertSame(0, $cli->run(new ImportLotCommand(), self::input($file)));

        $this->assertSame(42, $this->owner);
        $this->assertSame(3, $this->received['site']);
        $this->assertSame('Curadora', $this->received['contributor']);
        $this->assertFalse($this->received['dryRun']);
        $this->assertSame(1024 * 1024 * 1024, $this->received['maxBytes']);
        $this->assertInstanceOf(LotUrlPolicy::class, $this->received['policy']);
        $this->assertNull($this->received['policy']->refusal('https://sub.gobiernodecanarias.org/a.pdf'));
        $result = json_decode((string) file_get_contents($this->dir . '/resultado.json'), true);
        $this->assertSame('rd-01', $result['lot']);
    }

    /** TASK-118: the same lock as the job of the administration, so the two never write at once. */
    public function testDoesNotImportWhileAnotherImportRuns(): void
    {
        $file = $this->lotFile();
        $this->assertSame(0, $this->cli()->run(new ImportLotCommand(), self::input($file)));
        $this->assertStringContainsString('GET_LOCK', $this->sql[0]);
        $this->assertStringContainsString('RELEASE_LOCK', $this->sql[1]);

        $this->sql = [];
        $this->lockAnswer = 0;
        $this->received = null;
        $this->assertSame(0, $this->cli()->run(new ImportLotCommand(), self::input($file, ['dryRun' => true])));
        $this->assertSame([], $this->sql, 'a dry run needs no lock');

        $this->received = null;
        try {
            $this->cli()->run(new ImportLotCommand(), self::input($file));
            $this->fail('expected a refusal');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('another import', $e->getMessage());
        }
        $this->assertNull($this->received);
    }

    public function testASplitLotGetsItsOwnResultFileAndFailuresExitOne(): void
    {
        $this->outcomes = ['created', 'failed'];
        $cli = $this->cli();
        $file = $this->lotFile('lote-02.json');
        $this->assertSame(1, $cli->run(new ImportLotCommand(), self::input($file, ['dryRun' => true, 'maxMb' => '50'])));
        // A dry run never overwrites the result of a real run.
        $this->assertFileExists($this->dir . '/resultado-02.dry-run.json');
        $this->assertFileDoesNotExist($this->dir . '/resultado-02.json');
        $this->assertTrue($this->received['dryRun']);
        $this->assertSame(50 * 1024 * 1024, $this->received['maxBytes']);
    }

    public function testARerunKeepsTheResultOfTheEarlierRun(): void
    {
        $file = $this->lotFile('lote-02.json');
        $target = $this->dir . '/resultado-02.json';
        $kept = $this->dir . '/resultado-02.20261221-103000';
        $run = function (string $outcome) use ($file, $target): void {
            $this->outcomes = [$outcome];
            $this->assertSame(0, $this->cli()->run(new ImportLotCommand(), self::input($file)));
            touch($target, (new \DateTimeImmutable('2026-12-21 10:30:00'))->getTimestamp());
        };
        $outcome = static fn (string $path): string =>
            json_decode((string) file_get_contents($path), true)['resources'][0]['outcome'];

        $run('created');
        $run('skipped');
        // The current name is always the last run; the earlier one keeps its own time.
        $this->assertSame('skipped', $outcome($target));
        $this->assertSame('created', $outcome($kept . '.json'));

        // Two results of the same second: neither is lost.
        $run('would_create');
        $this->assertSame('would_create', $outcome($target));
        $this->assertSame('created', $outcome($kept . '.json'));
        $this->assertSame('skipped', $outcome($kept . '-2.json'));
    }

    public function testAnEarlierResultThatCannotBeKeptIsNotOverwritten(): void
    {
        if (function_exists('posix_geteuid') && 0 === posix_geteuid()) {
            $this->markTestSkipped('root ignores directory permissions');
        }
        $file = $this->lotFile();
        file_put_contents($this->dir . '/resultado.json', 'earlier');
        chmod($this->dir, 0555);
        try {
            $this->cli()->run(new ImportLotCommand(), self::input($file));
            $this->fail('expected a refusal');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('not overwritten', $e->getMessage());
        } finally {
            chmod($this->dir, 0755);
        }
        $this->assertSame('earlier', file_get_contents($this->dir . '/resultado.json'));
    }

    public function testADryRunReplacesTheEarlierDryRun(): void
    {
        $file = $this->lotFile();
        $this->cli()->run(new ImportLotCommand(), self::input($file, ['dryRun' => true]));
        $this->cli()->run(new ImportLotCommand(), self::input($file, ['dryRun' => true]));
        $this->assertSame([$this->dir . '/resultado.dry-run.json'], glob($this->dir . '/resultado*'));
    }

    public function testAFileLevelProblemImportsNothing(): void
    {
        $cli = $this->cli();
        $file = $this->lotFile('lote.json', ['format' => 'otro', 'lot' => [], 'resources' => []]);
        try {
            $cli->run(new ImportLotCommand(), self::input($file));
            $this->fail('expected a refusal');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('format', $e->getMessage());
        }
        $this->assertNull($this->received);
    }

    /** @return iterable<string, array{array<string,mixed>, string, string}> */
    public static function refusals(): iterable
    {
        yield 'no site' => [['site' => null], 'rea_curador', '--site'];
        yield 'unknown site' => [['site' => '9'], 'rea_curador', 'site 9'];
        yield 'no user' => [['as' => null], 'rea_curador', '--as'];
        yield 'unknown user' => [['as' => 'nadie@example.org'], 'rea_curador', 'nadie@example.org'];
        yield 'not a curator' => [[], 'rea_proponente', 'curator'];
        yield 'no hosts' => [['allowHost' => null], 'rea_curador', '--allow-host'];
        yield 'bad size' => [['maxMb' => '0'], 'rea_curador', '--max-mb'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('refusals')]
    public function testRefusesWithoutWhatTheImportNeeds(array $override, string $role, string $message): void
    {
        $cli = $this->cli($role);
        $input = array_filter(array_merge(self::input($this->lotFile()), $override), static fn ($v) => null !== $v);
        try {
            $cli->run(new ImportLotCommand(), $input);
            $this->fail('expected a refusal');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }
        $this->assertNull($this->received);
    }
}
