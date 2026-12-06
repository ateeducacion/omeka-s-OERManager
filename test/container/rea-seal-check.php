<?php
// CLI only: these harnesses bootstrap Omeka and some write to the catalogue,
// so they must never run over HTTP (security review of TASK-067).
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/**
 * TASK-085: the REA seal is derived on every save path.
 *
 * LEAVES NOTHING BEHIND: every write happens inside a database transaction
 * that is always rolled back, so the catalogue ends as it started.
 *
 * Inside the transaction, as global_admin, it creates a REA through the API
 * with an open licence, a creator and a rights holder, and then checks the
 * seal (`schema:additionalType` = «Recurso educativo abierto»):
 *   1. on create;
 *   2. gone after a governance edit to CC BY-NC, back after CC BY-SA;
 *   3. a hand-written value is replaced on the same save;
 *   4. gone after a batch `clear_property_values` of the rights holder;
 *   5. not granted by a private rights holder;
 *   6. the resync job repairs a REA whose seal was removed behind the API,
 *      and a second run changes nothing.
 *
 * Usage, from the container:
 *   php /var/www/html/volume/modules/OERManager/test/container/rea-seal-check.php
 *
 * Exits 1 if any check fails, 2 if the vocabularies are missing.
 */

require '/var/www/html/bootstrap.php';

use OERManager\Job\ResyncDerivedValues;
use OERManager\Service\Curriculum\DerivedSubjectWriter;
use OERManager\Service\GovernanceService;
use OERManager\Service\Seal\ReaSeal;
use OERManager\Service\Seal\ReaSealWriter;

$application = Omeka\Mvc\Application::init(require '/var/www/html/application/config/application.config.php');
$services = $application->getServiceManager();
$api = $services->get('Omeka\ApiManager');
$em = $services->get('Omeka\EntityManager');
$auth = $services->get('Omeka\AuthenticationService');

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

/** @return int the id of a property or resource class term, 0 when missing */
function termId($api, string $resource, string $term): int
{
    $found = $api->search($resource, ['term' => $term])->getContent();
    return $found ? (int) reset($found)->id() : 0;
}

/**
 * Clears the entity manager and re-attaches the global_admin identity:
 * clearing detaches it, and the next write would fail on its owner.
 */
function refresh($em): void
{
    global $auth, $adminId;
    $em->clear();
    $auth->getStorage()->write($em->find('Omeka\Entity\User', $adminId));
}

/** @return list<string> the seal values of the item, as text (fresh read) */
function seal($api, $em, int $id): array
{
    refresh($em);
    $item = $api->read('items', $id)->getContent();
    return array_map(
        static fn ($value): string => (string) $value->value(),
        $item->value(ReaSeal::TERM, ['all' => true, 'default' => []])
    );
}

$admin = $em->getRepository('Omeka\Entity\User')->findOneBy(['role' => 'global_admin']);
$auth->getStorage()->write($admin);
$adminId = $admin->getId();

$ids = [
    'class' => termId($api, 'resource_classes', 'lrmi:LearningResource'),
    'title' => termId($api, 'properties', 'dcterms:title'),
    'license' => termId($api, 'properties', 'dcterms:license'),
    'creator' => termId($api, 'properties', 'dcterms:creator'),
    'rightsHolder' => termId($api, 'properties', 'dcterms:rightsHolder'),
    'seal' => termId($api, 'properties', ReaSeal::TERM),
];
if (in_array(0, $ids, true)) {
    fwrite(STDERR, 'Missing vocabulary terms: ' . json_encode($ids) . "\n");
    exit(2);
}

$bySa = 'https://creativecommons.org/licenses/by-sa/4.0/';
$byNc = 'https://creativecommons.org/licenses/by-nc/4.0/';
$literal = static fn (int $property, string $text, bool $public = true): array => [
    'type' => 'literal', 'property_id' => $property, '@value' => $text, 'is_public' => $public,
];

