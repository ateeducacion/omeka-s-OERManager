<?php
// CLI only: these harnesses bootstrap Omeka and some write to the catalogue,
// so they must never run over HTTP (security review of TASK-067).
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/**
 * Arnés de verificación de TASK-006 (estadísticas). CatalogSnapshot y
 * DimensionFacts dependen del core (Omeka\Api\Manager / ItemRepresentation):
 * no se pueden instanciar en un test de host (ver «Limitación conocida del
 * arnés», project-memory.md). Los agregadores puros (DimensionCounter,
 * DimensionCrosser, CompletenessAggregator, CsvExport) ya tienen TDD real en
 * host — este arnés cubre solo la extracción real desde el catálogo.
 *
 * SOLO LECTURA por defecto: ninguna llamada aquí escribe en el catálogo.
 *
 * TASK-064 slice 5: the outline is the `cur:` curriculum (stages INF, PRI,
 * ESO, BAC by skos:notation; courses by skos:notation; subjects by cur:curso).
 * The REA-dependent checks need REA aligned to `cur:`; when the catalogue has
 * none they are SKIPped, and with --write the harness creates two disposable
 * private REA aligned to 1º ESO / Matemáticas and 2º ESO / Matemáticas (via
 * RecatalogService) and deletes them at exit, also on failure
 * (test/container/cur-fixture.php). Nothing else is written.
 *
 * Uso, desde el contenedor:
 *   php /var/www/html/modules/OERManager/test/container/stats-check.php [<userEmail> [--write]]
 * Without an email it authenticates as the first user.
 */

require '/var/www/html/bootstrap.php';
require __DIR__ . '/cur-fixture.php';

use OERManager\Controller\Admin\StatsController;
use OERManager\Service\Stats\CatalogSnapshot;
use OERManager\Service\Stats\CompletenessAggregator;
use OERManager\Service\Stats\DimensionCounter;
use OERManager\Service\Stats\DimensionCrosser;
use OERManager\Service\Stats\DimensionFacts;
use OERManager\Service\IntegrityChecker;

$application = Omeka\Mvc\Application::init(require '/var/www/html/application/config/application.config.php');
$services = $application->getServiceManager();

$email = (string) ($argv[1] ?? '');
$write = ($argv[2] ?? '') === '--write';
if ('' === $email) {
    $first = $services->get('Omeka\EntityManager')->getRepository(\Omeka\Entity\User::class)
        ->findOneBy([], ['id' => 'ASC']);
    $email = $first ? $first->getEmail() : '';
}
$user = curAuthenticate($services, $email);
$disposable = [];
$marker = curMarker('stats-check');
if ($write) {
    // Deleted at exit, whatever happens below (exit, fatal error).
    register_shutdown_function(static function () use ($services, &$disposable, $marker): void {
        $left = curDeleteAll($services, $disposable, $marker);
        echo "\n  " . (0 === $left ? 'OK  ' : 'FAIL') . " disposable REA deleted ($left left)\n";
        if ($left > 0) {
            exit(1);
        }
    });
    $fixture = curFixture($services);
    curCreateRea($services, $marker, [
        'lrmi:educationalLevel' => [$fixture['S01']],
        'schema:about' => [$fixture['SMAT01']],
        'lrmi:teaches' => [$fixture['saber']],
        'lrmi:assesses' => [$fixture['criterio']],
    ], $user->getName(), $disposable);
    curCreateRea($services, $marker, [
        'lrmi:educationalLevel' => [$fixture['S02']],
        'schema:about' => [$fixture['SMAT02']],
    ], $user->getName(), $disposable);
    echo 'disposable REA: #' . implode(', #', $disposable) . "\n";
    curClear($services, $email);
}

/** @var CatalogSnapshot $snapshot */
$snapshot = $services->get(CatalogSnapshot::class);
$facts = $services->get(DimensionFacts::class);
$counter = $services->get(DimensionCounter::class);
$crosser = $services->get(DimensionCrosser::class);
$completeness = $services->get(CompletenessAggregator::class);
/** @var IntegrityChecker $integrityChecker */
$integrityChecker = $services->get(IntegrityChecker::class);

$passed = 0;
$failed = 0;
$skipped = 0;

