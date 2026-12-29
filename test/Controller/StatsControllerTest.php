<?php

namespace OERManager\Test\Controller;

use OERManager\Controller\Admin\StatsController;
use OERManager\Service\Curriculum\CurriculumTerms;
use OERManager\Service\IntegrityChecker;
use OERManager\Service\IntegrityResult;
use OERManager\Service\Stats\CatalogSnapshot;
use OERManager\Service\Stats\CompletenessAggregator;
use OERManager\Service\Stats\CurriculumOutline;
use OERManager\Service\Stats\DimensionFacts;
use OERManager\Service\Stats\DimensionCounter;
use OERManager\Service\Stats\DimensionCrosser;
use OERManager\Service\Stats\CsvExport;
use OERManager\Service\Stats\StatsReport;
use OERManager\Service\Stats\WorkflowEventReader;
use OERManager\Service\Usage\UsageCounter;
use OERManager\Service\Workflow\WorkflowEvent;
use OERManager\Service\Workflow\WorkflowStatus;
use Omeka\Api\Manager;
use Omeka\Api\Response;
use Omeka\Api\Representation\ItemRepresentation;
use Omeka\Api\Representation\ValueRepresentation;
use OERManager\Test\Support\TemplateRenderer;
use PHPUnit\Framework\TestCase;

class StatsControllerTest extends TestCase
{
    /** @var list<array<string,mixed>> rows of the workflow events */
    private array $events = [];
    /** @var array<int, array{open:int, download:int}>|null */
    private ?array $usage = null;
    /** @var list<array{severity:string, code:string, field:string, message:string}> */
    private array $issues = [];
    /** @var list<int> REA in «Propuesto», with no date */
    private array $proposed = [];
    /** @var list<int> */
    private array $private = [];
    /** @var list<int> REA with a second licence, «CC BY», after their first one */
    private array $twoLicences = [];
    private bool $termsFound = true;
    private ?string $licence = 'CC BY';

    /**
     * One REA per entry: [id, year]. Each REA links to the same term (id 7,
     * «Course») in every resource dimension and carries licence «CC BY».
     *
     * @param list<array{0:int, 1:int}> $reas
     */
    private function controller(array $reas = [[1, 2026]], int $total = 20000): StatsController
    {
        $term = $this->createMock(ItemRepresentation::class);
        $term->method('id')->willReturn(7);
        $term->method('displayTitle')->willReturn('Course');
        $term->method('value')->willReturnCallback(static fn ($t, $options = []) => $options['default'] ?? null);
        $value = $this->createMock(ValueRepresentation::class);
        $value->method('valueResource')->willReturn($term);
        $value->method('value')->willReturn($this->licence);
        $value->method('uri')->willReturn(null === $this->licence ? null : 'https://example.org/l');

        $other = $this->createMock(ValueRepresentation::class);
        $other->method('value')->willReturn('CC0');
        $other->method('uri')->willReturn('https://example.org/zero');

        $proposal = $this->createMock(ValueRepresentation::class);
        $proposal->method('value')->willReturn(WorkflowStatus::PROPOSED);

        $items = [];
        foreach ($reas as [$id, $year]) {
            $item = $this->createMock(ItemRepresentation::class);
            $item->method('id')->willReturn($id);
            $item->method('isPublic')->willReturn(!in_array($id, $this->private, true));
            $item->method('created')->willReturn(new \DateTime("$year-05-01"));
            $item->method('value')->willReturnCallback(
                fn ($term, $options = []) => match (true) {
                    WorkflowStatus::STATUS_TERM === $term => in_array($id, $this->proposed, true) ? $proposal : null,
                    'dcterms:license' === $term && in_array($id, $this->twoLicences, true)
                        => isset($options['all']) ? [$other, $value] : $other,
                    isset($options['all']) => [$value],
                    default => $value,
                }
            );
            $items[] = $item;
        }

        $api = $this->createMock(Manager::class);
        $api->method('search')->willReturnCallback(
            fn (string $resource, array $query) => match (true) {
                'resource_classes' === $resource => new Response([$term], 1),
                isset($query['resource_class_id']) => new Response($items, $total),
                default => new Response($this->termsFound ? [$term] : [], 1),
            }
        );
        $counter = $this->createMock(UsageCounter::class);
        $counter->method('enabled')->willReturnCallback(fn (): bool => null !== $this->usage);
        $counter->method('totals')->willReturnCallback(fn (): ?array => $this->usage);
        $checker = $this->createMock(IntegrityChecker::class);
        $checker->method('check')->willReturnCallback(fn (): IntegrityResult => new IntegrityResult($this->issues));
        $controller = new StatsController(new StatsReport(
            new CatalogSnapshot($api),
            new DimensionFacts(),
            new DimensionCounter(),
            new DimensionCrosser(),
            new CompletenessAggregator(),
            new CsvExport(),
            $checker,
            new CurriculumOutline($api, $this->createMock(CurriculumTerms::class)),
            new WorkflowEventReader(fn (): array => $this->events),
            $counter
        ));
        $controller->plugins = ['response' => new \Laminas\Http\Response(), 'params' => new class {
            public array $query = [];
            public function fromQuery($key, $default = null)
            {
                return $this->query[$key] ?? $default;
            }
        }];
        return $controller;
    }

