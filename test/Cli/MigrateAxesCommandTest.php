<?php

declare(strict_types=1);

namespace OERManager\Test\Cli;

use OERManager\Cli\MigrateAxesCommand;
use OERManager\Service\CurriculumSearch;
use OERManager\Service\MasterViewQuery;
use OERManager\Service\RecatalogService;
use OERManager\Test\Support\CliHarness;
use Omeka\Api\Manager;
use Omeka\Api\Response;
use Omeka\Settings\Settings;
use PHPUnit\Framework\TestCase;

/** TASK-086: oer:migrate-axes. */
final class MigrateAxesCommandTest extends TestCase
{
    private string $dir;
    private int $configured = 50;
    /** @var array<int,list<int>> */
    private array $stored = [10 => [1], 11 => [3]];
    private int $writes = 0;
    /** Whether the report already existed when the first write came. */
    private ?bool $reportedFirst = null;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/oer_axes_' . bin2hex(random_bytes(6));
        mkdir($this->dir);
        file_put_contents($this->dir . '/map.json', json_encode([
            'themes' => [['id' => 'tematica:a', 'replaces' => ['Uno']]], 'retired' => ['Fuera'],
        ]));
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*') ?: []);
        rmdir($this->dir);
    }

    private static function axis(int $id, string $title, ?string $identifier): object
    {
        return new class ($id, $title, $identifier) {
            public function __construct(private int $id, private string $title, private ?string $identifier)
            {
            }
            public function id(): int
            {
                return $this->id;
            }
            public function displayTitle(): string
            {
                return $this->title;
            }
            public function value(string $term): ?string
            {
                return 'dcterms:identifier' === $term ? $this->identifier : null;
            }
        };
    }

    private function cli(): CliHarness
    {
        $user = new class {
            public function name(): string
            {
                return 'Curadora';
            }
            public function role(): string
            {
                return 'rea_curador';
            }
        };
        $sets = [50 => [self::axis(1, 'Uno', null), self::axis(3, 'Fuera', null)],
            60 => [self::axis(101, 'A', 'tematica:a')]];
        $api = $this->createMock(Manager::class);
        $api->method('search')->willReturnCallback(fn (string $resource, array $query) => new Response(match (true) {
            'users' === $resource => 'cur@example.org' === $query['email'] ? [$user] : [],
            isset($query['resource_class_id']) => array_keys($this->stored),
            default => $sets[(int) $query['property'][0]['text']] ?? [],
        }));
        $query = $this->createMock(MasterViewQuery::class);
        $query->method('buildSearchParams')->willReturn(['resource_class_id' => 9]);
        $recatalog = $this->createMock(RecatalogService::class);
        $recatalog->method('preview')->willReturnCallback(
            fn (int $id): array => ['dcterms:relation' => ['current' => $this->stored[$id]]]
        );
        $recatalog->method('apply')->willReturnCallback(function (int $id, array $terms): array {
            $this->reportedFirst ??= [] !== glob($this->dir . '/map.migration-*.json');
            $this->stored[$id] = $terms['dcterms:relation'];
            $this->writes++;
            return ['updated' => true, 'event' => ['when' => 'T' . $id]];
        });
        $settings = $this->createMock(Settings::class);
        $settings->method('get')->willReturnCallback(
            fn (string $name) => CurriculumSearch::AXIS_SETTING === $name ? $this->configured : null
        );
        return new CliHarness(['Omeka\\ApiManager' => $api, 'Omeka\\Settings' => $settings,
            MasterViewQuery::class => $query, RecatalogService::class => $recatalog]);
    }

    private function input(array $extra = []): array
    {
        return $extra + ['source' => $this->dir . '/map.json', 'from' => '50', 'to' => '60', 'as' => 'cur@example.org'];
    }

    public function testItOnlyReportsUnlessToldToWrite(): void
    {
        $cli = $this->cli();
        $this->assertSame(0, $cli->run(new MigrateAxesCommand(), $this->input()));
        $this->assertSame(0, $this->writes);
        $report = json_decode((string) file_get_contents($this->dir . '/map.dry-run.json'), true);
        $this->assertSame([50, 60], [$report['from'], $report['to']]);
        $this->assertSame([[101], []], array_column($report['resources'], 'after'));
        $this->assertStringContainsString('1 no_axis', implode(' ', array_column($cli->messages, 1)));
    }

    /** RecatalogService validates the axes against the configured set, so the setting goes first. */
    public function testWritingNeedsTheSettingToPointToTheDestination(): void
    {
        try {
            $this->cli()->run(new MigrateAxesCommand(), $this->input(['write' => true]));
            $this->fail('It must refuse.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString(CurriculumSearch::AXIS_SETTING, $e->getMessage());
        }
        $this->assertSame(0, $this->writes);
    }

    public function testItMigratesAndItsReportRevertsIt(): void
    {
        $this->configured = 60;
        $this->assertSame(0, $this->cli()->run(new MigrateAxesCommand(), $this->input(['write' => true])));
        $this->assertSame([10 => [101], 11 => []], $this->stored);
        $this->assertTrue($this->reportedFirst);

        [$report] = glob($this->dir . '/map.migration-*.json');
        $revert = ['source' => $report, 'revert' => true, 'as' => 'cur@example.org', 'write' => true];
        $this->configured = 50;
        $this->assertSame(0, $this->cli()->run(new MigrateAxesCommand(), $revert));
        $this->assertSame([10 => [1], 11 => [3]], $this->stored);
    }

    public function testAMapWithGapsWritesNothing(): void
    {
        $this->configured = 60;
        file_put_contents($this->dir . '/map.json', json_encode(['themes' => [], 'retired' => ['Fuera']]));
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Uno');
        $this->cli()->run(new MigrateAxesCommand(), $this->input(['write' => true]));
    }
}
