<?php
// CLI only: these harnesses bootstrap Omeka and some write to the catalogue,
// so they must never run over HTTP (security review of TASK-067).
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/**
 * TASK-074: the curation annotations of a published REA are private.
 *
 * LEAVES NOTHING BEHIND: every write happens inside a database transaction
 * that is always rolled back, so the catalogue ends as it started.
 *
 * Inside the transaction it runs a real governance edit (GovernanceService,
 * the same write as the panel) on a public REA, adding one `dcterms:creator`,
 * and then reads that value back three ways:
 *   - as `global_admin`: the annotation is there (contributor, modified, provenance);
 *   - as a REA user (`rea_proponente` or `rea_curador`, `view-all` through `editor`):
 *     the annotation is still readable, so the history and undo keep working;
 *   - anonymously: the value is public, but its annotation is absent, both in
 *     the representation and in the JSON-LD the public API serves.
 *
 * Usage, from the container:
 *   php /var/www/html/volume/modules/OERManager/test/container/private-annotations-check.php [item id]
 *
 * Without an id it takes the first public `lrmi:LearningResource`. Exits 1 if any check fails.
 */

require '/var/www/html/bootstrap.php';

use OERManager\Service\Governance\GovernanceFields;
use OERManager\Service\GovernanceService;

$application = Omeka\Mvc\Application::init(require '/var/www/html/application/config/application.config.php');
$services = $application->getServiceManager();
$api = $services->get('Omeka\ApiManager');
$em = $services->get('Omeka\EntityManager');
$auth = $services->get('Omeka\AuthenticationService');
$users = $em->getRepository('Omeka\Entity\User');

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

function actAs($auth, $em, $user): void
{
    $em->clear();
    if (null === $user) {
        $auth->clearIdentity();
        return;
    }
    $auth->getStorage()->write($em->find('Omeka\Entity\User', $user->getId()));
}

/** @return array{found:bool,annotation:list<string>,json:bool} the marked creator value as the current user sees it */
function readMarked($api, int $itemId, string $marker): array
{
    $item = $api->read('items', $itemId)->getContent();
    foreach ($item->value(GovernanceFields::CREATOR, ['all' => true, 'default' => []]) as $value) {
        if ($marker !== (string) $value->value()) {
            continue;
        }
        $annotation = $value->valueAnnotation();
        $terms = $annotation ? array_keys($annotation->values()) : [];
        $json = json_decode(json_encode($value), true);
        return ['found' => true, 'annotation' => $terms, 'json' => isset($json['@annotation'])];
    }
    return ['found' => false, 'annotation' => [], 'json' => false];
}

$admin = $users->findOneBy(['role' => 'global_admin']);
$reaUser = $users->findOneBy(['role' => 'rea_curador']) ?? $users->findOneBy(['role' => 'rea_proponente']);
actAs($auth, $em, $admin);

$itemId = (int) ($argv[1] ?? 0);
if ($itemId <= 0) {
    $found = $api->search('items', [
        'resource_class_term' => 'lrmi:LearningResource', 'is_public' => true, 'per_page' => 1,
    ], ['returnScalar' => 'id'])->getContent();
    $itemId = (int) (array_values($found)[0] ?? 0);
}
if ($itemId <= 0) {
    fwrite(STDERR, "No public lrmi:LearningResource to check.\n");
    exit(2);
}
$filters = $em->getFilters();
foreach (['resource_visibility', 'value_visibility'] as $filter) {
    if (!$filters->isEnabled($filter)) {
        $filters->enable($filter)->setServiceLocator($services);
    }
}
printf("Item %d; REA user %s\n\n", $itemId, $reaUser ? $reaUser->getId() . ' (' . $reaUser->getRole() . ')' : '-');

$marker = 'TASK-074 check ' . bin2hex(random_bytes(4));
$connection = $em->getConnection();
$connection->beginTransaction();
try {
    $current = [];
    foreach ($api->read('items', $itemId)->getContent()->value(GovernanceFields::CREATOR, ['all' => true, 'default' => []]) as $value) {
        $current[] = (string) $value->value();
    }
    $result = $services->get(GovernanceService::class)
        ->apply($itemId, [GovernanceFields::CREATOR => array_merge($current, [$marker])], 'TASK-074 check');
    check('the governance edit is written (inside the transaction)', (bool) ($result['updated'] ?? false), json_encode($result));

    actAs($auth, $em, $admin);
    $asAdmin = readMarked($api, $itemId, $marker);
    check(
        'global_admin reads the annotation',
        $asAdmin['found'] && [] === array_diff(['dcterms:contributor', 'dcterms:modified', 'dcterms:provenance'], $asAdmin['annotation']),
        json_encode($asAdmin)
    );

    if ($reaUser) {
        actAs($auth, $em, $reaUser);
        $asRea = readMarked($api, $itemId, $marker);
        check($reaUser->getRole() . ' still reads the annotation (history and undo)', $asRea['found'] && $asRea['annotation'] === $asAdmin['annotation'], json_encode($asRea));
    }

    actAs($auth, $em, null);
    $asAnonymous = readMarked($api, $itemId, $marker);
    check('anonymous sees the public value', $asAnonymous['found'], json_encode($asAnonymous));
    check('anonymous sees no annotation value', [] === $asAnonymous['annotation'], json_encode($asAnonymous));
    check('the public JSON-LD has no @annotation', !$asAnonymous['json'], json_encode($asAnonymous));
} finally {
    $connection->rollBack();
    actAs($auth, $em, $admin);
}

$left = readMarked($api, $itemId, $marker);
check('the rollback left nothing behind', !$left['found'], json_encode($left));

echo "\n$passed passed, $failed failed\n";
exit($failed > 0 ? 1 : 0);
