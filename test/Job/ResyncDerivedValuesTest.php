<?php

declare(strict_types=1);

namespace OERManager\Test\Job;

use OERManager\Job\ResyncDerivedValues;
use Laminas\ServiceManager\ServiceLocatorInterface;
use OERManager\Service\Curriculum\DerivedSubjectWriter;
use OERManager\Service\DerivedValueWriter;
use OERManager\Service\MasterViewQuery;
use OERManager\Service\Seal\ReaSealWriter;
use Omeka\Api\Manager;
use Omeka\Api\Response;
use PHPUnit\Framework\TestCase;

final class ResyncDerivedValuesTest extends TestCase
{
    /**
     * Writer double: in sync for the given entity ids; apply() changes the
     * entities in $changes and records every call in $applied.
     *
     * @param list<int> $inSync
     * @param list<int> $changes
     */
    private function writer(array $inSync, array $changes = [], ?array &$applied = null): DerivedValueWriter
    {
        $applied = [];
        return new class ($inSync, $changes, $applied) implements DerivedValueWriter {
            public function __construct(private array $inSync, private array $changes, private array &$applied)
            {
            }
            public function inSync(object $entity): bool
            {
                return in_array($entity->id, $this->inSync, true);
            }
            public function apply(object $entity): bool
            {
                $this->applied[] = $entity->id;
                return in_array($entity->id, $this->changes, true);
            }
        };
    }

    public function testOnlyReaWithAWriterOutOfSyncAreUpdated(): void
    {
        $updated = [];
        $result = ResyncDerivedValues::run(
            static fn (): array => [1, 2, 3, 4],
            static fn (int $id): ?object => 4 === $id ? null : (object) ['id' => $id],
            [$this->writer([1, 3]), $this->writer([1, 2])],
            static function (int $id) use (&$updated): bool {
                $updated[] = $id;
                return true;
            },
            static fn (): bool => false
        );
        $this->assertSame([2, 3], $updated, 'REA 1 is in sync for both writers');
        $this->assertSame(['examined' => 3, 'changed' => 2, 'failed' => 0], $result);
    }

    public function testAFailedUpdateIsCountedReportedAndTheRestGoOn(): void
    {
        $errors = [];
        $result = ResyncDerivedValues::run(
            static fn (): array => [1, 2],
            static fn (int $id): object => (object) ['id' => $id],
            [$this->writer([])],
            static function (int $id): bool {
                if (1 === $id) {
                    throw new \RuntimeException('denied');
                }
                return true;
            },
            static fn (): bool => false,
            static function (int $id, \Throwable $e) use (&$errors): void {
                $errors[] = [$id, $e->getMessage()];
            }
        );
        $this->assertSame(['examined' => 2, 'changed' => 1, 'failed' => 1], $result);
        $this->assertSame([[1, 'denied']], $errors);
    }

    public function testAStopRequestEndsTheRun(): void
    {
        $result = ResyncDerivedValues::run(
            static fn (): array => [1, 2],
            static fn (int $id): object => (object) ['id' => $id],
            [$this->writer([])],
            static fn (int $id): bool => true,
            static fn (): bool => true
        );
        $this->assertSame(['examined' => 0, 'changed' => 0, 'failed' => 0], $result);
    }

    /** An update that wrote nothing is examined but not counted as changed. */
    public function testAnUpdateThatWritesNothingIsNotCounted(): void
    {
        $result = ResyncDerivedValues::run(
            static fn (): array => [1],
            static fn (int $id): object => (object) ['id' => $id],
            [$this->writer([])],
            static fn (int $id): bool => false,
            static fn (): bool => false
        );
        $this->assertSame(['examined' => 1, 'changed' => 0, 'failed' => 0], $result);
    }

