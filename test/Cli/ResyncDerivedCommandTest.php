<?php

declare(strict_types=1);

namespace OERManager\Test\Cli;

use OERManager\Cli\ResyncDerivedCommand;
use OERManager\Service\Curriculum\DerivedSubjectWriter;
use OERManager\Service\MasterViewQuery;
use OERManager\Service\Seal\ReaSealWriter;
use OERManager\Test\Support\CliHarness;
use Omeka\Api\Manager;
use Omeka\Api\Response;
use OSC\Extension\OutputFormat;
use PHPUnit\Framework\TestCase;

/** The resync of Job\ResyncDerivedValues, run in the foreground. */
final class ResyncDerivedCommandTest extends TestCase
{
    private object $entityManager;

    private function cli(?int $classId = 7): CliHarness
    {
        $query = $this->createMock(MasterViewQuery::class);
        $query->method('buildSearchParams')->willReturn(null === $classId ? [] : ['resource_class_id' => $classId]);
        $api = $this->createMock(Manager::class);
        $api->method('search')->willReturn(new Response(['1', '2', '3']));
        $this->entityManager = new class {
            public int $flushes = 0;
            public function find($class, $id)
            {
                return (object) ['id' => $id];
            }
            public function flush()
            {
                if (++$this->flushes === 2) {
                    throw new \RuntimeException('database is gone');
                }
            }
        };
        $subject = $this->createMock(DerivedSubjectWriter::class);
        $subject->method('inSync')->willReturnCallback(static fn (object $e): bool => 1 === $e->id);
        $subject->method('apply')->willReturn(true);
        $seal = $this->createMock(ReaSealWriter::class);
        $seal->method('inSync')->willReturn(true);
        return new CliHarness([
            'Omeka\\ApiManager' => $api,
            'Omeka\\EntityManager' => $this->entityManager,
            MasterViewQuery::class => $query,
            DerivedSubjectWriter::class => $subject,
            ReaSealWriter::class => $seal,
        ]);
    }

    public function testWritesTheDifferingReaAndReportsCounts(): void
    {
        $cli = $this->cli();
        $this->assertSame(1, $cli->run(new ResyncDerivedCommand(), [], OutputFormat::Json));
        $this->assertSame(2, $this->entityManager->flushes);
        $this->assertSame(['examined' => 3, 'changed' => 1, 'failed' => 1], json_decode($cli->stdout, true));
        $this->assertSame([
            ['error', 'REA #3: database is gone'],
            ['warning', '3 REA examined, 1 changed, 1 failed.'],
        ], $cli->messages);
    }

    public function testPrintsNoDataWithoutJson(): void
    {
        $cli = $this->cli();
        $cli->run(new ResyncDerivedCommand());
        $this->assertSame('', $cli->stdout);
    }

    public function testWithoutTheReaClassThereIsNothingToDo(): void
    {
        $cli = $this->cli(null);
        $this->assertSame(0, $cli->run(new ResyncDerivedCommand(), [], OutputFormat::Json));
        $this->assertSame(['examined' => 0, 'changed' => 0, 'failed' => 0], json_decode($cli->stdout, true));
        $this->assertSame([['warning', 'No lrmi:LearningResource class: nothing to do.']], $cli->messages);
    }

    public function testACleanRunSucceeds(): void
    {
        $cli = $this->cli();
        $this->entityManager->flushes = -10;
        $this->assertSame(0, $cli->run(new ResyncDerivedCommand()));
        $this->assertSame([['success', '3 REA examined, 2 changed, 0 failed.']], $cli->messages);
    }
}
