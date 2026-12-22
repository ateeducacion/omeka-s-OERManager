<?php
// CLI only: these harnesses bootstrap Omeka and some write to the catalogue,
// so they must never run over HTTP (security review of TASK-067).
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/**
 * TASK-072 container check of oer:import-lot, READ ONLY: it always runs LotImporter as a dry run, with the
 * real services (OmekaLotLookup, the module's settings, the cur: curriculum), so nothing is fetched or
 * written. omeka-s-cli in this container has no extension commands, so the command itself is not run here.
 *
 * Without a file it builds a synthetic lot from the catalogue: a real course, course subject, licence and
 * resource type, plus invented values the import must drop, media from a disallowed host and over http,
 * and an unknown key. With a file (a lote.json from memoria-rea-ate T-607) it dry-runs that lot and prints
 * the summary.
 *
 * Use, inside the container:
 *   php /var/www/html/volume/modules/OERManager/test/container/import-lot-check.php [lote.json] [--as email]
 *
 * Exits 1 if a check fails.
 */

require '/var/www/html/bootstrap.php';

use OERManager\Service\Curriculum\CurModel;
use OERManager\Service\Curriculum\CurriculumTerms;
use OERManager\Service\Import\LotFile;
use OERManager\Service\Import\LotImporter;
use OERManager\Service\Import\LotUrlPolicy;
use OERManager\Service\Import\OmekaLotLookup;

$args = array_slice($argv, 1);
$email = 'admin@example.com';
if (false !== ($i = array_search('--as', $args, true))) {
    $email = (string) ($args[$i + 1] ?? '');
    array_splice($args, $i, 2);
}
$file = $args[0] ?? null;

$application = Omeka\Mvc\Application::init(require '/var/www/html/application/config/application.config.php');
$services = $application->getServiceManager();
$entityManager = $services->get('Omeka\EntityManager');
$user = $entityManager->getRepository(\Omeka\Entity\User::class)->findOneBy(['email' => $email]);
if (null === $user || 'global_admin' !== $user->getRole()) {
    fwrite(STDERR, "A global administrator is needed to read private values: {$email}\n");
    exit(2);
}
$services->get('Omeka\AuthenticationService')->getStorage()->write($user);
$api = $services->get('Omeka\ApiManager');

$passed = 0;
$failed = 0;
function check(string $label, bool $condition, string $detail = ''): void
{
    global $passed, $failed;
    $condition ? $passed++ : $failed++;
    printf("%s %s%s\n", $condition ? 'OK  ' : 'FAIL', $label, '' === $detail ? '' : " — {$detail}");
}

/** @var OmekaLotLookup $lookup */
$lookup = $services->get(OmekaLotLookup::class);
$terms = $services->get(CurriculumTerms::class);
$before = [
    'items' => $api->search('items', ['limit' => 0])->getTotalResults(),
    'item_sets' => $api->search('item_sets', ['limit' => 0])->getTotalResults(),
    'media' => $api->search('media', ['limit' => 0])->getTotalResults(),
];

$firstIdentifier = static function (string $class) use ($api, $terms): ?string {
    $schemeId = $terms->schemeId();
    $classId = $terms->classId($class);
    if (null === $schemeId || null === $classId) {
        return null;
    }
    $query = CurModel::termsQuery($schemeId, $classId, '', 20);
    foreach ($api->search('items', $query)->getContent() as $term) {
        $value = $term->value(CurModel::IDENTIFIER);
        if (null !== $value && '' !== (string) $value->value()) {
            return (string) $value->value();
        }
    }
    return null;
};

