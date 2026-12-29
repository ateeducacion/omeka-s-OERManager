<?php

declare(strict_types=1);

namespace OERManager\Service\Stats;

use OERManager\Service\IntegrityChecker;
use OERManager\Service\Usage\UsageCounter;
use OERManager\Service\Workflow\WorkflowEvent;
use OERManager\Service\Workflow\WorkflowStatus;
use Omeka\Api\Representation\ItemRepresentation;

/**
 * The statistics of the catalogue (RF-007, RF-019, ADR-0004, TASK-006,
 * TASK-047): the dashboard's data and its CSV exports, computed from the same
 * per-REA facts and narrowed by the same creation-year filter, so screen and
 * export cannot diverge. Lived in StatsController; shared since with the
 * `oer:stats-export` command of omeka-s-cli.
 */
final class StatsReport
{
    /** The query parameters of an export, as the page's links send them. */
    public const EXPORT_PARAMS = ['year', 'type', 'dimension', 'dimension1', 'dimension2', 'stage', 'course'];

    /** Las 5 dimensiones de ADR-0004, en el orden en que se ofrecen en el cruce. */
    public const DIMENSIONS = ['etapa', 'materia', 'eje', 'proyecto', 'licencia'];

    /** Dimensions shown as a plain count list (etapa and materia have their own grouped cards). */
    private const FLAT_DIMENSIONS = ['eje', 'proyecto', 'licencia'];

    /** Etiquetas humanas por dimensión, mismas cadenas que usa la vista (index.phtml). */
    private const DIMENSION_LABELS = [
        'etapa' => 'Curso', // @translate
        'materia' => 'Materia', // @translate
        'eje' => 'Temática', // @translate
        'proyecto' => 'Proyecto', // @translate
        'licencia' => 'Licencia', // @translate
    ];

    private const OTHER_STAGE = 'Sin etapa'; // @translate

    private const OTHER_COURSE = 'Sin curso'; // @translate

    private const NO_LICENCE = 'Sin licencia'; // @translate

    private CatalogSnapshot $catalogSnapshot;
    private DimensionFacts $dimensionFacts;
    private DimensionCounter $dimensionCounter;
    private DimensionCrosser $dimensionCrosser;
    private CompletenessAggregator $completenessAggregator;
    private CsvExport $csvExport;
    private IntegrityChecker $integrityChecker;
    private CurriculumOutline $curriculumOutline;
    private YearFilter $yearFilter;
    private StageCounts $stageCounts;
    private SubjectCounts $subjectCounts;
    private CoverageMatrix $coverageMatrix;
    private ServiceFigures $serviceFigures;
    private IssueBreakdown $issueBreakdown;

    public function __construct(
        CatalogSnapshot $catalogSnapshot,
        DimensionFacts $dimensionFacts,
        DimensionCounter $dimensionCounter,
        DimensionCrosser $dimensionCrosser,
        CompletenessAggregator $completenessAggregator,
        CsvExport $csvExport,
        IntegrityChecker $integrityChecker,
        CurriculumOutline $curriculumOutline,
        // TASK-111: the transitions of the review service; null leaves its block out.
        private readonly ?WorkflowEventReader $eventReader = null,
        // TASK-112: openings and downloads; null, or turned off, leaves its block out.
        private readonly ?UsageCounter $usageCounter = null
    ) {
        $this->catalogSnapshot = $catalogSnapshot;
        $this->dimensionFacts = $dimensionFacts;
        $this->dimensionCounter = $dimensionCounter;
        $this->dimensionCrosser = $dimensionCrosser;
        $this->completenessAggregator = $completenessAggregator;
        $this->csvExport = $csvExport;
        $this->integrityChecker = $integrityChecker;
        $this->curriculumOutline = $curriculumOutline;
        // Pure and stateless: no wiring needed.
        $this->yearFilter = new YearFilter();
        $this->stageCounts = new StageCounts();
        $this->subjectCounts = new SubjectCounts();
        $this->coverageMatrix = new CoverageMatrix();
        $this->serviceFigures = new ServiceFigures();
        $this->issueBreakdown = new IssueBreakdown();
    }

