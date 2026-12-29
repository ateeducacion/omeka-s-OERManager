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
use OERManager\Service\Stats\StatsLayout;
use OERManager\Service\Stats\StatsReport;
use OERManager\Service\Stats\WorkflowEventReader;
use OERManager\Service\Usage\UsageCounter;
use OERManager\Service\Workflow\WorkflowEvent;
use OERManager\Service\Workflow\WorkflowStatus;
use Omeka\Api\Manager;
use Omeka\Api\Response;
use Omeka\Api\Representation\ItemRepresentation;
use Omeka\Api\Representation\ValueRepresentation;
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

        $proposal = $this->createMock(ValueRepresentation::class);
        $proposal->method('value')->willReturn(WorkflowStatus::PROPOSED);

        $items = [];
        foreach ($reas as [$id, $year]) {
            $item = $this->createMock(ItemRepresentation::class);
            $item->method('id')->willReturn($id);
            $item->method('created')->willReturn(new \DateTime("$year-05-01"));
            $item->method('value')->willReturnCallback(
                fn ($term, $options = []) => match (true) {
                    WorkflowStatus::STATUS_TERM === $term => in_array($id, $this->proposed, true) ? $proposal : null,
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
            public array $post = [];
            public function fromQuery($key, $default = null)
            {
                return $this->query[$key] ?? $default;
            }
            public function fromPost($key, $default = null)
            {
                return $this->post[$key] ?? $default;
            }
        }, 'request' => new class {
            public bool $post = true;
            public function isPost(): bool
            {
                return $this->post;
            }
        }, 'userSettings' => new class {
            public array $values = [];
            public function get($id, $default = null)
            {
                return $this->values[$id] ?? $default;
            }
            public function set($id, $value): void
            {
                $this->values[$id] = $value;
            }
        }, 'url' => new class {
            public function fromRoute($route = null, $params = []): string
            {
                return '/admin/' . $route . '/' . ($params['action'] ?? '');
            }
        }];
        return $controller;
    }

    public function testDashboardIncludesEveryBlock(): void
    {
        $view = $this->controller()->indexAction();
        $data = $view->getVariable('statsData');
        $this->assertSame(['eje', 'proyecto', 'licencia'], array_keys($data['counts']));
        $this->assertSame('CC BY', $data['counts']['licencia'][0]['label']);
        $this->assertCount(20, $data['cross']);
        $this->assertSame(['rows', 'columns', 'cells', 'resources'], array_keys($data['cross']['materia/etapa']));
        $this->assertSame([[1]], $data['cross']['materia/etapa']['cells']);
        // No curriculum item set: the term is not a known course, so it lands in «Sin etapa».
        $this->assertSame('Sin etapa', $data['stageCounts'][0]['label']);
        $this->assertSame('Course', $data['stageCounts'][0]['courses'][0]['label']);
        $this->assertSame(1, $data['completeness']['ok']);
        $this->assertTrue($view->getVariable('truncated'));
        $this->assertFalse($view->getVariable('hasUniverse'));
        $this->assertSame([['year' => 2026, 'count' => 1]], $view->getVariable('years'));

        $empty = $this->controller([])->indexAction()->getVariable('statsData');
        $this->assertSame([], $empty['stageCounts']);
        $this->assertSame([], $empty['coverage']['rows']);
    }

    /** TASK-115: every block says how many REA it is computed on. */
    public function testEveryBlockCarriesItsBase(): void
    {
        $view = $this->controller([[1, 2026], [2, 2026]], 2)->indexAction();
        $this->assertSame(
            ['etapa' => 2, 'materia' => 2, 'eje' => 2, 'proyecto' => 2, 'licencia' => 2],
            $view->getVariable('bases')
        );
        $data = $view->getVariable('statsData');
        $this->assertSame(2, $data['cross']['materia/licencia']['resources']);
        // The subject has no known course: no REA of these is on the map.
        $this->assertSame(0, $data['coverage']['resources']);
    }

    /** TASK-115: the reasons behind the completeness, on the page and in its CSV. */
    public function testCompletenessNamesItsReasons(): void
    {
        $this->issues = [['severity' => 'warning', 'code' => 'missing_license', 'field' => 'dcterms:license',
            'message' => 'x']];
        $controller = $this->controller([[1, 2026], [2, 2026]], 2);
        $this->assertSame(
            [['label' => 'Sin licencia', 'blocks' => true, 'count' => 2]],
            $controller->indexAction()->getVariable('issues')
        );
        $controller->plugins['params']->query = ['type' => 'completeness'];
        $this->assertStringContainsString('"impide publicar: Sin licencia",2', $controller->exportAction()->getContent());
    }

    /** TASK-115: a proposal without events waits too, whatever the year of the page. */
    public function testWaitingCountsEveryProposal(): void
    {
        $this->proposed = [1, 2];
        $controller = $this->controller([[1, 2025], [2, 2026], [3, 2026]], 3);
        $controller->plugins['params']->query = ['year' => '2026'];
        $this->assertSame(
            ['count' => 2, 'oldest' => null, 'undated' => 2],
            $controller->indexAction()->getVariable('service')['waiting']
        );
        $controller->plugins['params']->query = ['type' => 'service'];
        $this->assertStringContainsString('"en espera ahora",,2', $controller->exportAction()->getContent());
    }

    public function testReaWithoutLicenceHaveTheirOwnRow(): void
    {
        $this->licence = null;
        $view = $this->controller([[1, 2026], [2, 2026]], 2)->indexAction();
        $this->assertSame(
            [['label' => 'Sin licencia', 'count' => 2]],
            $view->getVariable('statsData')['counts']['licencia']
        );
        $this->assertSame(0, $view->getVariable('bases')['licencia']);
    }

    public function testATermThatCannotBeReadIsNotShownByItsNumber(): void
    {
        $this->termsFound = false;
        $data = $this->controller()->indexAction()->getVariable('statsData');
        $this->assertSame('Proyecto sin nombre', $data['counts']['proyecto'][0]['label']);
        $this->assertSame('Temática sin nombre', $data['counts']['eje'][0]['label']);
        $this->assertSame(['Materia sin nombre'], $data['cross']['materia/licencia']['rows']);
    }

    public function testYearFilterNarrowsEveryBlock(): void
    {
        $controller = $this->controller([[1, 2025], [2, 2026], [3, 2026]], 3);
        $controller->plugins['params']->query = ['year' => '2026'];
        $view = $controller->indexAction();
        $this->assertSame(2026, $view->getVariable('year'));
        $this->assertSame(2, $view->getVariable('total'));
        $this->assertFalse($view->getVariable('truncated'));
        $data = $view->getVariable('statsData');
        $this->assertSame(2, $data['completeness']['total']);
        $this->assertSame(2, $data['counts']['licencia'][0]['count']);
        $this->assertSame(2, $data['stageCounts'][0]['total']);
        // The choice list still offers every year.
        $this->assertSame(
            [['year' => 2026, 'count' => 2], ['year' => 2025, 'count' => 1]],
            $view->getVariable('years')
        );

        foreach (
            [['type' => 'completeness'], ['dimension' => 'licencia'], ['dimension' => 'etapa'],
            ['dimension' => 'materia'], ['type' => 'coverage'],
            ['dimension1' => 'licencia', 'dimension2' => 'eje']] as $query
        ) {
            $controller->plugins['params']->query = $query + ['year' => '2025'];
            $response = $controller->exportAction();
            $this->assertStringContainsString('-2025.csv', $response->headers['Content-Disposition']);
            $this->assertStringNotContainsString(',2', $response->getContent(), json_encode($query));
        }
    }

    public function testCsvExportsAndInvalidDimensions(): void
    {
        $controller = $this->controller();
        $expectedHeaders = [
            'type=completeness' => 'estado,conteo',
            'dimension=etapa' => 'Etapa,Curso,conteo',
            'dimension=materia' => 'Etapa,Curso,Materia,conteo',
            'type=coverage' => 'Etapa,Curso,Materia,conteo',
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
        $service = $controller->indexAction()->getVariable('service');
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
        $this->assertNull($controller->indexAction()->getVariable('usage'));
        $controller->plugins['params']->query = ['type' => 'usage'];
        $this->assertSame(['error' => 'unknown_dimension'], $controller->exportAction()->getVariables());

        $this->usage = [
            1 => ['open' => 2, 'download' => 1],
            2 => ['open' => 5, 'download' => 0],
            999 => ['open' => 9, 'download' => 9],
        ];
        $controller = $this->controller([[1, 2026], [2, 2026]], 2);
        $usage = $controller->indexAction()->getVariable('usage');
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

    // --- TASK-047 revision (2026-10-11): each curator's layout of «Conteo por dimensión» ---

    public function testThePageReceivesTheCuratorsLayoutAndAToken(): void
    {
        $controller = $this->controller();
        $controller->plugins['userSettings']->values[StatsLayout::SETTING] = [
            'order' => ['licencia'],
            'collapsed' => ['etapa' => ['3']],
        ];
        $view = $controller->indexAction();

        $layout = $view->getVariable('layout');
        $this->assertSame('licencia', $layout['order'][0]);
        $this->assertSame(['3'], $layout['collapsed']['etapa']);
        $this->assertSame('valid', $view->getVariable('layoutCsrf'));
        $this->assertSame('/admin/admin/oer-manager-stats/layout', $view->getVariable('layoutUrl'));
    }

    public function testSavingTheLayoutStoresOnlyTheSanitisedShape(): void
    {
        $controller = $this->controller();
        $controller->plugins['params']->post = [
            'csrf' => 'valid',
            'layout' => json_encode(['order' => ['eje', 'nope'], 'collapsed' => ['materia' => ['2', 'x']]]),
        ];
        $result = $controller->layoutAction();

        $this->assertTrue($result->getVariable('saved'));
        $stored = $controller->plugins['userSettings']->values[StatsLayout::SETTING];
        $this->assertSame('eje', $stored['order'][0]);
        $this->assertCount(6, $stored['order']);
        $this->assertSame(['2'], $stored['collapsed']['materia']);
        $this->assertSame($stored, $result->getVariable('layout'));
    }

    public function testSavingNeedsAPostAndAValidToken(): void
    {
        $controller = $this->controller();
        $controller->plugins['params']->post = ['csrf' => 'bad', 'layout' => '{}'];
        $this->assertSame('csrf', $controller->layoutAction()->getVariable('error'));
        $this->assertSame(403, $controller->getResponse()->getStatusCode());

        $controller->plugins['request']->post = false;
        $this->assertSame('method', $controller->layoutAction()->getVariable('error'));
        $this->assertSame(405, $controller->getResponse()->getStatusCode());
        $this->assertSame([], $controller->plugins['userSettings']->values);
    }
}
