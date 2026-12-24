<?php
// CLI only: these harnesses bootstrap Omeka and some write to the catalogue,
// so they must never run over HTTP (security review of TASK-067).
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/**
 * TASK-096: renders the advanced search with the real vocabularies and checks
 * that no filter is lost by opening the page and sending it.
 *
 * READ ONLY. Usage, inside the container:
 *   php .../OERManager/test/container/advanced-search-check.php [--html]
 * With --html it prints the form instead, to look at it in a browser.
 * Exits 1 if a check fails.
 */

chdir('/var/www/html');
require 'bootstrap.php';
$services = Omeka\Mvc\Application::init(require 'application/config/application.config.php')->getServiceManager();
$services->get('Omeka\AuthenticationService')->getStorage()->write(
    $services->get('Omeka\EntityManager')->getRepository('Omeka\Entity\User')->findOneBy([], ['id' => 'ASC'])
);
$view = $services->get('ViewRenderer');
$services->get('ViewTemplatePathStack')->addPath(dirname(__DIR__, 2) . '/view');
$search = $services->get(OERManager\Service\CurriculumSearch::class);

$courses = [];
foreach ($search->searchDimension('lrmi:educationalLevel', '', [], 200) as $course) {
    $courses[$course['parentTitle']][$course['id']] = $course['title'];
}
$axes = array_column($search->searchAxes('', 200), 'title', 'id');
$licences = [];
foreach ($services->get('OERManager\Service\Governance\VocabEntries\Licence')->entries() as $entry) {
    $licences[$entry['uri']] = $entry['label'] ?? $entry['uri'];
}
$render = static fn (array $query): string => $view->render('oer-manager/admin/index/search', [
    'query' => $query,
    'courses' => $courses,
    'axes' => $axes,
    'licences' => $licences,
    'itemSets' => $services->get(OERManager\Service\MasterViewQuery::class)->learningResourceItemSets(),
    'resourceFilterTitles' => array_intersect_key(
        ['subject' => 'Matemáticas · 1º ESO', 'project' => 'Un proyecto', 'axis' => 'Eje retirado'],
        $query
    ),
    'resourceTypeValues' => $services->get(OERManager\Service\ResourceTypeVocab::class)->values(),
    'requiredFieldsAvailable' => true,
]);
if (in_array('--html', $argv, true)) {
    echo $render([]);
    exit(0);
}

/** What a browser would send for the rendered form. */
$sent = static function (string $html): array {
    $dom = new DOMDocument();
    @$dom->loadHTML('<?xml encoding="utf-8"?>' . $html);
    $xpath = new DOMXPath($dom);
    $data = [];
    foreach ($xpath->query('//form//input[@name]') as $input) {
        if ('checkbox' !== $input->getAttribute('type')) {
            $data[$input->getAttribute('name')] = $input->getAttribute('value');
        } elseif ($input->hasAttribute('checked')) {
            $data['missing'][] = $input->getAttribute('value');
        }
    }
    foreach ($xpath->query('//form//select') as $select) {
        $data[$select->getAttribute('name')] = $xpath->evaluate('string((.//option[@selected])[last()]/@value)', $select);
    }
    return array_filter($data, static fn ($value): bool => '' !== $value && [] !== $value);
};

$failed = 0;
$check = static function (string $label, bool $ok, string $detail = '') use (&$failed): void {
    $failed += $ok ? 0 : 1;
    echo ($ok ? '  OK   ' : '  FAIL ') . $label . ($ok || '' === $detail ? '' : " — {$detail}") . "\n";
};

$check('hay cursos, ejes y licencias que elegir', [] !== $courses && [] !== $axes && [] !== $licences);
$check('sin filtros no se envía nada', [] === $sent($render([])));
$full = [
    'title' => 'a "b" <c>', 'stage' => (string) array_key_first(reset($courses) ?: []), 'subject' => '46469',
    'project' => '99', 'axis' => '999999', 'item_set_id' => '888888', 'resource_type' => 'Tipo antiguo',
    'licence' => 'CC BY-SA', 'seal' => 'no', 'visibility' => 'public', 'alignment' => 'partial',
    'status' => 'queue', 'age' => '30', 'ai_proposal' => 'none', 'integrity' => 'warning',
    'missing' => ['licence', 'required'], 'sort_by' => 'created', 'sort_order' => 'asc',
];
$back = $sent($render($full));
ksort($full);
ksort($back);
$check('todos los filtros vuelven como llegaron', $full == $back, json_encode(array_diff_assoc(
    array_map('json_encode', $full),
    array_map('json_encode', $back)
), JSON_UNESCAPED_UNICODE));
$check('«proposed=1» sigue siendo «Propuesto»', ['status' => 'proposed'] === $sent($render(['proposed' => '1'])));
$check('«Proyecto» solo aparece si ya filtra', !str_contains($render([]), 'name="project"'));

$dom = new DOMDocument();
@$dom->loadHTML('<?xml encoding="utf-8"?>' . $render($full));
$xpath = new DOMXPath($dom);
$orphans = [];
foreach ($xpath->query('//form//select | //form//input[@type="text"]') as $control) {
    if (0 === $xpath->query("//label[@for='{$control->getAttribute('id')}']")->length) {
        $orphans[] = $control->getAttribute('name');
    }
}
$check('cada control tiene su etiqueta', [] === $orphans, implode(', ', $orphans));

echo $failed ? "{$failed} FAILED\n" : "ALL OK\n";
exit($failed ? 1 : 0);
