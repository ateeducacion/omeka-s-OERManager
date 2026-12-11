<?php

declare(strict_types=1);

namespace OERManager\Test\Cli;

use OERManager\Cli\IntegrityCheckCommand;
use OERManager\Service\IntegrityChecker;
use OERManager\Service\IntegrityResult;
use OERManager\Service\MasterViewQuery;
use OERManager\Test\Support\CliHarness;
use OERManager\Test\Support\RepresentationFactory;
use Omeka\Api\Manager;
use Omeka\Api\Response;
use OSC\Extension\OutputFormat;
use PHPUnit\Framework\TestCase;

final class IntegrityCheckCommandTest extends TestCase
{
    use RepresentationFactory;

    private const WARNING = ['severity' => 'warning', 'code' => 'missing_license', 'field' => 'dcterms:license',
        'message' => 'Falta la licencia'];
    private const ERROR = ['severity' => 'error', 'code' => 'dead_link', 'field' => 'lrmi:teaches',
        'message' => 'Enlace roto'];

    /** @var list<array{0:string,1:mixed}> */
    private array $calls = [];

    /** @param array<int, list<array<string,string>>> $issues issues by item id; their keys are the REA */
    private function cli(array $issues, ?int $classId = 7): CliHarness
    {
        $api = $this->createMock(Manager::class);
        $api->method('search')->willReturnCallback(function ($resource, $params) use ($issues) {
            $this->calls[] = ['search', $params];
            return new Response(array_map('strval', array_keys($issues)));
        });
        $api->method('read')->willReturnCallback(function ($resource, $id) {
            $this->calls[] = ['read', $id];
            return new Response($this->item((int) $id, "REA $id"));
        });
        $checker = $this->createMock(IntegrityChecker::class);
        $checker->method('check')->willReturnCallback(
            static fn ($item, bool $links): IntegrityResult => new IntegrityResult($links ? $issues[$item->id()] : [])
        );
        $query = $this->createMock(MasterViewQuery::class);
        $query->method('buildSearchParams')->willReturn(null === $classId ? [] : ['resource_class_id' => $classId]);
        return new CliHarness([
            'Omeka\\ApiManager' => $api,
            IntegrityChecker::class => $checker,
            MasterViewQuery::class => $query,
        ]);
    }

    public function testChecksEveryReaAndListsTheirIssues(): void
    {
        $cli = $this->cli([1 => [], 2 => [self::WARNING], 3 => [self::ERROR, self::WARNING]]);

        $this->assertSame(1, $cli->run(new IntegrityCheckCommand(), [], OutputFormat::Json));
        $this->assertSame(
            [['search', ['resource_class_id' => 7, 'return_scalar' => 'id']], ['read', 1], ['read', 2], ['read', 3]],
            $this->calls
        );
        $rows = json_decode($cli->stdout, true);
        $this->assertSame([2, 3, 3], array_column($rows, 'id'));
        $this->assertSame(['id' => 3, 'title' => 'REA 3', 'status' => 'error'] + self::ERROR, $rows[1]);
        $this->assertSame([['warning', '3 REA checked: 1 with errors, 1 with warnings.']], $cli->messages);
    }

    public function testWarningsAloneExitWithZero(): void
    {
        $cli = $this->cli([2 => [self::WARNING]]);
        $this->assertSame(0, $cli->run(new IntegrityCheckCommand()));
    }

    public function testACleanCatalogPrintsAnEmptyList(): void
    {
        $cli = $this->cli([1 => []]);
        $this->assertSame(0, $cli->run(new IntegrityCheckCommand(), [], OutputFormat::Json));
        $this->assertSame([], json_decode($cli->stdout, true));
        $this->assertSame([['success', '1 REA checked: no issues.']], $cli->messages);
    }

    public function testChecksOneItem(): void
    {
        $cli = $this->cli([5 => [self::WARNING]]);
        $this->assertSame(0, $cli->run(new IntegrityCheckCommand(), ['item' => '5']));
        $this->assertSame([['read', 5]], $this->calls);
        $this->assertSame([5], array_column(json_decode($cli->stdout, true), 'id'));
    }

    public function testRejectsAnInvalidItemId(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Item ID must be a positive integer, got: '5a'.");
        $this->cli([])->run(new IntegrityCheckCommand(), ['item' => '5a']);
    }

    public function testWithoutTheReaClassThereIsNothingToCheck(): void
    {
        $cli = $this->cli([1 => []], null);
        $this->assertSame(0, $cli->run(new IntegrityCheckCommand(), [], OutputFormat::Json));
        $this->assertSame([], $this->calls);
        $this->assertSame('[]', trim($cli->stdout));
        $this->assertSame([['warning', 'No lrmi:LearningResource class: nothing to check.']], $cli->messages);
    }
}
