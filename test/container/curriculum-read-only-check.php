<?php
// CLI only: these harnesses bootstrap Omeka and some write to the catalogue,
// so they must never run over HTTP (security review of TASK-067).
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/**
 * ADR-0039: the curriculum and the axes are read only for the REA roles, even
 * with the permission on the «Currículo» site they need to find the terms
 * (IsolatedSites takes any permission on a site as the right to edit its items).
 *
 * LEAVES NOTHING BEHIND: throwaway users and every attempt to write run inside
 * a database transaction that is always rolled back.
 *
 * Usage, from the container:
 *   php /var/www/html/volume/modules/OERManager/test/container/curriculum-read-only-check.php
 *
 * Exits 1 if a check fails, 2 without a configured «Currículo» site or REA site.
 */

chdir('/var/www/html');
require 'bootstrap.php';
$services = \Omeka\Mvc\Application::init(require 'application/config/application.config.php')->getServiceManager();
$api = $services->get('Omeka\ApiManager');
$em = $services->get('Omeka\EntityManager');
$acl = $services->get('Omeka\Acl');
$settings = $services->get('Omeka\Settings');
$storage = $services->get('Omeka\AuthenticationService')->getStorage();
$connection = $services->get('Omeka\Connection');

$siteId = (int) $settings->get('oermanager_curriculum_site_id');
$reaSiteId = (int) $settings->get('oermanager_rea_site_id');
$find = static fn (string $class): int => (int) $connection->fetchOne(
    'SELECT r.id FROM resource r JOIN item_site s ON s.item_id = r.id AND s.site_id = ?
        JOIN resource_class rc ON rc.id = r.resource_class_id JOIN vocabulary v ON v.id = rc.vocabulary_id
        WHERE CONCAT(v.prefix, \':\', rc.local_name) = ? ORDER BY r.id LIMIT 1',
    [$siteId, $class]
);
$targets = ['a subject' => $find('cur:Materia'), 'a criterion' => $find('cur:CriterioEvaluacion'),
    'an axis' => $find('schema:DefinedTerm')];
$targets = array_filter($targets);
if (0 === $siteId || 0 === $reaSiteId || [] === $targets) {
    fwrite(STDERR, "Needs a REA site, and a «Currículo» site with the curriculum in it.\n");
    exit(2);
}
$property = static fn (string $term): int => (int) $api->search('properties', ['term' => $term])->getContent()[0]->id();
$literal = static fn (string $term): array => [$term => [
    ['type' => 'literal', 'property_id' => $property($term), '@value' => 'ADR-0039 check'],
]];
$curClassId = (int) $api->search('resource_classes', ['term' => 'cur:SaberBasico'])->getContent()[0]->id();

$failed = 0;
$check = static function (string $label, bool $ok, string $detail = '') use (&$failed): void {
    $failed += $ok ? 0 : 1;
    echo ($ok ? '  OK   ' : '  FAIL ') . $label . ($ok || '' === $detail ? '' : " — {$detail}") . "\n";
};
$outcome = static function (callable $write): string {
    try {
        $write();
        return 'written';
    } catch (\Throwable $e) {
        return (new \ReflectionClass($e))->getShortName();
    }
};

$connection->beginTransaction();
try {
    foreach (['rea_proponente', 'rea_curador'] as $role) {
        $user = new \Omeka\Entity\User();
        $user->setEmail(sprintf('adr39-%s@example.invalid', bin2hex(random_bytes(4))));
        $user->setName('ADR-0039 ' . $role);
        $user->setRole($role);
        $user->setIsActive(true);
        $em->persist($user);
        foreach ([$reaSiteId => 'editor', $siteId => 'viewer'] as $id => $siteRole) {
            $permission = new \Omeka\Entity\SitePermission();
            $permission->setSite($em->find(\Omeka\Entity\Site::class, $id));
            $permission->setUser($user);
            $permission->setRole($siteRole);
            $em->persist($permission);
        }
        $em->flush();
        $storage->write($user);
        foreach ($targets as $name => $id) {
            $item = $em->find(\Omeka\Entity\Item::class, $id);
            $check("{$role} reads {$name}", $acl->userIsAllowed($item, 'read'));
            $check("{$role} is not offered to edit or delete {$name}",
                !$acl->userIsAllowed($item, 'update') && !$acl->userIsAllowed($item, 'delete'));
            $result = $outcome(static fn () => $api->update('items', $id, $literal('skos:editorialNote'), [],
                ['isPartial' => true, 'collectionAction' => 'append']));
            $check("{$role} cannot change {$name}", 'PermissionDeniedException' === $result, $result);
            $result = $outcome(static fn () => $api->delete('items', $id));
            $check("{$role} cannot delete {$name}", 'PermissionDeniedException' === $result, $result);
        }
        $result = $outcome(static fn () => $api->create('items', $literal('dcterms:title') + [
            'o:resource_class' => ['o:id' => $curClassId], 'o:site' => [['o:id' => $reaSiteId]],
        ]));
        $check("{$role} cannot create a term of the curriculum", 'ValidationException' === $result, $result);
        $axesId = (int) $settings->get('oermanager_axis_termset_item_id');
        $schemeId = (int) $settings->get('oermanager_curriculum_item_set_id');
        $forged = ['an item in the «Currículo» site' => ['o:site' => [['o:id' => $siteId]]]];
        if ($schemeId) {
            $forged['an item in the curriculum item set'] = [
                'o:site' => [['o:id' => $reaSiteId]], 'o:item_set' => [['o:id' => $schemeId]],
            ];
        }
        if ($axesId) {
            $forged['an axis'] = ['o:site' => [['o:id' => $reaSiteId]], 'schema:inDefinedTermSet' => [[
                'type' => 'resource:item', 'property_id' => $property('schema:inDefinedTermSet'),
                'value_resource_id' => $axesId,
            ]]];
        }
        foreach ($forged as $name => $data) {
            // The core drops a site or an item set the user may not assign: then the item is
            // written, but not in the curriculum.
            $id = null;
            $result = $outcome(static function () use ($api, $literal, $data, &$id): void {
                $id = $api->create('items', $literal('dcterms:title') + $data)->getContent()->id();
            });
            $inside = null === $id ? 0 : (int) $connection->fetchOne(
                'SELECT (SELECT COUNT(*) FROM item_site WHERE item_id = ? AND site_id = ?)
                    + (SELECT COUNT(*) FROM item_item_set WHERE item_id = ? AND item_set_id = ?)
                    + (SELECT COUNT(*) FROM value WHERE resource_id = ? AND value_resource_id = ?)',
                [$id, $siteId, $id, $schemeId, $id, $axesId]
            );
            $check("{$role} cannot create {$name}", 'ValidationException' === $result || ($id && !$inside), $result);
        }
        $result = $outcome(static fn () => $api->create('items', $literal('dcterms:title') + [
            'o:site' => [['o:id' => $reaSiteId]],
        ]));
        $check("{$role} still creates an ordinary item in the REA site", 'written' === $result, $result);
    }
} finally {
    $connection->rollBack();
}

echo $failed ? "{$failed} FAILED\n" : "ALL OK\n";
exit($failed ? 1 : 0);
