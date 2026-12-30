<?php

declare(strict_types=1);

namespace OERManager\Test\Job;

use OERManager\Job\IntegrityReportJob;
use OERManager\Service\Import\PackedJson;
use OERManager\Service\IntegrityChecker;
use OERManager\Service\IntegrityResult;
use OERManager\Service\MasterViewQuery;
use OERManager\Test\Support\JobHarness;
use OERManager\Test\Support\RepresentationFactory;
use Omeka\Api\Exception\NotFoundException;
use Omeka\Api\Manager;
use Omeka\Api\Response;
use PHPUnit\Framework\TestCase;

/** TASK-118: the report of oer:integrity-check, as a job launched from the administration. */
final class IntegrityReportJobTest extends TestCase
{
    use JobHarness;
    use RepresentationFactory;

    private const WARNING = ['severity' => 'warning', 'code' => 'missing_license', 'field' => 'dcterms:license',
        'message' => 'Falta la licencia'];

    private function runJob(?int $classId = 7): void
    {
        $api = $this->createMock(Manager::class);
        $api->method('search')->willReturn(new Response(['1', '2', '3']));
        $api->method('read')->willReturnCallback(function ($resource, $id) {
            if (3 === $id) {
                throw new NotFoundException('deleted while the report was running');
            }
            return new Response($this->item((int) $id, "REA $id"));
        });
        $checker = $this->createMock(IntegrityChecker::class);
        $checker->method('check')->willReturnCallback(static fn ($item, bool $links): IntegrityResult
            => new IntegrityResult($links && 2 === $item->id() ? [self::WARNING] : []));
        $query = $this->createMock(MasterViewQuery::class);
        $query->method('buildSearchParams')->willReturn(null === $classId ? [] : ['resource_class_id' => $classId]);
        $this->performJob(IntegrityReportJob::class, [], ['Omeka\ApiManager' => $api,
            IntegrityChecker::class => $checker, MasterViewQuery::class => $query]);
    }

    public function testKeepsTheReportInItsArguments(): void
    {
        $this->runJob();
        $this->assertSame(['checked' => 2, 'error' => 0, 'warning' => 1], $this->jobArgs['counts']);
        $this->assertSame(
            [['id' => 2, 'title' => 'REA 2', 'status' => 'warning'] + self::WARNING],
            PackedJson::unpack($this->jobArgs['result'])
        );
    }

    public function testAStoppedReportIsNotKept(): void
    {
        $this->jobStops = true;
        $this->runJob();
        $this->assertSame([], $this->jobArgs, 'half a catalogue would read as a whole one');
    }

    public function testWithoutTheReaClassTheReportIsEmpty(): void
    {
        $this->runJob(null);
        $this->assertSame(['checked' => 0, 'error' => 0, 'warning' => 0], $this->jobArgs['counts']);
        $this->assertSame([], PackedJson::unpack($this->jobArgs['result']));
    }
}