    /**
     * Every block of the dashboard, narrowed to the creation year (null = all).
     *
     * @return array<string,mixed>
     */
    public function dashboard(?int $year): array
    {
        $dataset = $this->collect(true);
        $facts = $this->yearFilter->apply($dataset['facts'], $year);
        $map = $this->mapFor($dataset['facts']);

        $counts = [];
        foreach (self::FLAT_DIMENSIONS as $dimension) {
            $counts[$dimension] = $this->flatCounts($facts, $dimension, $map);
        }

        $cross = [];
        foreach ($this->dimensionPairs() as [$dimA, $dimB]) {
            $cross["$dimA/$dimB"] = $this->crossModel($facts, $dimA, $dimB, $map);
            $cross["$dimB/$dimA"] = $this->crossModel($facts, $dimB, $dimA, $map);
        }

        $completeness = $this->completenessAggregator->aggregate($this->statusesOf($facts));

        $years = [];
        foreach ($this->yearFilter->years($dataset['facts']) as $value => $count) {
            $years[] = ['year' => $value, 'count' => $count];
        }

        return [
            'dimensions' => self::DIMENSIONS,
            'completeness' => $completeness,
            'issues' => $this->issueBreakdown->build(array_column($facts, 'issues')),
            'bases' => $this->bases($facts),
            'truncated' => $dataset['truncated'],
            'year' => $year,
            'years' => $years,
            'total' => count($facts),
            'hasUniverse' => $map->hasUniverse(),
            'service' => $this->service($dataset['facts'], $year),
            'usage' => $this->usage($dataset['facts'], $year),
            'statsData' => [
                'year' => $year,
                'coverage' => $this->coverageMatrix->build($facts, $map, self::OTHER_STAGE),
                'stageCounts' => $this->stageCounts->build($facts, $map, self::OTHER_STAGE),
                'subjectCounts' => $this->subjectCounts->build($facts, $map, self::OTHER_COURSE),
                'counts' => $counts,
                'cross' => $cross,
                'completeness' => $completeness,
            ],
        ];
    }

