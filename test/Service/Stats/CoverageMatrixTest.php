<?php

declare(strict_types=1);

namespace OERManager\Test\Service\Stats;

use OERManager\Service\Stats\CoverageMatrix;
use OERManager\Service\Stats\CurriculumMap;
use PHPUnit\Framework\TestCase;

/** Coverage heatmap (TASK-047 D2/D3): subject name × course, gaps told apart from n/a. */
final class CoverageMatrixTest extends TestCase
{
    private function build(array $facts): array
    {
        return (new CoverageMatrix())->build($facts, CurriculumMapTest::sample());
    }

    /** @return list<?int> public REA per cell */
    private static function counts(array $row): array
    {
        return array_map(static fn (?array $cell): ?int => $cell['count'] ?? null, $row['cells']);
    }

    /** TASK-116: a REA nobody can open yet does not close a gap. */
    public function testWhatIsNotPublicIsCountedApart(): void
    {
        $matrix = $this->build([
            1 => ['materia' => [310], 'public' => true],
            2 => ['materia' => [310], 'public' => false],
            3 => ['materia' => [311], 'public' => false],
        ]);
        $this->assertSame(['count' => 1, 'pending' => 1, 'subject' => 310], $matrix['rows'][0]['cells'][2]);
        $this->assertSame(['count' => 0, 'pending' => 1, 'subject' => 311], $matrix['rows'][1]['cells'][2]);
    }

    /** TASK-116: the map shows the subjects with something, the fullest first, and names the rest. */
    public function testSummaryPutsTheEmptySubjectsApart(): void
    {
        $summary = (new CoverageMatrix())->summary($this->build([
            1 => ['materia' => [311], 'public' => true],
        ]));
        $this->assertSame(['Matemáticas'], array_column($summary['rows'], 'label'));
        $this->assertSame(['Educación física'], $summary['empty']);
        $this->assertSame([1, 4], [$summary['covered'], $summary['existing']]);
    }

    public function testTheColourRangesAreFixed(): void
    {
        $this->assertSame([0, 1, 2, 2, 3, 3, 4, 4], array_map(CoverageMatrix::level(...), [0, 1, 2, 4, 5, 9, 10, 3000]));
    }

    public function testStageZeroIsTheCoursesWithoutAStage(): void
    {
        $map = new CurriculumMap([], [10 => ['label' => 'X', 'stage' => null]], [100 => ['label' => 'M', 'course' => 10]], []);
        $coverage = new CoverageMatrix();
        $this->assertCount(1, $coverage->filterStage($coverage->build([], $map), 0)['columns']);
    }

    public function testColumnsFollowTheCurriculumAndStagesSpanThem(): void
    {
        $matrix = $this->build([]);
        $this->assertSame([20, 30, 31], array_column($matrix['columns'], 'id'));
        $this->assertSame(
            [['id' => 2, 'label' => 'Primaria', 'span' => 1], ['id' => 3, 'label' => 'ESO', 'span' => 2]],
            $matrix['stages']
        );
    }

    public function testRowsAreSubjectNamesWithNullForNonExistingAndZeroForGaps(): void
    {
        $matrix = $this->build([1 => ['materia' => [310]], 2 => ['materia' => [310, 311]]]);
        $this->assertSame(['Educación física', 'Matemáticas'], array_column($matrix['rows'], 'label'));
        // Columns: 1º Primaria, 1º ESO, 2º ESO.
        $this->assertSame([null, 0, 2], self::counts($matrix['rows'][0]));
        $this->assertSame([0, null, 1], self::counts($matrix['rows'][1]));
        // TASK-115: how many REA the map is made of, each one once.
        $this->assertSame(2, $matrix['resources']);
        $this->assertSame(0, $matrix['unplaced']);
    }

    public function testRowsMergeSpellingVariantsOfTheSameName(): void
    {
        $map = new CurriculumMap(
            [1 => ['label' => 'ESO', 'notation' => 'ESO']],
            [10 => ['label' => '1º ESO', 'stage' => 1], 11 => ['label' => '2º ESO', 'stage' => 1]],
            [100 => ['label' => 'Educación Física', 'course' => 10], 101 => ['label' => 'educacion  fisica', 'course' => 11]],
            []
        );
        $matrix = (new CoverageMatrix())->build([], $map);
        $this->assertCount(1, $matrix['rows']);
        $this->assertSame('Educación Física', $matrix['rows'][0]['label']);
    }

    public function testLinksToSubjectsWithoutCourseAreCountedAsUnplaced(): void
    {
        $matrix = $this->build([1 => ['materia' => [900, 4242]], 2 => ['materia' => [300]]]);
        $this->assertSame(2, $matrix['unplaced']);
        $this->assertNotContains('Huérfana', array_column($matrix['rows'], 'label'));
    }

    public function testFilterStageKeepsItsColumnsAndDropsRowsThatBecomeEmpty(): void
    {
        $coverage = new CoverageMatrix();
        $matrix = $coverage->filterStage($this->build([1 => ['materia' => [200]]]), 2);
        $this->assertSame([20], array_column($matrix['columns'], 'id'));
        $this->assertSame(['Matemáticas'], array_column($matrix['rows'], 'label'));
        $this->assertSame([1], self::counts($matrix['rows'][0]));
        $this->assertSame([['id' => 2, 'label' => 'Primaria', 'span' => 1]], $matrix['stages']);
    }

    public function testRowsForCsvSkipNonExistingCellsAndKeepGaps(): void
    {
        $coverage = new CoverageMatrix();
        $rows = $coverage->toRows($this->build([1 => ['materia' => [311]]]));
        $this->assertSame([
            ['ESO', '1º ESO', 'Educación física', 0, 0],
            ['ESO', '2º ESO', 'Educación física', 0, 0],
            ['Primaria', '1º Primaria', 'Matemáticas', 0, 0],
            ['ESO', '2º ESO', 'Matemáticas', 1, 0],
        ], $rows);
    }
}
