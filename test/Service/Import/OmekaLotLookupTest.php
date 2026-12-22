<?php

declare(strict_types=1);

namespace OERManager\Test\Service\Import;

use OERManager\Service\Curriculum\CurModel;
use OERManager\Service\Curriculum\CurriculumTerms;
use OERManager\Service\CurriculumSearch;
use OERManager\Service\Governance\VocabEntries;
use OERManager\Service\Import\OmekaLotLookup;
use OERManager\Service\ResourceTypeVocab;
use OERManager\Test\Support\RepresentationFactory;
use Omeka\Api\Manager as ApiManager;
use PHPUnit\Framework\TestCase;

/** TASK-072: the read-only catalogue lookups of oer:import-lot. */
final class OmekaLotLookupTest extends TestCase
{
    use RepresentationFactory;

    /** @var list<array{string,array}> */
    private array $queries = [];
    /** @var array<string,list<int>> resource => ids answered */
    private array $answers = [];

    private function lookup(?int $typeVocab = 7, ?int $axisSet = 70, bool $licenceVocab = true): OmekaLotLookup
    {
        $api = $this->createMock(ApiManager::class);
        $api->method('search')->willReturnCallback(function (string $resource, array $query) {
            $this->queries[] = [$resource, $query];
            $ids = $this->answers[$resource] ?? [];
            return $this->response(array_map(fn (int $id) => $this->item($id), $ids));
        });
        $terms = $this->createMock(CurriculumTerms::class);
        $terms->method('schemeId')->willReturn(46259);
        $terms->method('classId')->willReturnCallback(static fn (string $t) => ['cur:Curso' => 4764][$t] ?? null);
        $licences = new VocabEntries($licenceVocab ? 2 : null, static fn (int $id): array => [
            ['uri' => 'https://creativecommons.org/licenses/by/4.0/', 'label' => 'CC BY 4.0'],
        ]);
        $types = new ResourceTypeVocab($typeVocab, static fn (int $id): array => ['Láminas', ' ']);
        return new OmekaLotLookup($api, $terms, $licences, $types, $typeVocab, $axisSet);
    }

    public function testVocabulariesAndDataTypeComeFromTheSettings(): void
    {
        $lookup = $this->lookup();
        $this->assertSame(['https://creativecommons.org/licenses/by/4.0/'], $lookup->licenceUris());
        $this->assertSame(['Láminas'], $lookup->resourceTypes());
        $this->assertSame('customvocab:7', $lookup->resourceTypeDataType());
        $this->assertSame('literal', $this->lookup(null)->resourceTypeDataType());
        $this->assertNull($this->lookup(7, 70, false)->licenceUris(), 'no vocabulary: nothing to judge by');
    }

    public function testTheReaClassAndExistingRecordsAreFoundByTermAndIdentifier(): void
    {
        $lookup = $this->lookup();
        $this->assertNull($lookup->reaClassId());
        $this->assertNull($lookup->existingItemId('formidable:1'));
        $this->answers = ['resource_classes' => [9], 'items' => [77], 'item_sets' => [812]];
        $this->assertSame(9, $lookup->reaClassId());
        $this->assertSame(77, $lookup->existingItemId('formidable:1'));
        $this->assertSame(812, $lookup->lotItemSetId('rd-01'));
        [$resource, $query] = $this->queries[array_key_last($this->queries)];
        $this->assertSame('item_sets', $resource);
        $this->assertSame([['property' => 'dcterms:identifier', 'type' => 'eq', 'text' => 'rd-01']], $query['property']);
    }

    public function testACurriculumIdentifierResolvesOnlyToOneCurrentTerm(): void
    {
        $lookup = $this->lookup();
        $this->answers = ['items' => [15]];
        $this->assertSame(15, $lookup->curriculumId('cur:Curso', 'curso:P05'));
        $this->assertSame(
            CurModel::exactQuery(46259, 4764, CurModel::IDENTIFIER, 'curso:P05'),
            $this->queries[array_key_last($this->queries)][1]
        );
        $this->answers = ['items' => [15, 16]];
        $this->assertNull($lookup->curriculumId('cur:Curso', 'curso:P05'), 'ambiguous');
        $this->assertNull($lookup->curriculumId('cur:Desconocida', 'x'), 'unknown class');
    }

    public function testAnAxisIsAnIdentifierInsideTheConfiguredSet(): void
    {
        $this->answers = ['items' => [700]];
        $this->assertSame(700, $this->lookup()->axisId('eje:patrimonio'));
        $query = $this->queries[array_key_last($this->queries)][1];
        $this->assertSame(['property' => CurriculumSearch::IN_TERMSET_TERM, 'type' => 'res', 'text' => '70',
            'joiner' => 'and'], $query['property'][1]);
        $this->assertNull($this->lookup(7, null)->axisId('eje:patrimonio'), 'no axes set configured');
        $this->answers = ['items' => [700, 701]];
        $this->assertNull($this->lookup()->axisId('eje:patrimonio'), 'ambiguous');
    }
}
