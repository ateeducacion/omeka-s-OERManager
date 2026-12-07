<?php

declare(strict_types=1);

namespace OERManager\Test\Service;

use OERManager\Service\IntegrityChecker;
use OERManager\Service\Governance\VocabEntries;
use OERManager\Service\IntegrityResult;
use OERManager\Service\MasterViewQuery;
use OERManager\Service\Stats\CatalogSnapshot;
use OERManager\Service\Stats\DimensionFacts;
use OERManager\Service\Governance\CurricularPairs;
use OERManager\Test\Support\RepresentationFactory;
use Omeka\Api\Manager;
use PHPUnit\Framework\TestCase;

final class ApiProjectionTest extends TestCase
{
    use RepresentationFactory;

    public function testCatalogSnapshotCachesClassAndReportsTruncation(): void
    {
        $api = $this->createMock(Manager::class);
        $item = $this->item(1);
        $calls = [];
        $api->method('search')->willReturnCallback(function ($resource, $query) use (&$calls, $item) {
            $calls[] = $resource;
            if ($resource === 'resource_classes') {
                $this->assertSame('lrmi:LearningResource', $query['term']);
                return $this->response([$this->item(7)]);
            }
            $this->assertSame(7, $query['resource_class_id']);
            $this->assertSame(1, $query['page']);
            // TASK-047: truncation is past STATS_CAP, not past one page.
            return $this->response([$item], CatalogSnapshot::STATS_CAP + 1);
        });
        $snapshot = new CatalogSnapshot($api);
        $this->assertSame(['items' => [$item], 'truncated' => true], $snapshot->fetch());
        $snapshot->fetch();
        $this->assertSame(['resource_classes', 'items', 'items'], $calls);
    }

    public function testCatalogSnapshotPagesThroughTheWholeCatalogue(): void
    {
        $api = $this->createMock(Manager::class);
        $pages = [];
        $api->method('search')->willReturnCallback(function ($resource, $query) use (&$pages) {
            if ($resource === 'resource_classes') {
                return $this->response([$this->item(7)]);
            }
            $pages[] = $query['page'];
            $this->assertSame(CatalogSnapshot::CHUNK, $query['per_page']);
            $this->assertSame('id', $query['sort_by']);
            $size = $query['page'] < 3 ? CatalogSnapshot::CHUNK : 7;
            $items = array_map(fn (int $i) => $this->item($i), range(1, $size));
            return $this->response($items, 2 * CatalogSnapshot::CHUNK + 7);
        });
        $sizes = [];
        $result = (new CatalogSnapshot($api))->walk(function (array $items) use (&$sizes): void {
            $sizes[] = count($items);
        });
        $this->assertSame([1, 2, 3], $pages);
        $this->assertSame([CatalogSnapshot::CHUNK, CatalogSnapshot::CHUNK, 7], $sizes);
        $this->assertSame(['total' => 2 * CatalogSnapshot::CHUNK + 7, 'truncated' => false], $result);
    }

    public function testMissingClassNeverFetchesAllItems(): void
    {
        $api = $this->createMock(Manager::class);
        $api->expects($this->once())->method('search')->with('resource_classes')->willReturn($this->response([]));
        $snapshot = new CatalogSnapshot($api);
        $this->assertSame(['items' => [], 'truncated' => false], $snapshot->fetch());
        $snapshot->fetch();
    }

    public function testMasterQueryPreservesFilterOperatorsAndCachesClass(): void
    {
        $api = $this->createMock(Manager::class);
        $api->expects($this->once())->method('search')->with('resource_classes')
            ->willReturn($this->response([$this->item(7)]));
        $query = new MasterViewQuery($api);
        $result = $query->buildSearchParams(['page' => 2, 'sort_by' => 'title', 'sort_order' => 'desc',
            'title' => 'Test',
            'visibility' => 'private', 'stage' => '2', 'subject' => '3', 'project' => '4', 'axis' => '5',
            'licence' => 'CC BY', 'proposed' => '1', 'resource_type' => 'Video', 'missing' => ['licence', 'invalid', 2],
            'alignment' => 'none']);
        $this->assertSame(7, $result['resource_class_id']);
        $this->assertSame(2, $result['page']);
        $this->assertFalse($result['is_public']);
        $this->assertSame('in', $result['property'][0]['type']);
        $this->assertSame('res', $result['property'][1]['type']);
        $this->assertSame('eq', $result['property'][5]['type']);
        $this->assertSame('nex', $result['property'][8]['type']);
        $this->assertCount(4, $query->buildSearchParams(['alignment' => 'complete'])['property']);
        // TASK-075: partial is an id union (IdConstraints), never an OR row.
        $this->assertArrayNotHasKey('property', $query->buildSearchParams(['alignment' => 'partial']));
        $this->assertSame(['resource_class_id' => 7, 'oermanager_governed' => 1], $query->buildSearchParams([]));
    }

    public function testFactsSkipBrokenLinksAndNormalizeLicense(): void
    {
        $target = $this->item(7, 'Course');
        $item = $this->item(1, 'REA', ['lrmi:educationalLevel' => [$this->value('', $target, 'resource:item'),
            $this->value('bad')],
            'dcterms:license' => [$this->value('CC BY', null, 'uri', 'https://example.org/license')]]);
        $facts = new DimensionFacts();
        $result = $facts->extract([$item, $this->item(2), $this->item(
            3,
            '',
            ['dcterms:license' => [$this->value('')]]
        )]);
        $this->assertSame([7], $result[1]['etapa']);
        $this->assertSame('CC BY', $result[1]['licencia']);
        $this->assertNull($result[2]['licencia']);
        $this->assertNull($result[3]['licencia']);
        $this->assertSame([7], $facts->distinctResourceIds($result));
    }