if (null === $file) {
    $course = $firstIdentifier('cur:Curso');
    $subject = $firstIdentifier('cur:MateriaCurso');
    $licence = ($lookup->licenceUris() ?? [])[0] ?? null;
    $type = $lookup->resourceTypes()[0] ?? null;
    check('the catalogue has a course, a course subject, a licence and a resource type to test with',
        null !== $course && null !== $subject && null !== $licence && null !== $type,
        json_encode([$course, $subject, $licence, $type], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $json = json_encode([
        'format' => LotFile::FORMAT,
        'lot' => ['key' => 'import-lot-check', 'title' => 'import-lot-check (dry run)'],
        'resources' => [[
            'key' => 'check:1',
            'dcterms:title' => 'Recurso de comprobación',
            'dcterms:license' => (string) $licence,
            'lrmi:learningResourceType' => (string) $type,
            'lrmi:educationalLevel' => [(string) $course, 'curso:NO-EXISTE'],
            'schema:about' => [(string) $subject],
            'dcterms:relation' => ['eje:no-existe'],
            'media' => [
                ['url' => 'https://www3.gobiernodecanarias.org/medusa/a.pdf', 'role' => 'resource', 'kind' => 'file'],
                ['url' => 'https://www.youtube.com/watch?v=x', 'role' => 'resource', 'kind' => 'file'],
                ['url' => 'http://www3.gobiernodecanarias.org/b.pdf', 'role' => 'gallery', 'kind' => 'file'],
            ],
            'curation:status' => 'Publicado',
        ], [
            'key' => 'check:2',
            'dcterms:title' => 'Licencia sin versión',
            'dcterms:license' => 'https://creativecommons.org/licenses/by/',
        ]],
    ], JSON_UNESCAPED_UNICODE);
} else {
    $json = @file_get_contents($file);
    if (false === $json) {
        fwrite(STDERR, "Cannot read {$file}\n");
        exit(2);
    }
}

$parsed = LotFile::parse($json);
check('the lot is valid', [] === $parsed['errors'], implode(' ', $parsed['errors']));
if ([] !== $parsed['errors']) {
    exit(1);
}
$result = ($services->get(LotImporter::FACTORY))((int) $user->getId())->import($parsed, [
    'site' => 1,
    'contributor' => (string) $user->getName(),
    'policy' => new LotUrlPolicy(['.gobiernodecanarias.org', '.gobcan.es', '.canariaseducacion.es']),
    'maxBytes' => 100 * 1024 * 1024,
    'dryRun' => true,
]);

$after = [
    'items' => $api->search('items', ['limit' => 0])->getTotalResults(),
    'item_sets' => $api->search('item_sets', ['limit' => 0])->getTotalResults(),
    'media' => $api->search('media', ['limit' => 0])->getTotalResults(),
];
check('a dry run writes nothing (items, item sets, media)', $before === $after, json_encode([$before, $after]));
check('the result says dry run and has no item set yet', true === $result['dry_run'] && null === $result['item_set']);

$outcomes = array_count_values(array_column($result['resources'], 'outcome'));
printf("outcomes: %s\n", json_encode($outcomes));

if (null === $file) {
    [$one, $two] = $result['resources'];
    check('a valid record would be created', 'would_create' === $one['outcome'], (string) ($one['reason'] ?? ''));
    $dropped = array_map(static fn (array $d): string => $d['field'] . '=' . $d['value'], $one['dropped'] ?? []);
    check('the real course, subject, licence and type resolve; the invented ones are dropped',
        ['lrmi:educationalLevel=curso:NO-EXISTE', 'dcterms:relation=eje:no-existe'] === $dropped,
        implode(', ', $dropped));
    $media = array_map(static fn (array $m): string => $m['outcome'] . ':' . ($m['reason'] ?? ''), $one['media']);
    check('media: allowed host would be fetched; another host and http are refused',
        ['would_create:', 'refused:host not allowed', 'refused:not https'] === $media, implode(', ', $media));
    check('the file cannot set the workflow state: curation:status is an ignored key',
        in_array('resources[].curation:status', $result['unknown_keys'], true));
    $licenceDrop = array_column($two['dropped'] ?? [], 'field');
    check('a licence URI outside the vocabulary is dropped, not written', ['dcterms:license'] === $licenceDrop);
} else {
    $dropped = [];
    foreach ($result['resources'] as $row) {
        foreach ($row['dropped'] ?? [] as $d) {
            $dropped[$d['field'] . ' (' . $d['reason'] . ')'] = ($dropped[$d['field'] . ' (' . $d['reason'] . ')'] ?? 0) + 1;
        }
    }
    arsort($dropped);
    printf("dropped values: %s\n", json_encode($dropped, JSON_UNESCAPED_UNICODE));
    printf("ignored keys: %s\n", implode(', ', $result['unknown_keys']) ?: '—');
    check('no record fails in a dry run', !isset($outcomes['failed']), json_encode(array_values(array_filter(
        $result['resources'],
        static fn (array $r): bool => 'failed' === $r['outcome']
    )), JSON_UNESCAPED_UNICODE));
}

printf("\n%d OK, %d FAIL\n", $passed, $failed);
exit($failed > 0 ? 1 : 0);