    /** @param array<string,string> $query */
    private static function open(StatsController $controller, array $query): \Laminas\View\Model\ViewModel
    {
        $controller->plugins['params']->query = $query;
        return $controller->indexAction();
    }

    private static function html(\Laminas\View\Model\ViewModel $view): string
    {
        return (new TemplateRenderer())->render('oer-manager/admin/stats/index', (array) $view->getVariables());
    }

    /** TASK-116: one tab per question, each with its own address; the summary opens the page. */
    public function testTheSummaryOpensThePageAndEachTabHasItsAddress(): void
    {
        $this->usage = [];
        $controller = $this->controller();
        $this->assertSame('resumen', self::open($controller, [])->getVariable('tab'));
        $this->assertSame('resumen', self::open($controller, ['tab' => 'nope'])->getVariable('tab'));
        $view = self::open($controller, ['tab' => 'calidad']);
        $this->assertSame('calidad', $view->getVariable('tab'));
        $this->assertSame(
            ['resumen', 'cobertura', 'calidad', 'revision', 'uso', 'explorar'],
            $view->getVariable('tabs')
        );
        $html = self::html($view);
        $this->assertMatchesRegularExpression('~href="[^"]*tab=calidad"[^>]*aria-current="page"~', $html);
        $this->assertStringContainsString('tab=cobertura', $html);
    }

    /** Without the count of uses there is no such tab, not even by its address. */
    public function testTheTabOfUseExistsOnlyWhenItIsCounted(): void
    {
        $view = self::open($this->controller(), ['tab' => 'uso']);
        $this->assertNotContains('uso', $view->getVariable('tabs'));
        $this->assertSame('resumen', $view->getVariable('tab'));
    }

    public function testEveryTabRenders(): void
    {
        $this->usage = [1 => ['open' => 2, 'download' => 1]];
        $this->proposed = [2];
        $this->private = [2];
        $this->issues = [['severity' => 'warning', 'code' => 'missing_license', 'field' => 'dcterms:license',
            'message' => 'x']];
        $controller = $this->controller([[1, 2026], [2, 2026]], 2);
        $expected = [
            'resumen' => ['Qué atender primero', 'status=proposed', 'missing%5B0%5D=licence', '1 de 2'],
            'cobertura' => ['Calculado con 0 de 2', '<details', 'stage=7'],
            'calidad' => ['Impide publicar', 'CC BY'],
            'revision' => ['en espera ahora', 'De 7 a 13 días'],
            'uso' => ['0 de 1'],
            'explorar' => ['dimension1=materia', 'type=coverage', 'type=usage', '<table'],
        ];
        foreach ($expected as $tab => $texts) {
            $html = self::html(self::open($controller, ['tab' => $tab]));
            foreach ($texts as $text) {
                $this->assertStringContainsString($text, $html, $tab);
            }
        }
    }