    /**
     * Final review of TASK-076: the job writes the derived values on the
     * managed entity and flushes, without the API, so a REA that fails its
     * template validation is still repaired and a refused update cannot
     * half-write. TASK-085: every writer is applied (none is skipped because
     * an earlier one changed something), and one flush covers them all.
     */
    public function testWriteAppliesEveryWriterAndFlushesOnceOnChange(): void
    {
        $entityManager = new class {
            public int $flushes = 0;
            public function find($class, $id)
            {
                return 9 === $id ? null : (object) ['id' => $id, 'class' => $class];
            }
            public function flush()
            {
                $this->flushes++;
            }
        };
        $subject = $this->writer([], [1], $subjectApplied);
        $seal = $this->writer([], [1, 3], $sealApplied);

        $this->assertTrue(ResyncDerivedValues::write($entityManager, [$subject, $seal], 1));
        $this->assertSame(1, $entityManager->flushes, 'two writers changed REA 1: one flush');
        $this->assertTrue(ResyncDerivedValues::write($entityManager, [$subject, $seal], 3));
        $this->assertSame(2, $entityManager->flushes);
        $this->assertFalse(ResyncDerivedValues::write($entityManager, [$subject, $seal], 2));
        $this->assertFalse(ResyncDerivedValues::write($entityManager, [$subject, $seal], 9));
        $this->assertSame(2, $entityManager->flushes);
        $this->assertSame([1, 3, 2], $subjectApplied);
        $this->assertSame([1, 3, 2], $sealApplied);
    }

    /**
     * perform() wires run() to the real services: the REA ids from an id-only
     * search on the class, the managed entities, both writers, the direct
     * write, and one summary line in the log.
     *
     * @return array{0: object, 1: list<array>, 2: object}
     */
    private function perform(?int $classId): array
    {
        $query = $this->createMock(MasterViewQuery::class);
        $query->method('buildSearchParams')->willReturn(null === $classId ? [] : ['resource_class_id' => $classId]);
        $api = $this->createMock(Manager::class);
        $searches = [];
        $api->method('search')->willReturnCallback(static function ($resource, $params) use (&$searches) {
            $searches[] = [$resource, $params];
            return new Response(['1', '2', '3']);
        });
        $entityManager = new class {
            public int $flushes = 0;
            public function find($class, $id)
            {
                return 3 === $id ? null : (object) ['id' => $id];
            }
            public function flush()
            {
                $this->flushes++;
            }
        };
        $subject = $this->createMock(DerivedSubjectWriter::class);
        $subject->method('inSync')->willReturn(true);
        $seal = $this->createMock(ReaSealWriter::class);
        $seal->method('inSync')->willReturnCallback(static fn (object $e): bool => 1 === $e->id);
        $seal->method('apply')->willReturnCallback(static fn (object $e): bool => 2 === $e->id);
        $logger = new class {
            public array $lines = [];
            public function err($m)
            {
                $this->lines[] = ['err', $m];
            }
            public function warn($m)
            {
                $this->lines[] = ['warn', $m];
            }
            public function info($m)
            {
                $this->lines[] = ['info', $m];
            }
        };
        $services = $this->createMock(ServiceLocatorInterface::class);
        $services->method('get')->willReturnMap([
            ['Omeka\\ApiManager', $api],
            ['Omeka\\EntityManager', $entityManager],
            ['Omeka\\Logger', $logger],
            [MasterViewQuery::class, $query],
            [DerivedSubjectWriter::class, $subject],
            [ReaSealWriter::class, $seal],
        ]);
        $job = $this->getMockBuilder(ResyncDerivedValues::class)->disableOriginalConstructor()
            ->onlyMethods(['shouldStop', 'getServiceLocator'])->getMock();
        $job->method('shouldStop')->willReturn(false);
        $job->method('getServiceLocator')->willReturn($services);
        $job->perform();
        return [$entityManager, $searches, $logger];
    }

    public function testPerformWritesTheDifferingReaAndLogsASummary(): void
    {
        [$entityManager, $searches, $logger] = $this->perform(7);
        $this->assertSame([['items', ['resource_class_id' => 7, 'return_scalar' => 'id']]], $searches);
        $this->assertSame(1, $entityManager->flushes, 'only REA 2 lacks its seal');
        $this->assertSame(
            [['info', 'OERManager resync derived values: 2 REA examined, 1 changed, 0 failed.']],
            $logger->lines
        );
    }

    public function testPerformWithoutTheReaClassDoesNothing(): void
    {
        [$entityManager, $searches, $logger] = $this->perform(null);
        $this->assertSame([], $searches);
        $this->assertSame(0, $entityManager->flushes);
        $this->assertSame('warn', $logger->lines[0][0]);
    }
}