    /**
     * One CSV export, chosen by the query parameters of EXPORT_PARAMS; null for
     * an unknown dimension or cross.
     *
     * @param array<string,mixed> $query
     * @return array{filename:string, csv:string}|null
     */
    public function export(array $query): ?array
    {
        $year = YearFilter::parse($query['year'] ?? null);
        $suffix = null !== $year ? '-' . $year : '';
        $type = (string) ($query['type'] ?? '');

        if ('completeness' === $type) {
            $dataset = $this->collect(true);
            $facts = $this->yearFilter->apply($dataset['facts'], $year);
            $result = $this->completenessAggregator->aggregate($this->statusesOf($facts));
            $rows = [
                ['ok', $result['ok']],
                ['warning', $result['warning']],
                ['error', $result['error']],
            ];
            foreach ($this->issueBreakdown->build(array_column($facts, 'issues')) as $issue) {
                $rows[] = [($issue['blocks'] ? 'impide publicar: ' : 'aviso: ') . $issue['label'], $issue['count']];
            }
            return $this->csv(['estado', 'conteo'], $rows, $dataset['truncated'], "oer-completitud$suffix.csv");
        }

        if ('usage' === $type) {
            $dataset = $this->collect(false);
            $usage = $this->usage($dataset['facts'], $year);
            return null === $usage ? null : $this->csv(
                ['id', 'recurso', 'aperturas', 'descargas'],
                array_map('array_values', $usage['rows']),
                $dataset['truncated'],
                "oer-uso$suffix.csv"
            );
        }

        if ('service' === $type) {
            $dataset = $this->collect(false);
            $figures = $this->service($dataset['facts'], $year);
            return null === $figures ? null : $this->csv(
                ['dato', 'motivo', 'valor'],
                $this->serviceFigures->toRows($figures),
                $dataset['truncated'],
                "oer-servicio$suffix.csv"
            );
        }

        $dimension = (string) ($query['dimension'] ?? '');
        $dimension1 = (string) ($query['dimension1'] ?? '');
        $dimension2 = (string) ($query['dimension2'] ?? '');
        $isCross = '' !== $dimension1 && '' !== $dimension2;
        if ('coverage' !== $type && !$isCross && !in_array($dimension, self::DIMENSIONS, true)) {
            return null;
        }
        if (
            $isCross && (!in_array($dimension1, self::DIMENSIONS, true)
            || !in_array($dimension2, self::DIMENSIONS, true)
            || $dimension1 === $dimension2)
        ) {
            return null;
        }

        $dataset = $this->collect(false);
        $facts = $this->yearFilter->apply($dataset['facts'], $year);
        $map = $this->mapFor($dataset['facts']);
        $truncated = $dataset['truncated'];
        $stage = self::idParam($query, 'stage');

        if ('coverage' === $type) {
            $matrix = $this->coverageMatrix->filterStage(
                $this->coverageMatrix->build($facts, $map, self::OTHER_STAGE),
                $stage
            );
            return $this->csv(
                ['Etapa', 'Curso', 'Materia', 'conteo'],
                $this->coverageMatrix->toRows($matrix),
                $truncated,
                "oer-cobertura$suffix.csv"
            );
        }

        if ($isCross) {
            $model = $this->crossModel($facts, $dimension1, $dimension2, $map);
            $rows = [];
            foreach ($model['rows'] as $i => $labelA) {
                foreach ($model['columns'] as $j => $labelB) {
                    if ($model['cells'][$i][$j] > 0) {
                        $rows[] = [$labelA, $labelB, $model['cells'][$i][$j]];
                    }
                }
            }
            return $this->csv(
                [self::DIMENSION_LABELS[$dimension1], self::DIMENSION_LABELS[$dimension2], 'conteo'],
                $rows,
                $truncated,
                "oer-cruce-{$dimension1}-{$dimension2}$suffix.csv"
            );
        }

        if ('etapa' === $dimension) {
            $rows = $this->stageCounts->toRows($this->stageCounts->build($facts, $map, self::OTHER_STAGE));
            return $this->csv(['Etapa', 'Curso', 'conteo'], $rows, $truncated, "oer-etapa$suffix.csv");
        }

        if ('materia' === $dimension) {
            $groups = $this->subjectCounts->filter(
                $this->subjectCounts->build($facts, $map, self::OTHER_COURSE),
                $stage,
                self::idParam($query, 'course')
            );
            return $this->csv(
                ['Etapa', 'Curso', 'Materia', 'conteo'],
                $this->subjectCounts->toRows($groups),
                $truncated,
                "oer-materia$suffix.csv"
            );
        }

        $rows = [];
        foreach ($this->flatCounts($facts, $dimension, $map) as $row) {
            $rows[] = [$row['label'], $row['count']];
        }
        return $this->csv(
            [self::DIMENSION_LABELS[$dimension], 'conteo'],
            $rows,
            $truncated,
            "oer-{$dimension}$suffix.csv"
        );
    }

    /**
     * Openings and downloads of the REA of the page, the most opened first.
     * The year is that of the use.
     *
     * @param array<int, array<string, mixed>> $facts unfiltered
     * @return array{open:int, download:int, rows:list<array{id:int, title:string, open:int, download:int}>}|null
     */
    private function usage(array $facts, ?int $year): ?array
    {
        $totals = $this->usageCounter?->totals($year);
        if (null === $totals) {
            return null;
        }
        $rows = [];
        foreach (array_intersect_key($totals, $facts) as $id => $row) {
            $rows[] = ['id' => $id, 'title' => (string) $facts[$id]['title']] + $row;
        }
        usort($rows, static fn (array $a, array $b): int => [$b['open'], $b['download'], $a['id']]
            <=> [$a['open'], $a['download'], $b['id']]);
        return [
            'open' => array_sum(array_column($rows, 'open')),
            'download' => array_sum(array_column($rows, 'download')),
            'rows' => $rows,
        ];
    }

    /**
     * The figures of the review service over the same REA as the rest of the
     * page. Here the year is that of each decision, not that of the REA.
     *
     * @param array<int, array<string, mixed>> $facts unfiltered
     * @return array<string,mixed>|null
     */
    private function service(array $facts, ?int $year): ?array
    {
        return null === $this->eventReader ? null : $this->serviceFigures->build(
            array_intersect_key($this->eventReader->all(), $facts),
            $year,
            array_column(array_filter(array_column($facts, 'proposal')), 'days')
        );
    }