    public function testCurricularPairsDistinguishLiteralsBrokenLinksAndOrphanCourses(): void
    {
        // ADR-0022: a cur:MateriaCurso reaches its cur:Curso by cur:curso and
        // its label already carries the course («Matemáticas · 1º ESO»).
        $course = $this->item(1, '1º ESO', ['skos:prefLabel' => [$this->value('1º ESO')]]);
        $subject = $this->item(2, 'Matemáticas · 1º ESO', [
            'skos:prefLabel' => [$this->value('Matemáticas · 1º ESO')],
            'cur:curso' => [$this->value('', $course, 'resource:item')],
        ]);
        $legacy = $this->item(5, 'Old subject', ['lrmi:educationalAlignment' => [$this->value(
            '',
            $course,
            'resource:item'
        )]]);
        $item = $this->item(9, 'REA', [
            'schema:about' => [$this->value('Legacy'), $this->value('', null, 'resource:item'), $this->value(
                '',
                $subject,
                'resource:item'
            ), $this->value('', $this->item(3, 'No course'), 'resource:item'),
                $this->value('', $legacy, 'resource:item')],
            'lrmi:educationalLevel' => [$this->value('', $course, 'resource:item'), $this->value('Orphan literal'),
                $this->value('', $this->item(4, 'Other'), 'resource:item')],
        ]);
        $result = CurricularPairs::of($item);
        $this->assertSame(['Orphan literal', 'Other'], $result['orphanCourses']);
        $this->assertSame(['subject' => 'Legacy', 'course' => '', 'isLiteral' => true], $result['pairs'][0]);
        $this->assertSame(
            ['subject' => 'Matemáticas', 'course' => '1º ESO', 'isLiteral' => false],
            $result['pairs'][1]
        );
        $this->assertSame(['subject' => 'No course', 'course' => '', 'isLiteral' => false], $result['pairs'][2]);
        // The ADR-0009 edges are no longer read.
        $this->assertSame('', $result['pairs'][3]['course']);
    }

    public function testIntegrityResultOrdersSeverityAndFiltersIssues(): void
    {
        $warning = ['severity' => 'warning', 'code' => 'missing', 'field' => 'title', 'message' => 'Missing'];
        $error = ['severity' => 'error', 'code' => 'broken', 'field' => 'about', 'message' => 'Broken'];
        $this->assertTrue((new IntegrityResult())->isOk());
        $this->assertSame('warning', (new IntegrityResult([$warning]))->getStatus());
        $result = new IntegrityResult([$warning, $error]);
        $this->assertSame('error', $result->getStatus());
        $this->assertFalse($result->isOk());
        $this->assertSame([$warning, $error], $result->getIssues());
        $this->assertSame([$error], $result->getIssuesBySeverity('error'));
    }

    public function testIntegrityProjectionRespectsRequiredTemplateAndOptionalLinkChecks(): void
    {
        $template = $this->createMock(\Omeka\Api\Representation\ResourceTemplateRepresentation::class);
        $property = $this->createMock(\Omeka\Api\Representation\PropertyRepresentation::class);
        $property->method('term')->willReturn('dcterms:title');
        $required = $this->createMock(\Omeka\Api\Representation\ResourceTemplatePropertyRepresentation::class);
        $required->method('isRequired')->willReturn(true);
        $required->method('property')->willReturn($property);
        $template->method('resourceTemplateProperties')->willReturn([$required]);
        $broken = $this->value('', null, 'resource:item');
        $item = $this->item(1, '', ['schema:about' => [$broken], 'dcterms:license' => [$this->value(
            '',
            null,
            'uri',
            'https://license'
        )]]);
        $item->method('resourceTemplate')->willReturn($template);
        $item->method('media')->willReturn([]);
        $checker = new IntegrityChecker(new VocabEntries(null, static fn (int $id): array => []));
        $result = $checker->check($item);
        $this->assertSame('error', $result->getStatus());
        $this->assertNotSame('error', $checker->check($item, false)->getStatus());
        $bare = $this->item(2);
        $bare->method('media')->willReturn([]);
        $this->assertInstanceOf(IntegrityResult::class, $checker->check($bare));
    }

    /** ADR-0028 §4: some media must hold a file; a link or an embed is not downloadable. */
    public function testIntegrityProjectionFlagsAReaWithNoFile(): void
    {
        $checker = new IntegrityChecker(new VocabEntries(null, static fn (int $id): array => []));
        $media = function (bool $original): \Omeka\Api\Representation\MediaRepresentation {
            $media = $this->createMock(\Omeka\Api\Representation\MediaRepresentation::class);
            $media->method('hasOriginal')->willReturn($original);
            return $media;
        };
        $codes = function (array $media) use ($checker): array {
            $item = $this->item(3);
            $item->method('media')->willReturn($media);
            return array_column($checker->check($item, false)->getIssues(), 'code');
        };
        $this->assertContains('missing_downloadable', $codes([]));
        $this->assertContains('missing_downloadable', $codes([$media(false)]), 'only a link or an embed');
        $this->assertNotContains('missing_downloadable', $codes([$media(false), $media(true)]));
    }
}