/** The real controller, with the router its url() plugin needs outside the MVC. */
function statsController($services): StatsController
{
    $controller = $services->get('ControllerManager')->get(StatsController::class);
    $event = new \Laminas\Mvc\MvcEvent();
    $event->setRouter($services->get('Router'));
    $controller->setEvent($event);
    return $controller;
}

function skip(string $label, string $reason): void
{
    global $skipped;
    $skipped++;
    echo "  SKIP $label — $reason\n";
}

function check(string $label, bool $condition, string $detail = ''): void
{
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo "  OK   $label\n";
        return;
    }
    $failed++;
    echo "  FAIL $label" . ('' !== $detail ? " — $detail" : '') . "\n";
}

$data = $snapshot->fetch();
check('fetch() trae al menos 1 item', count($data['items']) > 0, 'catálogo vacío');
check('fetch() no está truncado con el catálogo real', false === $data['truncated']);

$extracted = $facts->extract($data['items']);
check('extract() devuelve una fila por item', count($extracted) === count($data['items']));

$materiaCounts = $counter->count($extracted, 'materia');
$cross = $crosser->cross($extracted, 'materia', 'etapa');
$aligned = array_sum($materiaCounts) > 0;
if ($aligned) {
    check('DimensionCounter da conteos para materia', true);
    check('DimensionCrosser da al menos una combinación materia×etapa', count($cross) > 0);
} else {
    skip('DimensionCounter / DimensionCrosser con materia', 'ningún REA enlaza una materia (usa --write)');
}

$statuses = [];
foreach ($data['items'] as $item) {
    $statuses[] = $integrityChecker->check($item, false)->getStatus();
}
$result = $completeness->aggregate($statuses);
check(
    'CompletenessAggregator: ok+warning+error = total',
    $result['ok'] + $result['warning'] + $result['error'] === $result['total']
);
echo "  INFO completitud: {$result['okPercent']}% ok ({$result['ok']}/{$result['total']})\n";

$distinctIds = $facts->distinctResourceIds($extracted);
check('distinctResourceIds() no repite ids', count($distinctIds) === count(array_unique($distinctIds)));

// StatsController (finding #4 de la revisión final de TASK-006): hasta ahora
// nada resolvía el controlador real, así que la factory de 8 argumentos en
// module.config.php, resolveTitles(), relabelCounts()/relabelCrossTable()/
// transpose() y el cableado de ruta/ACL no tenían verificación automatizada.
foreach (['resumen', 'cobertura', 'calidad', 'revision', 'explorar'] as $tab) {
    $controller = statsController($services);
    $controller->getRequest()->getQuery()->fromArray(['tab' => $tab]);
    check("indexAction() resuelve la pestaña $tab", $tab === $controller->indexAction()->getVariable('tab'));
}

// TASK-116: the list a figure opens brings as many REA as the figure says.
$report = $services->get(OERManager\Service\Stats\StatsReport::class);
$listed = static function (array $filter) use ($services): int {
    $api = $services->get('Omeka\ApiManager');
    $params = (new OERManager\Service\MasterViewQuery($api))->buildSearchParams($filter);
    return $api->search('items', ['limit' => 0] + $params)->getTotalResults();
};
$quality = $report->dashboard('calidad', null);
$byTab = $report->dashboard('cobertura', null);
$linked = array_filter(
    [...$quality['issues'], ...$quality['counts']['licencia'], ...$byTab['counts']['eje'],
        ...$byTab['counts']['proyecto'], ...array_merge(...array_column($byTab['stageCounts'], 'courses'))],
    static fn (array $row): bool => null !== $row['filter']
);
$wrong = array_filter($linked, static fn (array $row): bool => $listed($row['filter']) !== $row['count']);
check(
    count($linked) . ' cifras enlazan con un listado que trae los mismos REA',
    [] === $wrong,
    json_encode(array_values($wrong), JSON_UNESCAPED_UNICODE)
);

// ---------------------------------------------------------------------------
// TASK-047 (RF-019): decision dashboard. Same read-only rule: only searches.
// ---------------------------------------------------------------------------
echo "\nTASK-047\n";

