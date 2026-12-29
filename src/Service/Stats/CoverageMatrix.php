<?php

declare(strict_types=1);

namespace OERManager\Service\Stats;

use OERManager\Service\Governance\SubjectTint;

/**
 * Curricular coverage heatmap (TASK-047, spec D2/D3). Pure.
 *
 * Rows are subject NAMES (normalised like SubjectTint, so the 11 «Educación
 * física» items make one row); columns are courses in curriculum order. A
 * cell is the number of distinct REA linked (`schema:about`) to the subject
 * item of that course — the course comes from the subject's own edge
 * (`cur:curso`, ADR-0022), not from the REA's `lrmi:educationalLevel`. A cell is null when
 * no subject of that name exists in that course, and 0 when it exists and no
 * REA covers it: the second is the investment signal.
 */
final class CoverageMatrix
{
    /** First count of each colour: 1, 2–4, 5–9, 10 or more (TASK-115). The legend of the page says the same. */
    private const LEVELS = [1, 2, 5, 10];

    /**
     * @param array<int, array<string, mixed>> $facts
     * @return array{
     *     stages: list<array{id:?int, label:string, span:int}>,
     *     columns: list<array{id:int, label:string, stageId:?int}>,
     *     rows: list<array{label:string, cells:list<?array{count:int, pending:int, subject:?int}>}>,
     *     resources: int,
     *     unplaced: int
     * }
     */
    public function build(array $facts, CurriculumMap $map, string $otherLabel = ''): array
    {
        // name key => course id => REA id => is it public (an existing cell starts empty).
        $cells = [];
        $subjectIds = [];
        $labels = [];
        foreach ($map->subjects() as $subjectId => $subject) {
            $course = $subject['course'];
            if (null === $course) {
                continue;
            }
            $key = SubjectTint::normalise($subject['label']);
            $labels[$key] ??= $subject['label'];
            $cells[$key][$course] ??= [];
            $subjectIds[$key][$course][$subjectId] = true;
        }

        $unplaced = 0;
        // TASK-115: the REA the map is made of; one with two subjects counts once.
        $placed = [];
        foreach ($facts as $reaId => $row) {
            foreach (array_unique((array) ($row['materia'] ?? [])) as $subjectId) {
                $course = $map->courseOfSubject((int) $subjectId);
                if (null === $course) {
                    $unplaced++;
                    continue;
                }
                $label = $map->label((int) $subjectId);
                $key = SubjectTint::normalise($label);
                $labels[$key] ??= $label;
                $cells[$key][$course][$reaId] = (bool) ($row['public'] ?? true);
                $subjectIds[$key][$course][(int) $subjectId] = true;
                $placed[$reaId] = true;
            }
        }

        $used = [];
        foreach ($cells as $byCourse) {
            foreach (array_keys($byCourse) as $course) {
                $used[$course] = true;
            }
        }
        $columnIds = array_values(array_filter(
            $map->orderedCourseIds(),
            static fn (int $id): bool => isset($used[$id])
        ));

        ksort($cells, SORT_STRING);
        $rows = [];
        foreach ($cells as $key => $byCourse) {
            $row = [];
            foreach ($columnIds as $course) {
                if (!isset($byCourse[$course])) {
                    $row[] = null;
                    continue;
                }
                $public = count(array_filter($byCourse[$course]));
                $ids = array_keys($subjectIds[$key][$course]);
                $row[] = [
                    'count' => $public,
                    // TASK-116: a REA that is not public yet does not close a gap.
                    'pending' => count($byCourse[$course]) - $public,
                    // Two subjects with the same name in a course cannot be one search of the list.
                    'subject' => 1 === count($ids) ? $ids[0] : null,
                ];
            }
            $rows[] = ['label' => $labels[$key], 'cells' => $row];
        }

        $columns = [];
        foreach ($columnIds as $course) {
            $columns[] = ['id' => $course, 'label' => $map->label($course), 'stageId' => $map->stageOfCourse($course)];
        }

        return [
            'stages' => $this->stageSpans($columns, $map, $otherLabel),
            'columns' => $columns,
            'rows' => $rows,
            'resources' => count($placed),
            'unplaced' => $unplaced,
        ];
    }