    /**
     * Facts of every REA, read page by page (spec D13). The integrity status
     * is computed only when a block needs it (spec D14).
     *
     * @return array{facts: array<int, array<string, mixed>>, truncated: bool}
     */
    private function collect(bool $withStatus): array
    {
        $facts = [];
        $now = new \DateTimeImmutable();
        $result = $this->catalogSnapshot->walk(function (array $items) use (&$facts, $withStatus, $now): void {
            $page = $this->dimensionFacts->extract($items);
            foreach ($items as $item) {
                $id = (int) $item->id();
                $page[$id]['title'] = (string) $item->displayTitle();
                $page[$id]['proposal'] = self::proposal($item, $now);
                if ($withStatus) {
                    $integrity = $this->integrityChecker->check($item, false);
                    $page[$id]['status'] = $integrity->getStatus();
                    $page[$id]['issues'] = $integrity->getIssues();
                }
            }
            $facts += $page;
        });
        return ['facts' => $facts, 'truncated' => $result['truncated']];
    }

    /**
     * The wait of a REA in «Propuesto», read from its status as the menu and the
     * list do, so a proposal older than the workflow events counts too (TASK-115).
     *
     * @return array{days:?int}|null null when it is not a proposal
     */
    private static function proposal(ItemRepresentation $item, \DateTimeImmutable $now): ?array
    {
        $status = WorkflowStatus::normalize((string) $item->value(WorkflowStatus::STATUS_TERM)?->value());
        return WorkflowStatus::PROPOSED === $status
            ? ['days' => WorkflowEvent::waiting($item, $now)['days'] ?? null]
            : null;
    }

    /**
     * How many REA have each dimension, so every block can say what it is made of (TASK-115).
     *
     * @param array<int, array<string, mixed>> $facts
     * @return array<string, int>
     */
    private function bases(array $facts): array
    {
        $bases = [];
        foreach (self::DIMENSIONS as $dimension) {
            $bases[$dimension] = self::withDimensions($facts, $dimension);
        }
        return $bases;
    }

    /** @param array<int, array<string, mixed>> $facts */
    private static function withDimensions(array $facts, string ...$dimensions): int
    {
        return count(array_filter($facts, static function (array $row) use ($dimensions): bool {
            foreach ($dimensions as $dimension) {
                if (in_array($row[$dimension] ?? null, [null, []], true)) {
                    return false;
                }
            }
            return true;
        }));
    }

    /**
     * Built from the unfiltered facts, so labels do not depend on the year.
     *
     * @param array<int, array<string, mixed>> $facts
     */
    private function mapFor(array $facts): CurriculumMap
    {
        $ids = static function (string $dimension) use ($facts): array {
            $out = [];
            foreach ($facts as $row) {
                foreach ((array) ($row[$dimension] ?? []) as $id) {
                    $out[(int) $id] = true;
                }
            }
            return array_keys($out);
        };
        return $this->curriculumOutline->load(
            $ids('etapa'),
            $ids('materia'),
            [...$ids('eje'), ...$ids('proyecto')]
        );
    }

    /**
     * @param array<int, array<string, mixed>> $facts
     * @return list<string>
     */
    private function statusesOf(array $facts): array
    {
        return array_values(array_map(static fn (array $row): string => (string) ($row['status'] ?? ''), $facts));
    }

    /**
     * @param array<int, array<string, mixed>> $facts
     * @return list<array{label:string,count:int}>
     */
    private function flatCounts(array $facts, string $dimension, CurriculumMap $map): array
    {
        $rows = [];
        foreach ($this->dimensionCounter->count($facts, $dimension) as $value => $count) {
            $label = $this->labelFor($dimension, $value, $map);
            $rows[$label] = ($rows[$label] ?? 0) + $count;
        }
        $out = [];
        foreach ($rows as $label => $count) {
            $out[] = ['label' => (string) $label, 'count' => $count];
        }
        usort($out, static fn (array $a, array $b): int => $b['count'] <=> $a['count']
            ?: strnatcasecmp($a['label'], $b['label']));
        // What is missing goes last, and only for the licence: every REA should have one.
        $missing = 'licencia' === $dimension ? count($facts) - self::withDimensions($facts, $dimension) : 0;
        if ($missing > 0) {
            $out[] = ['label' => self::NO_LICENCE, 'count' => $missing];
        }
        return $out;
    }