use OERManager\Service\Stats\CoverageMatrix;
use OERManager\Service\Stats\CurriculumOutline;
use OERManager\Service\Stats\StageCounts;
use OERManager\Service\Stats\SubjectCounts;
use OERManager\Service\Stats\YearFilter;
use OERManager\Service\Governance\SubjectTint;

check('cada fila de hechos trae el año de o:created', [] === array_filter(
    $extracted,
    static fn (array $row): bool => !is_int($row['year'] ?? null)
));

$idsOf = static function (string $dimension) use ($extracted): array {
    $ids = [];
    foreach ($extracted as $row) {
        foreach ((array) $row[$dimension] as $id) {
            $ids[(int) $id] = true;
        }
    }
    return array_keys($ids);
};
/** @var CurriculumOutline $outline */
$outline = $services->get(CurriculumOutline::class);
$map = $outline->load($idsOf('etapa'), $idsOf('materia'), [...$idsOf('eje'), ...$idsOf('proyecto')]);
check('el mapa curricular tiene universo de asignaturas', $map->hasUniverse());

$stageLabels = array_map(static fn (int $id): string => $map->label($id), $map->orderedStageIds());
check(
    'etapas en orden pedagógico (skos:notation INF, PRI, ESO, BAC)',
    ['Educación Infantil', 'Educación Primaria', 'Educación Secundaria Obligatoria', 'Bachillerato'] === $stageLabels,
    implode(' | ', $stageLabels)
);
check('el esquema tiene los 18 cursos y las 232 materias de curso de 1.1.2', 18 <= count($map->orderedCourseIds())
    && 232 <= count($map->subjects()), count($map->orderedCourseIds()) . ' / ' . count($map->subjects()));
$courseLabels = array_map(static fn (int $id): string => $map->label($id), $map->orderedCourseIds());
echo '  INFO orden de cursos: ' . implode(' | ', $courseLabels) . "\n";
$esoCourses = array_values(array_filter($courseLabels, static fn (string $l): bool => str_ends_with($l, 'ESO')));
check('cursos de ESO por skos:notation', ['1º ESO', '2º ESO', '3º ESO', '4º ESO'] === $esoCourses, implode(' | ', $esoCourses));
$firstCourses = array_slice($courseLabels, 0, 7);
check(
    'los cursos empiezan por Infantil (I01…I06) y siguen con 1º Primaria',
    '1º Infantil de 0 años' === $firstCourses[0] && '1º Primaria' === ($firstCourses[6] ?? ''),
    implode(' | ', $firstCourses)
);
check(
    'cada curso tiene etapa conocida',
    [] === array_filter($map->orderedCourseIds(), static fn (int $id): bool => null === $map->stageOfCourse($id))
);

$names = [];
foreach ($map->subjects() as $id => $subject) {
    $names[SubjectTint::normalise($subject['label'])][] = $id;
}
$homonyms = array_filter($names, static fn (array $ids): bool => count($ids) > 1);
echo '  INFO asignaturas: ' . count($map->subjects()) . ' items, ' . count($names) . ' nombres, '
    . count($homonyms) . " nombres repetidos\n";
$sample = reset($homonyms) ?: [];
$qualified = array_unique(array_map(static fn (int $id): string => $map->qualifiedSubjectLabel($id), $sample));
check('una materia homónima se distingue por su curso', count($sample) > 1 && count($qualified) === count($sample));

$stageGroups = (new StageCounts())->build($extracted, $map, 'Sin etapa');
$withStage = array_values(array_filter($stageGroups, static fn (array $g): bool => null !== $g['stageId']));
check('Etapa y curso agrupa por etapa en orden curricular', array_column($withStage, 'label') === $stageLabels);

$subjectCounts = new SubjectCounts();
$subjectGroups = $subjectCounts->build($extracted, $map, 'Sin curso');
$linksWithCourse = 0;
foreach ($extracted as $row) {
    foreach (array_unique($row['materia']) as $id) {
        $linksWithCourse += null !== $map->courseOfSubject((int) $id) ? 1 : 0;
    }
}
$listed = 0;
foreach ($subjectGroups as $group) {
    foreach ($group['courses'] as $course) {
        if (null !== $course['courseId']) {
            $listed += array_sum(array_column($course['subjects'], 'count'));
        }
    }
}
check('Materia: toda materia con curso aparece bajo su curso', $linksWithCourse === $listed, "$linksWithCourse vs $listed");