$id = 0;
$connection = $em->getConnection();
$connection->beginTransaction();
try {
    // 1. Create.
    $id = (int) $api->create('items', [
        'o:resource_class' => ['o:id' => $ids['class']],
        'o:is_public' => true,
        'dcterms:title' => [$literal($ids['title'], 'TASK-085 check ' . bin2hex(random_bytes(4)))],
        'dcterms:license' => [['type' => 'uri', 'property_id' => $ids['license'], '@id' => $bySa, 'is_public' => true]],
        'dcterms:creator' => [$literal($ids['creator'], 'Ana Pérez')],
        'dcterms:rightsHolder' => [$literal($ids['rightsHolder'], 'Ana Pérez')],
    ])->getContent()->id();
    printf("REA %d (inside the transaction)\n\n", $id);
    check('create: the seal is derived', [ReaSeal::LABEL] === seal($api, $em, $id), json_encode(seal($api, $em, $id)));

    // 2. Governance edits of the licence.
    $governance = $services->get(GovernanceService::class);
    $governance->apply($id, ['dcterms:license' => $byNc], 'TASK-085 check');
    check('governance edit to CC BY-NC: the seal is gone', [] === seal($api, $em, $id), json_encode(seal($api, $em, $id)));
    $governance->apply($id, ['dcterms:license' => $bySa], 'TASK-085 check');
    check('governance edit back to CC BY-SA: the seal is back', [ReaSeal::LABEL] === seal($api, $em, $id));

    // 3. A hand-written value.
    $api->update('items', $id, [
        ReaSeal::TERM => [$literal($ids['seal'], 'Hecho a mano')],
    ], [], ['isPartial' => true, 'collectionAction' => 'append']);
    check('a hand-written value is replaced', [ReaSeal::LABEL] === seal($api, $em, $id), json_encode(seal($api, $em, $id)));

    // 4. Batch clear of the rights holder.
    $api->batchUpdate('items', [$id], ['clear_property_values' => [$ids['rightsHolder']]], ['continueOnError' => false]);
    check('batch clear of the rights holder: the seal is gone', [] === seal($api, $em, $id), json_encode(seal($api, $em, $id)));

    // 5. A private rights holder grants nothing.
    $api->update('items', $id, [
        'dcterms:rightsHolder' => [$literal($ids['rightsHolder'], 'Ana Pérez', false)],
    ], [], ['isPartial' => true, 'collectionAction' => 'append']);
    check('a private rights holder does not grant the seal', [] === seal($api, $em, $id));
    // Through the governance panel's write, the path curators use. A new text,
    // because governance treats the same text as unchanged (visibility is not
    // curated), and not a partial API update with collectionAction `replace`,
    // which replaces every value of the item, not only this property's.
    $governance->apply($id, ['dcterms:rightsHolder' => 'Consejería de Educación'], 'TASK-085 check');
    check('a governance edit of the rights holder grants it again', [ReaSeal::LABEL] === seal($api, $em, $id));

    // 6. The job repairs a seal removed behind the API, then changes nothing.
    refresh($em);
    $entity = $em->find(\Omeka\Entity\Item::class, $id);
    foreach ($entity->getValues()->toArray() as $value) {
        if ($ids['seal'] === $value->getProperty()->getId()) {
            $entity->getValues()->removeElement($value);
        }
    }
    $em->flush();
    check('stale REA: no seal stored', [] === seal($api, $em, $id));
    $writers = [$services->get(DerivedSubjectWriter::class), $services->get(ReaSealWriter::class)];
    $run = static fn (): array => ResyncDerivedValues::run(
        static fn (): array => [$id],
        static fn (int $one): ?object => $em->find(\Omeka\Entity\Item::class, $one),
        $writers,
        static fn (int $one): bool => ResyncDerivedValues::write($em, $writers, $one),
        static fn (): bool => false,
        static function (int $one, \Throwable $e): void {
            printf("  job error on #%d: %s\n", $one, $e->getMessage());
        }
    );
    refresh($em);
    $first = $run();
    check('job, first run: repairs it', 1 === $first['changed'] && [ReaSeal::LABEL] === seal($api, $em, $id), json_encode($first));
    refresh($em);
    $second = $run();
    check('job, second run: changes nothing', 0 === $second['changed'] && 0 === $second['failed'], json_encode($second));
} finally {
    $connection->rollBack();
}

refresh($em);
$left = $id > 0 ? $api->search('items', ['id' => $id])->getTotalResults() : 0;
check('the rollback left nothing behind', 0 === $left, (string) $left);

echo "\n$passed passed, $failed failed\n";
exit($failed > 0 ? 1 : 0);
