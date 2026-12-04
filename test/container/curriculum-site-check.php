<?php
// CLI only: these harnesses bootstrap Omeka and some write to the catalogue,
// so they must never run over HTTP (security review of TASK-067).
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/**
 * TASK-069 (c): the «Currículo» site warnings against the real catalogue.
 *
 * READ ONLY: it only searches the API, it writes nothing.
 *
 * It runs CurriculumSite::forApi() for a site and checks each count it
 * reports against an independent id-set comparison (every id of the
 * curriculum, the retired set and the axes, against the ids of that site), so
 * the `site_id` and `per_page` queries the configuration page relies on are
 * proven on Omeka's real adapters, not only on the host doubles.
 *
 * Usage, from the container:
 *   php /var/www/html/volume/modules/OERManager/test/container/curriculum-site-check.php <site id>
 *
 * Exits 1 if any check fails.
 */

require '/var/www/html/bootstrap.php';

use OERManager\Service\Curriculum\CurriculumSite;
use OERManager\Service\CurriculumSearch;

$siteId = (int) ($argv[1] ?? 0);
if ($siteId <= 0) {
    fwrite(STDERR, "Usage: curriculum-site-check.php <site id>\n");
    exit(2);
}

$application = Omeka\Mvc\Application::init(require '/var/www/html/application/config/application.config.php');
$services = $application->getServiceManager();
$api = $services->get('Omeka\ApiManager');
$services->get('Omeka\AuthenticationService')->getStorage()->write(
    $services->get('Omeka\EntityManager')->getRepository('Omeka\Entity\User')->findOneBy(['role' => 'global_admin'])
);

$passed = 0;
$failed = 0;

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

/** @return list<int> */
function ids(object $api, string $resource, array $query): array
{
    return array_map('intval', array_keys((array) $api->search($resource, $query, ['returnScalar' => 'id'])->getContent()));
}

$terms = $services->get(OERManager\Service\Curriculum\CurriculumTerms::class);
$settings = $services->get('Omeka\Settings');
$schemeId = $terms->schemeId();
$retiredSetId = $terms->retiredSetId();
$axesId = OERManager\Service\GovernanceSettings::parseId($settings->get(CurriculumSearch::AXIS_SETTING));
printf("Site %d; curriculum set %s; retired set %s; axes set %s\n\n", $siteId, $schemeId ?? '-', $retiredSetId ?? '-', $axesId ?? '-');

$check = CurriculumSite::forApi($api);
check('without IsolatedSites nothing is reported', [] === $check->warnings(false, $siteId, $schemeId, $retiredSetId, $axesId));
check('under isolation, no site is the only warning', [[CurriculumSite::NO_SITE, []]] === $check->warnings(true, null, $schemeId, $retiredSetId, $axesId));

$started = microtime(true);
$warnings = $check->warnings(true, $siteId, $schemeId, $retiredSetId, $axesId);
printf("  (warnings computed in %.2fs)\n", microtime(true) - $started);
$byTemplate = [];
foreach ($warnings as [$template, $args]) {
    $byTemplate[$template][] = $args;
    echo '       · ' . vsprintf($template, $args) . "\n";
}

// Independent expectation: id sets, not totals.
$siteItems = array_flip(ids($api, 'items', ['site_id' => $siteId]));
$siteSets = array_flip(ids($api, 'item_sets', ['site_id' => $siteId]));
$expected = [];
foreach ([$schemeId, $retiredSetId] as $setId) {
    if (null !== $setId && !isset($siteSets[$setId])) {
        $expected[CurriculumSite::SET_OUTSIDE][] = [$setId, $siteId];
    }
}
$groups = [
    CurriculumSite::TERMS_OUTSIDE => null === $schemeId ? null : ['item_set_id' => $schemeId],
    CurriculumSite::RETIRED_OUTSIDE => null === $retiredSetId ? null : ['item_set_id' => $retiredSetId],
    CurriculumSite::AXES_OUTSIDE => null === $axesId ? null : ['property' => [[
        'property' => CurriculumSearch::IN_TERMSET_TERM, 'type' => 'res', 'text' => (string) $axesId,
    ]]],
];
foreach ($groups as $template => $query) {
    if (null === $query) {
        continue;
    }
    $all = ids($api, 'items', $query);
    $outside = count(array_filter($all, static fn (int $id): bool => !isset($siteItems[$id])));
    echo sprintf("   %s: %d terms, %d outside\n", substr($template, 0, 30), count($all), $outside);
    if ($outside > 0) {
        $expected[$template][] = [$outside, count($all), $siteId];
    }
}

check('the warnings match the id-set comparison', $expected == $byTemplate, json_encode(['got' => $byTemplate, 'expected' => $expected]));

echo "\n$passed passed, $failed failed\n";
exit($failed > 0 ? 1 : 0);