$coverage = (new CoverageMatrix())->build($extracted, $map, 'Sin etapa');
// TASK-116: public and not public REA are counted apart; here, together.
$cells = array_map(
    static fn (?array $cell): ?int => null === $cell ? null : $cell['count'] + $cell['pending'],
    array_merge(...array_column($coverage['rows'], 'cells'))
);
check('el mapa de calor tiene una fila por nombre de materia', count($coverage['rows']) === count($names));
check('el mapa distingue n/a (null) de hueco (0)', in_array(null, $cells, true) && in_array(0, $cells, true));
check('el mapa cuenta todos los enlaces con curso', array_sum(array_map('intval', $cells)) === $linksWithCourse);
echo '  INFO mapa: ' . count($coverage['rows']) . ' x ' . count($coverage['columns']) . ', con ' . $coverage['resources'] . ' REA'
    . ', huecos ' . count(array_filter($cells, static fn ($c): bool => 0 === $c))
    . ', sin curso ' . $coverage['unplaced'] . "\n";

$yearFilter = new YearFilter();
$years = $yearFilter->years($extracted);
check('la suma de REA por año es el total', array_sum($years) === count($extracted));
$someYear = array_key_first($years);
check('aplicar el año deja exactamente sus REA', count($yearFilter->apply($extracted, $someYear)) === $years[$someYear]);
echo '  INFO años: ' . json_encode($years) . "\n";

$export = static function (array $query) use ($services): string {
    $controller = statsController($services);
    $controller->getRequest()->getQuery()->fromArray($query);
    return (string) $controller->exportAction()->getContent();
};
$csvRows = static function (string $csv): array {
    $lines = array_values(array_filter(explode("\n", trim($csv))));
    array_shift($lines);
    $rows = array_map(static fn (string $line): array => str_getcsv($line, ',', '"', ''), $lines);
    // The last rows say when and on what the file was computed.
    return array_values(array_filter($rows, static fn (array $row): bool => '# NOTA' !== $row[0]));
};
$esoId = $map->orderedStageIds()[2];
$esoLabel = $map->label($esoId);
$esoRows = $csvRows($export(['dimension' => 'materia', 'stage' => (string) $esoId]));
if (!$aligned) {
    skip('CSV de Materia filtrado por ESO solo trae ESO', 'ningún REA enlaza una materia (usa --write)');
} else {
    check(
        'CSV de Materia filtrado por ESO solo trae ESO',
        [] !== $esoRows && [] === array_filter($esoRows, static fn (array $r): bool => $esoLabel !== $r[0]),
        count($esoRows) . ' filas: ' . json_encode($esoRows, JSON_UNESCAPED_UNICODE)
    );
}
if ($write) {
    $expected = [[$esoLabel, '1º ESO', 'Matemáticas', '1'], [$esoLabel, '2º ESO', 'Matemáticas', '1']];
    check(
        'los REA desechables salen bajo su curso, con la materia sin el sufijo del curso',
        $expected === array_values(array_filter($esoRows, static fn (array $r): bool => in_array($r, $expected, true))),
        json_encode($esoRows, JSON_UNESCAPED_UNICODE)
    );
}
$coverageRows = $csvRows($export(['type' => 'coverage']));
check(
    'CSV de cobertura = celdas existentes del mapa',
    count($coverageRows) === count(array_filter($cells, static fn ($c): bool => null !== $c))
);
$futureRows = $csvRows($export(['dimension' => 'licencia', 'year' => '2099']));
check('CSV con un año sin REA sale vacío', [] === $futureRows);

$controller = statsController($services);
$controller->getRequest()->getQuery()->fromArray(['tab' => 'calidad', 'year' => (string) $someYear]);
$view = $controller->indexAction();
check('indexAction() con año: total = REA de ese año', $view->getVariable('total') === $years[$someYear]);
check('indexAction() con año: completitud sobre esos REA', $view->getVariable('completeness')['total'] === $years[$someYear]);

echo "\n$passed OK, $failed FAIL, $skipped SKIP\n";
exit($failed > 0 ? 1 : 0);
