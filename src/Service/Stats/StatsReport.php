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

    /** The tabs of the page, one per question (TASK-116). The first one opens it. */
    public const TABS = ['resumen', 'cobertura', 'calidad', 'revision', 'uso', 'explorar'];

    /** Here the year is that of the decision or the use, not that of the REA. */
    public const BY_EVENT = ['revision', 'uso'];

    /** The cross shown when none is chosen. */
    private const CROSS = ['materia', 'licencia'];

    /** Warnings of «Qué atender primero», besides those that stop a publication. */
    private const FIRST_ISSUES = ['published_out_of_flow|curation:status', 'missing_alignment|lrmi:educationalLevel'];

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
    private MonthlyAdditions $monthlyAdditions;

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
        $this->monthlyAdditions = new MonthlyAdditions();
    }

    /**
     * One tab of the page (TASK-116), narrowed to a year (null = all). Each tab
     * computes only its own blocks. The year is that of the entry in the
     * catalogue, except in the tabs of BY_EVENT.
     *
     * @return array<string,mixed>
     */
    public function dashboard(
        string $tab,
        ?int $year,
        ?int $stage = null,
        string $dimA = self::CROSS[0],
        string $dimB = self::CROSS[1]
    ): array {
        $tabs = array_values(array_filter(self::TABS, fn (string $name): bool => match ($name) {
            'revision' => null !== $this->eventReader,
            'uso' => (bool) $this->usageCounter?->enabled(),
            default => true,
        }));
        $tab = in_array($tab, $tabs, true) ? $tab : $tabs[0];

        $dataset = $this->collect(in_array($tab, ['resumen', 'calidad'], true));
        $all = $dataset['facts'];
        $facts = in_array($tab, self::BY_EVENT, true) ? $all : $this->yearFilter->apply($all, $year);
        // The list has no filter by year and is not cut at STATS_CAP: a link would open other REA.
        $linked = null === $year && !$dataset['truncated'];

        $page = [
            'tab' => $tab,
            'tabs' => $tabs,
            'year' => $year,
            'years' => $this->yearsFor($tab, $all),
            'total' => count($facts),
            'public' => self::countPublic($facts),
            'truncated' => $dataset['truncated'],
            'waiting' => count(self::waits($all)),
            'bases' => $this->bases($facts),
        ];
        return $page + match ($tab) {
            'resumen' => $this->summaryTab($all, $facts, $year, $linked),
            'cobertura' => $this->coverageTab($facts, $this->mapFor($all), $stage, $linked),
            'calidad' => $this->qualityTab($facts, $linked) + [
                'counts' => ['licencia' => $this->flatCounts($facts, 'licencia', $this->mapFor([]), $linked)],
            ],
            'revision' => ['service' => $this->service($all, $year)],
            'uso' => ['usage' => $this->usage($all, $year)],
            'explorar' => $this->exploreTab($facts, $this->mapFor($all), $dimA, $dimB),
        };
    }

    /**
     * @param array<int, array<string, mixed>> $all
     * @param array<int, array<string, mixed>> $facts
     * @return array<string,mixed>
     */
    private function summaryTab(array $all, array $facts, ?int $year, bool $linked): array
    {
        $quality = $this->qualityTab($facts, $linked);
        $first = array_filter(
            $quality['issues'],
            static fn (array $issue): bool => $issue['blocks'] || in_array($issue['key'], self::FIRST_ISSUES, true)
        );
        return [
            'service' => $this->service($all, null),
            'usage' => $this->usage($all, null),
            'first' => array_values($first),
            'months' => $this->monthlyAdditions->build($facts, $year, new \DateTimeImmutable()),
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $facts
     * @return array{completeness:array<string,int|float>, issues:list<array<string,mixed>>}
     */
    private function qualityTab(array $facts, bool $linked): array
    {
        $issues = $this->issueBreakdown->build(array_column($facts, 'issues'));
        foreach ($issues as $i => $issue) {
            $issues[$i]['filter'] = self::listFilter($issue['filter'], $linked);
        }
        return [
            'completeness' => $this->completenessAggregator->aggregate($this->statusesOf($facts)),
            'issues' => $issues,
        ];
    }

    /**
     * The map of one stage: the one asked for, or the one with most REA.
     *
     * @param array<int, array<string, mixed>> $facts
     * @return array<string,mixed>
     */
    private function coverageTab(array $facts, CurriculumMap $map, ?int $stage, bool $linked): array
    {
        $matrix = $this->coverageMatrix->build($facts, $map, self::OTHER_STAGE);
        $stageCounts = $this->stageCounts->build($facts, $map, self::OTHER_STAGE);
        $stages = array_map(
            static fn (array $row): array => ['id' => $row['id'] ?? 0, 'label' => $row['label']],
            $matrix['stages']
        );
        $ids = array_column($stages, 'id');
        if (!in_array($stage, $ids, true)) {
            $totals = array_intersect_key(
                array_combine(
                    array_map(static fn (array $group): int => $group['stageId'] ?? 0, $stageCounts),
                    array_column($stageCounts, 'total')
                ),
                array_flip($ids)
            );
            $stage = [] === $totals ? ($ids[0] ?? null) : (int) array_search(max($totals), $totals, true);
        }
        foreach ($stageCounts as $i => $group) {
            foreach ($group['courses'] as $j => $course) {
                $stageCounts[$i]['courses'][$j]['filter'] = self::listFilter(['stage' => $course['courseId']], $linked);
            }
        }
        $counts = [];
        foreach (['eje', 'proyecto'] as $dimension) {
            $counts[$dimension] = $this->flatCounts($facts, $dimension, $map, $linked);
        }
        return [
            'hasUniverse' => $map->hasUniverse(),
            'coverage' => $matrix,
            'stages' => $stages,
            'stage' => $stage,
            'stageMap' => $stageMap = $this->coverageMatrix->filterStage($matrix, $stage),
            'stageSummary' => $this->coverageMatrix->summary($stageMap),
            'stageCounts' => $stageCounts,
            'counts' => $counts,
            'linked' => $linked,
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $facts
     * @return array<string,mixed>
     */
    private function exploreTab(array $facts, CurriculumMap $map, string $dimA, string $dimB): array
    {
        if (!self::isCross($dimA, $dimB)) {
            [$dimA, $dimB] = self::CROSS;
        }
        return [
            'dimensions' => self::DIMENSIONS,
            'a' => $dimA,
            'b' => $dimB,
            'cross' => $this->crossModel($facts, $dimA, $dimB, $map),
        ];
    }

    private static function isCross(string $dimA, string $dimB): bool
    {
        return $dimA !== $dimB
            && in_array($dimA, self::DIMENSIONS, true)
            && in_array($dimB, self::DIMENSIONS, true);
    }

    /**
     * The search of the master view that brings the REA of a figure: like the
     * statistics, without the discarded ones. Null when there is none.
     *
     * @param array<string,mixed>|null $filter
     * @return array<string,mixed>|null
     */
    private static function listFilter(?array $filter, bool $linked): ?array
    {
        return null === $filter || !$linked ? null : $filter + ['status' => 'active'];
    }

    /**
     * The years to choose from: with their REA, or, where the year is that of what
     * happened, every year since the first REA.
     *
     * @param array<int, array<string, mixed>> $facts
     * @return list<array{year:int, count:?int}>
     */
    private function yearsFor(string $tab, array $facts): array
    {
        $years = $this->yearFilter->years($facts);
        if (in_array($tab, self::BY_EVENT, true)) {
            $now = (int) date('Y');
            $years = array_fill_keys(range($now, min([$now, ...array_keys($years)])), null);
        }
        $out = [];
        foreach ($years as $year => $count) {
            $out[] = ['year' => $year, 'count' => $count];
        }
        return $out;
    }

    /** @param array<int, array<string, mixed>> $facts */
    private static function countPublic(array $facts): int
    {
        return count(array_filter(array_column($facts, 'public')));
    }

    /**
     * @param array<int, array<string, mixed>> $facts
     * @return list<?int> days each proposal has waited
     */
    private static function waits(array $facts): array
    {
        return array_column(array_filter(array_column($facts, 'proposal')), 'days');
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
            $total = count($facts);
            return $this->csv(
                ['estado', 'conteo'],
                $rows,
                $dataset['truncated'],
                $total,
                $total,
                'oer-completitud',
                $year
            );
        }

        if ('usage' === $type) {
            $dataset = $this->collect(false);
            $usage = $this->usage($dataset['facts'], $year);
            return null === $usage ? null : $this->csv(
                ['id', 'recurso', 'aperturas', 'descargas'],
                array_map('array_values', $usage['rows']),
                $dataset['truncated'],
                count($dataset['facts']),
                count($dataset['facts']),
                'oer-uso',
                $year
            );
        }

        if ('service' === $type) {
            $dataset = $this->collect(false);
            $figures = $this->service($dataset['facts'], $year);
            return null === $figures ? null : $this->csv(
                ['dato', 'motivo', 'valor'],
                $this->serviceFigures->toRows($figures),
                $dataset['truncated'],
                count($dataset['facts']),
                count($dataset['facts']),
                'oer-servicio',
                $year
            );
        }

        $dimension = (string) ($query['dimension'] ?? '');
        $dimension1 = (string) ($query['dimension1'] ?? '');
        $dimension2 = (string) ($query['dimension2'] ?? '');
        $isCross = '' !== $dimension1 && '' !== $dimension2;
        if ('coverage' !== $type && !$isCross && !in_array($dimension, self::DIMENSIONS, true)) {
            return null;
        }
        if ($isCross && !self::isCross($dimension1, $dimension2)) {
            return null;
        }

        $dataset = $this->collect(false);
        $facts = $this->yearFilter->apply($dataset['facts'], $year);
        $map = $this->mapFor($dataset['facts']);
        $truncated = $dataset['truncated'];
        $total = count($facts);
        $stage = self::idParam($query, 'stage');

        if ('coverage' === $type) {
            $matrix = $this->coverageMatrix->filterStage(
                $this->coverageMatrix->build($facts, $map, self::OTHER_STAGE),
                $stage
            );
            return $this->csv(
                ['Etapa', 'Curso', 'Materia', 'públicos', 'sin publicar'],
                $this->coverageMatrix->toRows($matrix),
                $truncated,
                $matrix['resources'],
                $total,
                'oer-cobertura',
                $year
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
                $model['resources'],
                $total,
                "oer-cruce-{$dimension1}-{$dimension2}",
                $year
            );
        }

        if ('etapa' === $dimension) {
            $rows = $this->stageCounts->toRows($this->stageCounts->build($facts, $map, self::OTHER_STAGE));
            $base = self::withDimensions($facts, 'etapa');
            return $this->csv(['Etapa', 'Curso', 'conteo'], $rows, $truncated, $base, $total, 'oer-etapa', $year);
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
                self::withDimensions($facts, 'materia'),
                $total,
                'oer-materia',
                $year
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
            // The rows of the licence include the REA without one.
            'licencia' === $dimension ? $total : self::withDimensions($facts, $dimension),
            $total,
            "oer-{$dimension}",
            $year
        );
    }

    /**
     * Openings and downloads of the REA of the page, the most opened first.
     * The year is that of the use.
     *
     * @param array<int, array<string, mixed>> $facts unfiltered
     * @return array{open:int, download:int, public:int, opened:int,
     *     rows:list<array{id:int, title:string, open:int, download:int}>}|null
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
            'public' => self::countPublic($facts),
            'opened' => count(array_filter(
                $rows,
                static fn (array $row): bool => $row['open'] > 0 && $facts[$row['id']]['public']
            )),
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
            self::waits($facts)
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
     * @return list<array{label:string, count:int, filter:?array<string,mixed>}>
     */
    private function flatCounts(array $facts, string $dimension, CurriculumMap $map, bool $linked = false): array
    {
        $rows = [];
        $found = [];
        foreach ($this->dimensionCounter->count($facts, $dimension) as $value => $count) {
            $label = $this->labelFor($dimension, $value, $map);
            $rows[$label] = ($rows[$label] ?? 0) + $count;
            $found[$label][] = $value;
        }
        if ('licencia' === $dimension) {
            $found = self::licenceAddresses($facts, $rows);
        }
        $param = ['eje' => 'axis', 'proyecto' => 'project', 'licencia' => 'licence'][$dimension];
        $out = [];
        foreach ($rows as $label => $count) {
            $one = 1 === count($found[$label] ?? []) ? [$param => $found[$label][0]] : null;
            $out[] = ['label' => (string) $label, 'count' => $count, 'filter' => self::listFilter($one, $linked)];
        }
        usort($out, static fn (array $a, array $b): int => $b['count'] <=> $a['count']
            ?: strnatcasecmp($a['label'], $b['label']));
        // What is missing goes last, and only for the licence: every REA should have one.
        $missing = 'licencia' === $dimension ? count($facts) - self::withDimensions($facts, $dimension) : 0;
        if ($missing > 0) {
            $out[] = [
                'label' => self::NO_LICENCE,
                'count' => $missing,
                'filter' => self::listFilter(['missing' => ['licence']], $linked),
            ];
        }
        return $out;
    }

    /**
     * The address that brings from the list the same REA a licence counts. The list
     * searches by one address, and finds a REA by any of its licences, not only the
     * first: when the amounts differ there is none.
     *
     * @param array<int, array<string, mixed>> $facts
     * @param array<string, int> $rows name => REA
     * @return array<string, list<string>>
     */
    private static function licenceAddresses(array $facts, array $rows): array
    {
        $withAddress = array_count_values(array_merge(...array_column($facts, 'licenceUris')));
        $found = [];
        foreach ($facts as $row) {
            $address = $row['licenceUris'][0] ?? null;
            if (null !== $address && $withAddress[$address] === ($rows[$row['licencia']] ?? null)) {
                $found[$row['licencia']] = [$address];
            }
        }
        return $found;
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
    private function csv(
        array $headers,
        array $rows,
        bool $truncated,
        int $base,
        int $total,
        string $name,
        ?int $year
    ): array {
        // TASK-116: a file travels on its own, so it says when and on what it was computed.
        $rows[] = ['# NOTA', sprintf(
            'Calculado el %s con %d de %d recursos educativos. Periodo: %s',
            date('Y-m-d'),
            $base,
            $total,
            $year ?? 'todos los años'
        )];
        if ($truncated) {
            // ADR-0013: nunca mentir en silencio sobre un total.
            $rows[] = [
                '# NOTA',
                'Resultado acotado a los primeros ' . CatalogSnapshot::STATS_CAP . ' recursos educativos del catálogo',
            ];
        }
        $filename = $name . (null === $year ? '' : "-$year") . '.csv';
        return ['filename' => $filename, 'csv' => $this->csvExport->toCsv($headers, $rows)];
    }
}