    /** TASK-116: a figure opens the list of the REA it counts; with a year it cannot, so it does not. */
    public function testFiguresLinkToTheList(): void
    {
        $controller = $this->controller([[1, 2026]], 1);
        $row = self::open($controller, ['tab' => 'cobertura'])->getVariable('counts')['eje'][0];
        $this->assertSame(['axis' => 7, 'status' => 'active'], $row['filter']);
        $licence = self::open($controller, ['tab' => 'calidad'])->getVariable('counts')['licencia'][0];
        $this->assertSame(['licence' => 'https://example.org/l', 'status' => 'active'], $licence['filter']);
        $row = self::open($controller, ['tab' => 'cobertura', 'year' => '2026'])->getVariable('counts')['eje'][0];
        $this->assertNull($row['filter']);
    }

    /** A REA counts once, by its first licence, but the list finds it by any of them. */
    public function testALicenceWhoseListWouldBringMoreReaHasNoLink(): void
    {
        $this->twoLicences = [2];
        $rows = self::open($this->controller([[1, 2026], [2, 2026]], 2), ['tab' => 'calidad'])
            ->getVariable('counts')['licencia'];
        $filters = array_column($rows, 'filter', 'label');
        $this->assertNull($filters['CC BY']);
        $this->assertSame('https://example.org/zero', $filters['CC0']['licence']);
    }

    public function testCoverageOpensOnOneStage(): void
    {
        $view = self::open($this->controller(), ['tab' => 'cobertura', 'stage' => '999']);
        $this->assertNull($view->getVariable('stage'));
        $this->assertSame([], $view->getVariable('coverage')['rows']);
        // No curriculum item set: the term is not a known course, so it lands in «Sin etapa».
        $groups = $view->getVariable('stageCounts');
        $this->assertSame('Sin etapa', $groups[0]['label']);
        $this->assertSame('Course', $groups[0]['courses'][0]['label']);
        $this->assertFalse($view->getVariable('hasUniverse'));
        $this->assertSame(0, $view->getVariable('coverage')['resources']);
    }

    public function testExploreCrossesTheTwoChosenDimensions(): void
    {
        $controller = $this->controller();
        $view = self::open($controller, ['tab' => 'explorar', 'a' => 'eje', 'b' => 'etapa']);
        $this->assertSame(['eje', 'etapa'], [$view->getVariable('a'), $view->getVariable('b')]);
        $this->assertSame([[1]], $view->getVariable('cross')['cells']);
        $this->assertSame(1, $view->getVariable('cross')['resources']);
        // The same dimension twice, or an unknown one, falls back to the default cross.
        foreach ([['a' => 'eje', 'b' => 'eje'], ['a' => 'x', 'b' => 'eje']] as $wrong) {
            $view = self::open($controller, ['tab' => 'explorar'] + $wrong);
            $this->assertSame(['materia', 'licencia'], [$view->getVariable('a'), $view->getVariable('b')]);
        }
    }

    /** Bars of different stages are compared with each other, so they share the scale. */
    public function testBarsCanShareTheirScale(): void
    {
        $html = (new TemplateRenderer())->render('oer-manager/admin/stats/bars', [
            'rows' => [['label' => 'x', 'count' => 1]], 'listUrl' => static fn (): string => '', 'max' => 4,
        ]);
        $this->assertStringContainsString('width: 25%', $html);
        $this->assertStringContainsString('>1</span>', $html);
    }

    public function testAnEmptyCatalogueRendersEveryTab(): void
    {
        $this->usage = [];
        $controller = $this->controller([], 0);
        foreach (['resumen', 'cobertura', 'calidad', 'revision', 'uso', 'explorar'] as $tab) {
            $this->assertStringContainsString('<h2', self::html(self::open($controller, ['tab' => $tab])), $tab);
        }
    }

    /** TASK-115: every block says how many REA it is computed on. */
    public function testEveryBlockCarriesItsBase(): void
    {
        $view = self::open($this->controller([[1, 2026], [2, 2026]], 2), ['tab' => 'cobertura']);
        $this->assertSame(
            ['etapa' => 2, 'materia' => 2, 'eje' => 2, 'proyecto' => 2, 'licencia' => 2],
            $view->getVariable('bases')
        );
    }