    /**
     * Keep the columns of one stage (0: the courses without one) and drop the rows that
     * become all n/a. The page and the CSV use the same.
     *
     * @param array<string, mixed> $matrix The shape returned by build().
     * @return array<string, mixed> The same shape, narrowed to one stage.
     */
    public function filterStage(array $matrix, ?int $stageId): array
    {
        if (null === $stageId) {
            return $matrix;
        }
        $stageId = $stageId ?: null;
        $keep = [];
        foreach ($matrix['columns'] as $index => $column) {
            if ($column['stageId'] === $stageId) {
                $keep[] = $index;
            }
        }
        $rows = [];
        foreach ($matrix['rows'] as $row) {
            $cells = array_map(static fn (int $index): ?array => $row['cells'][$index], $keep);
            if ([] === array_filter($cells, static fn (?array $cell): bool => null !== $cell)) {
                continue;
            }
            $rows[] = ['label' => $row['label'], 'cells' => $cells];
        }
        $matrix['columns'] = array_map(static fn (int $index): array => $matrix['columns'][$index], $keep);
        $matrix['stages'] = array_values(array_filter(
            $matrix['stages'],
            static fn (array $stage): bool => $stage['id'] === $stageId
        ));
        $matrix['rows'] = $rows;
        return $matrix;
    }

    /** Colour of a count: 0 for a gap, 1 to 4 for the ranges of LEVELS. */
    public static function level(int $count): int
    {
        return count(array_filter(self::LEVELS, static fn (int $from): bool => $count >= $from));
    }

    /**
     * What the page shows of a matrix (TASK-116): the subjects with something, the
     * fullest first; the names of the others; and how many cells are covered.
     *
     * @param array<string, mixed> $matrix The shape returned by build().
     * @return array{rows:list<array<string,mixed>>, empty:list<string>, covered:int, existing:int}
     */
    public function summary(array $matrix): array
    {
        $rows = $empty = [];
        $covered = $existing = 0;
        foreach ($matrix['rows'] as $row) {
            $cells = array_filter($row['cells']);
            $existing += count($cells);
            $counts = array_column($cells, 'count');
            $covered += count(array_filter($counts));
            $row['order'] = [array_sum($counts), array_sum(array_column($cells, 'pending'))];
            if ([0, 0] === $row['order']) {
                $empty[] = $row['label'];
            } else {
                $rows[] = $row;
            }
        }
        // Stable: subjects with the same amounts stay in alphabetical order.
        usort($rows, static fn (array $a, array $b): int => $b['order'] <=> $a['order']);
        return ['rows' => $rows, 'empty' => $empty, 'covered' => $covered, 'existing' => $existing];
    }

    /**
     * Existing cells only (gaps as 0, n/a skipped), column by column within a row.
     *
     * @param array<string, mixed> $matrix The shape returned by build().
     * @return list<array{0:string, 1:string, 2:string, 3:int, 4:int}> Stage, course, subject, public, not public.
     */
    public function toRows(array $matrix): array
    {
        $stageLabels = [];
        foreach ($matrix['stages'] as $stage) {
            $stageLabels[$stage['id'] ?? 0] = $stage['label'];
        }
        $rows = [];
        foreach ($matrix['rows'] as $row) {
            foreach ($matrix['columns'] as $index => $column) {
                $cell = $row['cells'][$index];
                if (null !== $cell) {
                    $stage = $stageLabels[$column['stageId'] ?? 0] ?? '';
                    $rows[] = [$stage, $column['label'], $row['label'], $cell['count'], $cell['pending']];
                }
            }
        }
        return $rows;
    }

    /**
     * @param list<array{id:int, label:string, stageId:?int}> $columns
     * @return list<array{id:?int, label:string, span:int}>
     */
    private function stageSpans(array $columns, CurriculumMap $map, string $otherLabel): array
    {
        $spans = [];
        foreach ($columns as $column) {
            $last = array_key_last($spans);
            if (null !== $last && $spans[$last]['id'] === $column['stageId']) {
                $spans[$last]['span']++;
                continue;
            }
            $spans[] = [
                'id' => $column['stageId'],
                'label' => null !== $column['stageId'] ? $map->label($column['stageId']) : $otherLabel,
                'span' => 1,
            ];
        }
        return $spans;
    }
}