    /**
     * Free 2-dimension cross as ordered labels plus a dense cell grid, so the
     * order survives JSON (spec D12): courses in curriculum order, subjects
     * qualified with their course, the rest in natural label order.
     *
     * @param array<int, array<string, mixed>> $facts
     * @return array{rows:list<string>, columns:list<string>, cells:list<list<int>>, resources:int}
     */
    private function crossModel(array $facts, string $dimA, string $dimB, CurriculumMap $map): array
    {
        $table = $this->dimensionCrosser->cross($facts, $dimA, $dimB);
        $keysB = [];
        foreach ($table as $bCounts) {
            foreach (array_keys($bCounts) as $b) {
                $keysB[$b] = true;
            }
        }
        $rows = $this->orderedLabels($dimA, array_keys($table), $map);
        $columns = $this->orderedLabels($dimB, array_keys($keysB), $map);
        $rowIndex = array_flip($rows);
        $columnIndex = array_flip($columns);
        $cells = array_fill(0, count($rows), array_fill(0, count($columns), 0));
        foreach ($table as $a => $bCounts) {
            foreach ($bCounts as $b => $count) {
                $cells[$rowIndex[$this->labelFor($dimA, $a, $map)]][$columnIndex[$this->labelFor($dimB, $b, $map)]]
                    += $count;
            }
        }
        return [
            'rows' => array_map('strval', $rows),
            'columns' => array_map('strval', $columns),
            'cells' => $cells,
            'resources' => self::withDimensions($facts, $dimA, $dimB),
        ];
    }

    /**
     * @param list<int|string> $values
     * @return list<string> Distinct labels in display order.
     */
    private function orderedLabels(string $dimension, array $values, CurriculumMap $map): array
    {
        if ('etapa' === $dimension) {
            $rank = array_flip($map->orderedCourseIds());
            usort($values, function ($a, $b) use ($rank, $map): int {
                $ra = $rank[(int) $a] ?? PHP_INT_MAX;
                $rb = $rank[(int) $b] ?? PHP_INT_MAX;
                return $ra <=> $rb ?: strnatcasecmp($map->label((int) $a), $map->label((int) $b));
            });
            $labels = array_map(fn ($value): string => $this->labelFor($dimension, $value, $map), $values);
        } else {
            $labels = array_map(fn ($value): string => $this->labelFor($dimension, $value, $map), $values);
            usort($labels, 'strnatcasecmp');
        }
        return array_values(array_unique($labels));
    }

    private function labelFor(string $dimension, int|string $value, CurriculumMap $map): string
    {
        if ('licencia' === $dimension) {
            return (string) $value;
        }
        $label = 'materia' === $dimension ? $map->qualifiedSubjectLabel((int) $value) : $map->label((int) $value);
        // «Proyecto sin nombre»: said alone, «Sin nombre» does not tell what is missing.
        return CurriculumMap::UNNAMED === $label ? self::DIMENSION_LABELS[$dimension] . ' sin nombre' : $label;
    }

    /** @param array<string,mixed> $query */
    private static function idParam(array $query, string $name): ?int
    {
        $raw = trim((string) ($query[$name] ?? ''));
        return preg_match('/^\d{1,10}$/', $raw) ? (int) $raw : null;
    }

    /**
     * @param list<string> $headers
     * @param list<list<int|string>> $rows
     * @return array{filename:string, csv:string}
     */
    private function csv(array $headers, array $rows, bool $truncated, string $filename): array
    {
        if ($truncated) {
            // ADR-0013: nunca mentir en silencio sobre un total.
            $rows[] = [
                '# NOTA',
                'Resultado acotado a los primeros ' . CatalogSnapshot::STATS_CAP . ' recursos educativos del catálogo',
            ];
        }
        return ['filename' => $filename, 'csv' => $this->csvExport->toCsv($headers, $rows)];
    }

    /** @return list<array{0:string,1:string}> Los 10 pares únicos entre las 5 dimensiones. */
    private function dimensionPairs(): array
    {
        $pairs = [];
        foreach (self::DIMENSIONS as $i => $dimA) {
            foreach (self::DIMENSIONS as $j => $dimB) {
                if ($j > $i) {
                    $pairs[] = [$dimA, $dimB];
                }
            }
        }
        return $pairs;
    }
}