    /** TASK-115: the reasons behind the completeness, on the page and in its CSV. */
    public function testCompletenessNamesItsReasons(): void
    {
        $this->issues = [['severity' => 'warning', 'code' => 'missing_license', 'field' => 'dcterms:license',
            'message' => 'x']];
        $controller = $this->controller([[1, 2026], [2, 2026]], 2);
        $issue = self::open($controller, ['tab' => 'calidad'])->getVariable('issues')[0];
        $this->assertSame(['Sin licencia', true, 2], [$issue['label'], $issue['blocks'], $issue['count']]);
        $this->assertSame(['missing' => ['licence'], 'status' => 'active'], $issue['filter']);
        $controller->plugins['params']->query = ['type' => 'completeness'];
        $this->assertStringContainsString('"impide publicar: Sin licencia",2', $controller->exportAction()->getContent());
    }

    /** TASK-115: a proposal without events waits too, whatever the year of the page. */
    public function testWaitingCountsEveryProposal(): void
    {
        $this->proposed = [1, 2];
        $controller = $this->controller([[1, 2025], [2, 2026], [3, 2026]], 3);
        $view = self::open($controller, ['tab' => 'revision', 'year' => '2026']);
        $this->assertSame([2, 2], [$view->getVariable('service')['waiting']['count'], $view->getVariable('waiting')]);
        $controller->plugins['params']->query = ['type' => 'service'];
        $this->assertStringContainsString('"en espera ahora",,2', $controller->exportAction()->getContent());
    }

    public function testReaWithoutLicenceHaveTheirOwnRow(): void
    {
        $this->licence = null;
        $view = self::open($this->controller([[1, 2026], [2, 2026]], 2), ['tab' => 'calidad']);
        $this->assertSame(
            [['label' => 'Sin licencia', 'count' => 2, 'filter' => ['missing' => ['licence'], 'status' => 'active']]],
            $view->getVariable('counts')['licencia']
        );
        $this->assertSame(0, $view->getVariable('bases')['licencia']);
    }

    public function testATermThatCannotBeReadIsNotShownByItsNumber(): void
    {
        $this->termsFound = false;
        $controller = $this->controller();
        $counts = self::open($controller, ['tab' => 'cobertura'])->getVariable('counts');
        $this->assertSame('Proyecto sin nombre', $counts['proyecto'][0]['label']);
        $this->assertSame('Temática sin nombre', $counts['eje'][0]['label']);
        $cross = self::open($controller, ['tab' => 'explorar'])->getVariable('cross');
        $this->assertSame(['Materia sin nombre'], $cross['rows']);
    }

    public function testYearFilterNarrowsEveryBlock(): void
    {
        $controller = $this->controller([[1, 2025], [2, 2026], [3, 2026]], 3);
        $view = self::open($controller, ['tab' => 'calidad', 'year' => '2026']);
        $this->assertSame(2026, $view->getVariable('year'));
        $this->assertSame(2, $view->getVariable('total'));
        $this->assertFalse($view->getVariable('truncated'));
        $this->assertSame(2, $view->getVariable('completeness')['total']);
        $this->assertSame(2, $view->getVariable('counts')['licencia'][0]['count']);
        // The choice list still offers every year.
        $this->assertSame(
            [['year' => 2026, 'count' => 2], ['year' => 2025, 'count' => 1]],
            $view->getVariable('years')
        );
        $view = self::open($controller, ['tab' => 'cobertura', 'year' => '2026']);
        $this->assertSame(2, $view->getVariable('stageCounts')[0]['total']);

        foreach (
            [['type' => 'completeness'], ['dimension' => 'licencia'], ['dimension' => 'etapa'],
            ['dimension' => 'materia'], ['type' => 'coverage'],
            ['dimension1' => 'licencia', 'dimension2' => 'eje']] as $query
        ) {
            $controller->plugins['params']->query = $query + ['year' => '2025'];
            $response = $controller->exportAction();
            $this->assertStringContainsString('-2025.csv', $response->headers['Content-Disposition']);
            $this->assertStringNotContainsString(',2', $response->getContent(), json_encode($query));
            // TASK-116: a file says when and on how many REA it was computed.
            $this->assertMatchesRegularExpression(
                '/Calculado el \d{4}-\d\d-\d\d con [01] de 1 recursos educativos/',
                $response->getContent()
            );
        }
    }

    public function testCsvExportsAndInvalidDimensions(): void
    {
        $controller = $this->controller();
        $expectedHeaders = [
            'type=completeness' => 'estado,conteo',
            'dimension=etapa' => 'Etapa,Curso,conteo',
            'dimension=materia' => 'Etapa,Curso,Materia,conteo',
            'type=coverage' => 'Etapa,Curso,Materia,públicos,"sin publicar"',
            'dimension=licencia' => 'Licencia,conteo',
            'dimension1=etapa&dimension2=licencia' => 'Curso,Licencia,conteo',
        ];
        foreach ($expectedHeaders as $query => $header) {
            parse_str($query, $params);
            $controller->plugins['params']->query = $params;
            $response = $controller->exportAction();
            $this->assertSame('text/csv; charset=utf-8', $response->headers['Content-Type']);
            $this->assertStringStartsWith($header . "\n", $response->getContent(), $query);
            $this->assertStringContainsString('# NOTA', $response->getContent());
        }
        foreach (
            [[], ['dimension' => 'invalid'], ['dimension1' => 'etapa', 'dimension2' => 'etapa'],
            ['dimension1' => 'etapa', 'dimension2' => 'nope']] as $query
        ) {
            $controller->plugins['params']->query = $query;
            $this->assertSame('unknown_dimension', $controller->exportAction()->getVariable('error'));
            $this->assertSame(404, $controller->getResponse()->getStatusCode());
        }
    }

    /** TASK-111: only the REA of the page count, and the year is that of the decision. */
    public function testTheReviewServiceIsShownAndExported(): void
    {
        $row = static fn (int $id, string $day, string $action, string $to, string $detail = ''): array => [
            'id' => $id,
            'moment' => $day,
            'payload' => WorkflowEvent::encode(WorkflowEvent::build($action, null, $to, $detail)),
        ];
        $this->events = [
            $row(1, '2026-03-01', 'propose', 'Propuesto'),
            $row(1, '2026-03-04', 'reject', 'Rechazado', 'Licencia'),
            $row(999, '2026-03-04', 'reject', 'Rechazado', 'Otro'),
        ];
        $controller = $this->controller([[1, 2025]], 1);
        $controller->plugins['params']->query = ['year' => '2026'];
        $service = self::open($controller, ['tab' => 'revision', 'year' => '2026'])->getVariable('service');
        $this->assertSame(1, $service['decisions']['reject']);
        $this->assertSame(3, $service['days']['median']);

        $controller->plugins['params']->query = ['type' => 'service', 'year' => '2026'];
        $csv = $controller->exportAction()->getContent();
        $this->assertStringContainsString('"motivo de rechazo",Licencia,1', $csv);
        $this->assertStringNotContainsString('Otro', $csv);
    }

    /** TASK-112: without the count there is no block; with it, only the REA of the page. */
    public function testTheUsesAreShownAndExportedWhenTheyAreCounted(): void
    {
        $controller = $this->controller([[1, 2026], [2, 2026]], 2);
                $controller->plugins['params']->query = ['type' => 'usage'];
        $this->assertSame(['error' => 'unknown_dimension'], $controller->exportAction()->getVariables());

        $this->usage = [
            1 => ['open' => 2, 'download' => 1],
            2 => ['open' => 5, 'download' => 0],
            999 => ['open' => 9, 'download' => 9],
        ];
        $controller = $this->controller([[1, 2026], [2, 2026]], 2);
        $usage = self::open($controller, ['tab' => 'uso'])->getVariable('usage');
        $this->assertSame([2, 2], [$usage['opened'], $usage['public']]);
        $this->assertSame([7, 1, [2, 1]], [$usage['open'], $usage['download'], array_column($usage['rows'], 'id')]);
        $controller->plugins['params']->query = ['type' => 'usage'];
        $this->assertStringContainsString("id,recurso,aperturas,descargas\n2,", $controller->exportAction()->getContent());
    }

    public function testMateriaCsvFollowsTheStageAndCourseFilter(): void
    {
        $controller = $this->controller();
        $controller->plugins['params']->query = ['dimension' => 'materia', 'course' => '999'];
        $this->assertStringNotContainsString('Course', $controller->exportAction()->getContent());
        $controller->plugins['params']->query = ['dimension' => 'materia', 'course' => 'x;1'];
        $this->assertStringContainsString('Course', $controller->exportAction()->getContent());
    }
}
