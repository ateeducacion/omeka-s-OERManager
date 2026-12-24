<?php
// CLI only: this harness bootstraps Omeka and writes to the catalogue, so it
// must never run over HTTP.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/**
 * TASK-078 / TASK-079 container verification: every REA write path, by
 * workflow state and role (spec 2026-11-27, ADR-0026), through Omeka's real
 * API, ACL and IsolatedSites, plus the workflow endpoints of the real controller
 * (rows 34-39, R10). See docs and the Task 12 brief.
 *
 * DISPOSABLE DATA ONLY. It creates its own users, a second site, REA, plain
 * items and media (media use the `html` ingester: nothing is downloaded) and
 * deletes every one of them in `finally`, even after a failure. It never
 * modifies a pre-existing item or user. It authenticates as global_admin
 * only to build and tear down fixtures; every checked row runs as the real
 * non-administrator user of that row (AuthenticationService storage, with
 * isolation ON: limit_to_granted_sites = 1, the production default). It
 * sets `oermanager_rea_site_id` to the REA site for the run and restores it.
 * No credential is created or printed: the users have no password and are
 * never logged in over HTTP.
 *
 * Usage (inside the container):
 *   php /var/www/html/volume/modules/OERManager/test/container/rea-write-check.php [rea_site_id=1] [other_site_id=ignored]
 *
 * Exit 1 if a check fails.
 */

chdir('/var/www/html');
require 'bootstrap.php';

use OERManager\Service\MasterViewQuery;
use OERManager\Service\ReaSite;
use OERManager\Service\Workflow\WorkflowReason;
use OERManager\Service\Workflow\WorkflowService;
use Omeka\Api\Exception\PermissionDeniedException;
use Omeka\Api\Exception\ValidationException;

const TAG = '[TASK-078 prueba]';
const WHO = 'T078 harness';

$reaSiteId = (int) ($argv[1] ?? 1);

$application = \Omeka\Mvc\Application::init(require 'application/config/application.config.php');
$services = $application->getServiceManager();
$api = $services->get('Omeka\ApiManager');
// The configured declaration's version; empty when none is asked (ADR-0040).
$declaration = \OERManager\Service\Workflow\ResponsibleDeclaration::from($services->get('Omeka\Settings'))
    ->forForm()['version'] ?? '';
$em = $services->get('Omeka\EntityManager');
$settings = $services->get('Omeka\Settings');
$auth = $services->get('Omeka\AuthenticationService');
$userSettings = $services->get('Omeka\Settings\User');
$acl = $services->get('Omeka\Acl');
$conn = $services->get('Omeka\Connection');

$checks = 0;
$failures = 0;
function check(string $label, bool $ok, string $detail = ''): void
{
    global $checks, $failures;
    $checks++;
    if (!$ok) {
        $failures++;
    }
    printf("  [%s] %s%s\n", $ok ? ' OK ' : 'FAIL', $label, '' === $detail ? '' : ' - ' . $detail);
}
function section(string $title): void
{
    echo "\n== $title ==\n";
}

/**
 * Runs a write and describes what happened.
 *
 * @return array{0:string, 1:array<string,list<string>>} outcome class
 *     ('ok', 'denied', 'validation' or the class of another throwable) and the
 *     error keys of a ValidationException
 */
function attempt(callable $write): array
{
    try {
        $write();
        return ['ok', []];
    } catch (PermissionDeniedException $e) {
        return ['denied', []];
    } catch (ValidationException $e) {
        return ['validation', $e->getErrorStore()->getErrors()];
    } catch (\Throwable $e) {
        return [get_class($e) . ': ' . substr($e->getMessage(), 0, 120), []];
    }
}
function describe(array $outcome): string
{
    [$kind, $errors] = $outcome;
    return 'validation' === $kind ? 'ValidationException(' . implode(',', array_keys($errors)) . ')' : $kind;
}
function expectOk(array $o): bool
{
    return 'ok' === $o[0];
}
function expectDenied(array $o): bool
{
    return 'denied' === $o[0];
}
function expectValidation(array $o, string $key): bool
{
    return 'validation' === $o[0] && array_key_exists($key, $o[1]);
}

// ---------------------------------------------------------------- setup
section('Setup (disposable data)');
$admin = $em->getRepository(\Omeka\Entity\User::class)->findOneBy(['role' => 'global_admin', 'isActive' => true]);
$adminId = (int) $admin->getId();
$auth->getStorage()->write($admin);
$lrClass = $api->search('resource_classes', ['term' => MasterViewQuery::LEARNING_RESOURCE_CLASS_TERM])->getContent()[0];
$classId = (int) $lrClass->id();
$titleProperty = (int) $api->search('properties', ['term' => 'dcterms:title'])->getContent()[0]->id();
$descProperty = (int) $api->search('properties', ['term' => 'dcterms:description'])->getContent()[0]->id();
$resourcesBefore = (int) $conn->fetchOne('SELECT COUNT(*) FROM resource');
$itemsBefore = (int) $conn->fetchOne('SELECT COUNT(*) FROM item');
$usersBefore = (int) $conn->fetchOne('SELECT COUNT(*) FROM user');
$sitesBefore = (int) $conn->fetchOne('SELECT COUNT(*) FROM site');
printf("  before: %d resources, %d items, %d users, %d sites\n", $resourcesBefore, $itemsBefore, $usersBefore, $sitesBefore);
$previousReaSite = $settings->get(ReaSite::SETTING);
$settings->set(ReaSite::SETTING, $reaSiteId);

$suffix = bin2hex(random_bytes(3));
$created = ['users' => [], 'items' => [], 'sites' => []];
$users = [];
$workflow = $services->get(WorkflowService::class);

try {
    /** Acts as a user (null = the administrator) with a fresh entity manager. */
    $as = static function (?string $key) use ($em, $auth, &$users, $adminId): void {
        $em->clear();
        $auth->getStorage()->write($em->find(\Omeka\Entity\User::class, null === $key ? $adminId : $users[$key]['id']));
    };

    $reaSite = $em->find(\Omeka\Entity\Site::class, $reaSiteId);
    $theme = (string) $conn->fetchOne('SELECT theme FROM site WHERE id = ?', [$reaSiteId]);
    $s2 = (int) $api->create('sites', [
        'o:title' => TAG . ' S2 ' . $suffix,
        'o:slug' => 't078-' . $suffix,
        'o:theme' => $theme,
        'o:is_public' => false,
    ])->getContent()->id();
    $created['sites'][] = $s2;
    $s2Entity = $em->find(\Omeka\Entity\Site::class, $s2);

    $roster = [
        'A' => ['rea_proponente', [$reaSiteId]],
        'B' => ['rea_proponente', [$reaSiteId]],
        'C' => ['rea_curador', [$reaSiteId]],
        'E' => ['site_editor', [$reaSiteId]],
        'D' => ['editor', [$reaSiteId]],
        'F' => ['site_editor', [$s2]],
    ];
    foreach ($roster as $key => [$role, $siteIds]) {
        $user = new \Omeka\Entity\User();
        $user->setEmail(sprintf('t078-%s-%s@example.invalid', strtolower($key), $suffix));
        $user->setName(sprintf('T078 %s %s', $key, $suffix));
        $user->setRole($role);
        $user->setIsActive(true);
        $em->persist($user);
        foreach ($siteIds as $siteId) {
            $permission = new \Omeka\Entity\SitePermission();
            $permission->setSite($em->find(\Omeka\Entity\Site::class, $siteId));
            $permission->setUser($user);
            $permission->setRole('editor');
            $em->persist($permission);
        }
        $em->flush();
        $userSettings->setTargetId($user->getId());
        $userSettings->set('limit_to_granted_sites', 1);
        $users[$key] = ['id' => (int) $user->getId(), 'role' => $role];
        $created['users'][] = (int) $user->getId();
    }
    check('disposable users created (A, B proponente; C curador; E site_editor; D editor; F site_editor of S2)',
        6 === count($created['users']) && $s2 > 0);

    // ---------------------------------------------------------------- fixtures
    $title = static fn (string $t): array => [[
        'type' => 'literal', 'property_id' => $titleProperty, '@value' => TAG . ' ' . $t,
    ]];
    $html = static fn (string $t): array => [[
        'o:ingester' => 'html', 'html' => '<p>' . TAG . ' ' . $t . '</p>', 'o:is_public' => false,
    ]];
    $track = static function (int $id) use (&$created): int {
        $created['items'][] = $id;
        return $id;
    };
    /** A REA of $owner in the given state, built as the administrator then through WorkflowService as C. */
    $rea = static function (string $state, string $owner = 'A') use (
        $api, $as, $users, $title, $html, $track, $classId, $reaSiteId, $workflow
    ): int {
        $as(null);
        $id = $track((int) $api->create('items', [
            'o:resource_class' => ['o:id' => $classId],
            'o:owner' => ['o:id' => $users[$owner]['id']],
            'o:is_public' => false,
            'o:site' => [['o:id' => $reaSiteId]],
            'dcterms:title' => $title("REA $state"),
            'o:media' => $html("medio $state"),
        ])->getContent()->id());
        $steps = [
            'Borrador' => [],
            'Propuesto' => ['propose'],
            'Rechazado' => ['propose', 'reject'],
            'Publicado' => ['propose', 'publish'],
            'Descartado' => ['propose', 'discard'],
        ][$state];
        foreach ($steps as $step) {
            $as('C');
            $item = $api->read('items', $id)->getContent();
            $result = match ($step) {
                'propose' => $workflow->propose($item, WHO),
                'reject' => $workflow->reject($item, WorkflowReason::literal('motivo de prueba'), WHO),
                'discard' => $workflow->discard($item, WorkflowReason::literal('motivo de prueba'), WHO),
                'publish' => $workflow->publish($item, WHO),
            };
            if (!($result['updated'] ?? false)) {
                throw new \RuntimeException("fixture $state: $step failed " . json_encode($result));
            }
        }
        $as(null);
        return $id;
    };
    $snapshot = static function (int $id) use ($as, $api): array {
        $as(null);
        $json = json_decode(json_encode($api->read('items', $id)->getContent()), true);
        foreach (['@context', 'o:media', 'o:primary_media', 'thumbnail_display_urls', 'o:thumbnail'] as $drop) {
            unset($json[$drop]);
        }
        return $json;
    };
    /** As $key, applies $edit to the item's JSON and updates it through the API. */
    $edit = static function (string $key, int $id, callable $edit) use ($as, $api, $snapshot): array {
        $json = $snapshot($id);
        $edit($json);
        $as($key);
        return attempt(static fn () => $api->update('items', $id, $json, [], ['isPartial' => true]));
    };
    $retitle = static function (string $text) use ($titleProperty): callable {
        return static function (array &$json) use ($text, $titleProperty): void {
            $json['dcterms:title'] = [[
                'type' => 'literal', 'property_id' => $titleProperty, '@value' => TAG . ' ' . $text,
            ]];
        };
    };
    $read = static function (int $id) use ($as, $api) {
        $as(null);
        return $api->read('items', $id)->getContent();
    };
    $mediaPublic = static fn ($item): array => array_map(static fn ($m) => (bool) $m->isPublic(), $item->media());
    $titleOf = static fn (int $id): string => (string) $read($id)->value('dcterms:title');

    $draftA = $rea('Borrador');
    $proposedA = $rea('Propuesto');
    $rejectedA = $rea('Rechazado');
    $publishedA = $rea('Publicado');
    $discardedA = $rea('Descartado');
    // Fuera del flujo: public, no status, made by the administrator.
    $as(null);
    $outOfFlow = $track((int) $api->create('items', [
        'o:resource_class' => ['o:id' => $classId],
        'o:owner' => ['o:id' => $users['A']['id']],
        'o:is_public' => false,
        'o:site' => [['o:id' => $reaSiteId]],
        'dcterms:title' => $title('REA fuera del flujo'),
    ])->getContent()->id());
    $api->update('items', $outOfFlow, ['o:is_public' => true], [], ['isPartial' => true]);
    $outOfFlowPublic = (bool) $read($outOfFlow)->isPublic();
    // F's learning resource in S2 and a plain item of the REA site.
    $as(null);
    $lrF = $track((int) $api->create('items', [
        'o:resource_class' => ['o:id' => $classId],
        'o:owner' => ['o:id' => $users['F']['id']],
        'o:is_public' => false,
        'o:site' => [['o:id' => $s2]],
        'dcterms:title' => $title('LR de F en S2'),
    ])->getContent()->id());
    $plain = $track((int) $api->create('items', [
        'o:owner' => ['o:id' => $users['E']['id']],
        'o:is_public' => true,
        'o:site' => [['o:id' => $reaSiteId]],
        'dcterms:title' => $title('ítem simple del sitio REA'),
    ])->getContent()->id());
    printf("  Borrador=%d Propuesto=%d Rechazado=%d Publicado=%d Descartado=%d FueraDelFlujo=%d LR(F)=%d plain=%d\n",
        $draftA, $proposedA, $rejectedA, $publishedA, $discardedA, $outOfFlow, $lrF, $plain);
    check('fixture states are as built',
        'Propuesto' === $workflow->statusOf($read($proposedA)) && 'Rechazado' === $workflow->statusOf($read($rejectedA))
        && 'Publicado' === $workflow->statusOf($read($publishedA)) && $read($publishedA)->isPublic()
        && 'Descartado' === $workflow->statusOf($read($discardedA)) && null === $workflow->statusOf($read($draftA))
        && $outOfFlowPublic && !$read($lrF)->isPublic() && $read($plain)->isPublic());

    // ---------------------------------------------------------------- rows
    section('Rows (each as the real user of the row)');
    $row = static function (int $n, string $label, bool $ok, string $expected, string $actual): void {
        check(sprintf('%02d %s', $n, $label), $ok, sprintf('expected %s; got %s', $expected, $actual));
    };

    // 1-7: proposer A on own REA
    $o = $edit('A', $draftA, $retitle('R1 editado'));
    $row(1, 'A updates own Borrador title', expectOk($o) && TAG . ' R1 editado' === $titleOf($draftA), 'ok', describe($o));
    $o = $edit('A', $proposedA, $retitle('R2 editado'));
    $row(2, 'A updates own Propuesto title', expectDenied($o) && TAG . ' REA Propuesto' === $titleOf($proposedA),
        'PermissionDenied, unchanged', describe($o));
    $as('A');
    $w = $workflow->withdraw($api->read('items', $proposedA)->getContent(), WHO);
    $item = $read($proposedA);
    $note = $item->value('curation:note');
    $annotation = $note?->valueAnnotation();
    $row(3, 'A withdraws own Propuesto', true === ($w['updated'] ?? null) && null === $workflow->statusOf($item)
        && $note && !$note->isPublic() && $annotation && '' !== (string) $annotation->value('dcterms:contributor')
        && !$item->isPublic(), 'ok; status null; note annotated', json_encode($w));
    $o = $edit('A', $rejectedA, $retitle('R4 editado'));
    $row(4, 'A updates own Rechazado', expectOk($o) && TAG . ' R4 editado' === $titleOf($rejectedA), 'ok', describe($o));
    $o = $edit('A', $publishedA, $retitle('R5 editado'));
    $row(5, 'A updates own Publicado', expectDenied($o) && TAG . ' REA Publicado' === $titleOf($publishedA),
        'PermissionDenied, unchanged', describe($o));
    $o = $edit('B', $draftA, $retitle('R6 de B'));
    $row(6, 'B updates A\'s Borrador', expectDenied($o) && TAG . ' R1 editado' === $titleOf($draftA),
        'PermissionDenied, unchanged', describe($o));
    $o = $edit('A', $draftA, static function (array &$json): void {
        $json['o:is_public'] = true;
    });
    $row(7, 'A sets o:is_public on own Borrador', expectValidation($o, 'o:is_public') && !$read($draftA)->isPublic(),
        'ValidationException(o:is_public), still private', describe($o));

    // 8-10: creates and media
    $as('A');
    $newId = 0;
    $o = attempt(static function () use ($api, $title, $html, $classId, &$newId, $track): void {
        $newId = $track((int) $api->create('items', [
            'o:resource_class' => ['o:id' => $classId],
            'o:is_public' => true,
            'dcterms:title' => $title('creado por A'),
            'o:media' => $html('medio creado por A'),
        ])->getContent()->id());
    });
    $item = $newId ? $read($newId) : null;
    $siteIds = $item ? array_map(static fn ($s) => (int) $s->id(), $item->sites()) : [];
    $mediaFlags = $item ? $mediaPublic($item) : [];
    $row(8, 'A creates a LR item with o:is_public=true, no o:site, one media',
        expectOk($o) && $item && !$item->isPublic() && in_array($reaSiteId, $siteIds, true)
        && 1 === count($mediaFlags) && [false] === $mediaFlags,
        'created private, in the REA site, media private',
        $item ? sprintf('%s; sites [%s]; media %s', describe($o), implode(',', $siteIds), json_encode($mediaFlags)) : describe($o));
    $proposedA2 = $rea('Propuesto');
    $as('A');
    $o = attempt(static fn () => $api->create('media', [
        'o:item' => ['o:id' => $proposedA2], 'o:ingester' => 'html', 'html' => '<p>' . TAG . ' medio</p>',
    ]));
    $row(9, 'A creates a standalone media on own Propuesto', expectDenied($o)
        && 1 === count($read($proposedA2)->media()), 'PermissionDenied, no media added', describe($o));
    $as('A');
    $o = attempt(static fn () => $api->create('media', [
        'o:item' => ['o:id' => $draftA], 'o:ingester' => 'html', 'html' => '<p>' . TAG . ' medio 10</p>',
        'o:is_public' => true,
    ]));
    $flags = $mediaPublic($read($draftA));
    $row(10, 'A creates a standalone media on own Borrador with o:is_public=true',
        expectOk($o) && 2 === count($flags) && [false, false] === $flags,
        'created, media private', describe($o) . '; media ' . json_encode($flags));

    // 11-13
    $o = $edit('A', $draftA, static function (array &$json): void {
        $json['o:resource_class'] = null;
        $json['o:site'] = [];
    });
    $after = $read($draftA);
    $row(11, 'A removes class and REA site of own Borrador in one update',
        expectValidation($o, 'o:resource_class') && $after->resourceClass() && 1 === count($after->sites()),
        'ValidationException(o:resource_class), class and site kept', describe($o));
    $as('A');
    $o = attempt(static fn () => $api->delete('items', $draftA));
    $gone = !$conn->fetchOne('SELECT COUNT(*) FROM item WHERE id = ?', [$draftA]);
    $row(12, 'A deletes own Borrador', expectOk($o) && $gone, 'ok, item gone', describe($o));
    $as('A');
    $o = attempt(static fn () => $api->delete('items', $rejectedA));
    $row(13, 'A deletes own Rechazado', expectDenied($o) && (bool) $conn->fetchOne('SELECT COUNT(*) FROM item WHERE id = ?', [$rejectedA]),
        'PermissionDenied, item kept', describe($o));

    // 14-20: curator C
    $o = $edit('C', $publishedA, $retitle('R14 editado'));
    $row(14, 'C updates Publicado title', expectOk($o) && TAG . ' R14 editado' === $titleOf($publishedA), 'ok', describe($o));
    $o = $edit('C', $publishedA, static function (array &$json): void {
        $json['o:is_public'] = false;
    });
    $row(15, 'C sets o:is_public=false on Publicado by hand', expectValidation($o, 'o:is_public') && $read($publishedA)->isPublic(),
        'ValidationException(o:is_public), still public', describe($o));
    $as('C');
    $w = $workflow->unpublish($api->read('items', $publishedA)->getContent(), 'motivo de prueba', WHO);
    $item = $read($publishedA);
    $row(16, 'C unpublishes Publicado', true === ($w['updated'] ?? null) && 'Propuesto' === $workflow->statusOf($item)
        && !$item->isPublic() && [false] === $mediaPublic($item),
        'Propuesto, private, media private', json_encode($w) . '; media ' . json_encode($mediaPublic($item)));
    $as('C');
    $w = $workflow->publish($api->read('items', $publishedA)->getContent(), WHO);
    $item = $read($publishedA);
    $row(17, 'C publishes Propuesto', true === ($w['updated'] ?? null) && 'Publicado' === $workflow->statusOf($item)
        && $item->isPublic() && [true] === $mediaPublic($item),
        'Publicado, public, media public', json_encode($w) . '; media ' . json_encode($mediaPublic($item)));
    $draftForDelete = $rea('Borrador');
    $as('C');
    $o = attempt(static fn () => $api->delete('items', $draftForDelete));
    $row(18, 'C deletes a Borrador', expectDenied($o) && (bool) $conn->fetchOne('SELECT COUNT(*) FROM item WHERE id = ?', [$draftForDelete]),
        'PermissionDenied, item kept', describe($o));
    $o = $edit('C', $draftForDelete, static function (array &$json) use ($users): void {
        $json['o:owner'] = ['o:id' => $users['B']['id']];
    });
    $ownerNow = (int) $conn->fetchOne('SELECT owner_id FROM resource WHERE id = ?', [$draftForDelete]);
    // Omeka core authorises 'change-owner' while hydrating, before our guard's
    // owner rule (which stays as defence in depth for a role that gains that
    // privilege): the curator is refused by the core with PermissionDenied.
    $row(19, 'C changes the owner of a REA',
        (expectDenied($o) || expectValidation($o, 'o:owner')) && $users['A']['id'] === $ownerNow,
        'refused (core PermissionDenied on change-owner, or ValidationException(o:owner)), owner kept', describe($o));
    $o = $edit('C', $plain, static function (array &$json) use ($classId): void {
        $json['o:resource_class'] = ['o:id' => $classId];
    });
    $row(20, 'C adds class LR to the public plain item', expectValidation($o, 'o:resource_class')
        && null === $read($plain)->resourceClass(), 'ValidationException(o:resource_class), no class', describe($o));

    // 21-23
    $outcomes = [];
    foreach (['E', 'D'] as $who) {
        foreach (['Borrador' => $draftForDelete, 'Publicado' => $publishedA, 'Fuera del flujo' => $outOfFlow] as $label => $id) {
            $outcomes["$who/$label"] = $edit($who, $id, $retitle('R21 de ' . $who));
        }
    }
    $allDenied = array_reduce($outcomes, static fn (bool $c, array $o) => $c && expectDenied($o), true);
    $untouched = TAG . ' REA Borrador' === $titleOf($draftForDelete) && 0 === strpos($titleOf($publishedA), TAG . ' R14')
        && TAG . ' REA fuera del flujo' === $titleOf($outOfFlow);
    $row(21, 'E and D update any REA of the fixture (Borrador, Publicado, Fuera del flujo)', $allDenied && $untouched,
        'PermissionDenied for all six, unchanged', implode(', ', array_map(static fn ($k, $o) => "$k=" . describe($o), array_keys($outcomes), $outcomes)));
    $o = $edit('E', $plain, $retitle('R22 editado'));
    $row(22, 'E updates the plain item of the REA site', expectOk($o) && TAG . ' R22 editado' === $titleOf($plain), 'ok', describe($o));
    $o = $edit('F', $lrF, static function (array &$json) use ($titleProperty): void {
        $json['dcterms:title'] = [['type' => 'literal', 'property_id' => $titleProperty, '@value' => TAG . ' R23 de F']];
        $json['o:is_public'] = true;
    });
    $itemF = $read($lrF);
    $row(23, 'F updates and sets public own LR item in S2', expectOk($o) && $itemF->isPublic()
        && TAG . ' R23 de F' === (string) $itemF->value('dcterms:title'), 'ok (not governed, G4)', describe($o));

    // 34-38 (R10): the workflow endpoints of the real controller, dispatched in
    // process as the row's user (AJAX contract), on items they must not move.
    $statusProperty = (int) $conn->fetchOne(
        "SELECT p.id FROM property p JOIN vocabulary v ON v.id = p.vocabulary_id WHERE v.prefix = 'curation' AND p.local_name = 'status'"
    );
    $storedStatus = static fn (int $id): string => json_encode($conn->fetchAllAssociative(
        'SELECT value, is_public FROM value WHERE resource_id = ? AND property_id = ? ORDER BY id',
        [$id, $statusProperty]
    ));
    $storedPublic = static fn (int $id): int => (int) $conn->fetchOne('SELECT is_public FROM resource WHERE id = ?', [$id]);
    $post = static function (string $key, string $action, array $fields) use ($services, $as): array {
        $as($key);
        $controllerClass = \OERManager\Controller\Admin\IndexController::class;
        $controller = $services->get('ControllerManager')->get($controllerClass);
        $request = new \Laminas\Http\PhpEnvironment\Request();
        $request->setMethod('POST');
        $request->getHeaders()->addHeaderLine('X-Requested-With', 'XMLHttpRequest');
        $csrf = (new \Laminas\Validator\Csrf([
            'name' => $controllerClass::CSRF_NAME, 'salt' => $controllerClass::CSRF_SALT, 'timeout' => 3600,
        ]))->getHash();
        $request->setPost(new \Laminas\Stdlib\Parameters($fields + ['csrf' => $csrf]));
        $event = new \Laminas\Mvc\MvcEvent();
        $event->setRouter($services->get('HttpRouter'));
        $event->setRouteMatch(new \Laminas\Router\RouteMatch(['controller' => $controllerClass, 'action' => $action]));
        $controller->setEvent($event);
        $response = new \Laminas\Http\Response();
        try {
            $result = $controller->dispatch($request, $response);
        } catch (\Throwable $e) {
            return ['status' => 0, 'vars' => [], 'error' => get_class($e) . ': ' . substr($e->getMessage(), 0, 160)];
        }
        $vars = $result instanceof \Laminas\View\Model\JsonModel ? $result->getVariables() : [];
        return ['status' => $response->getStatusCode(), 'vars' => (array) $vars, 'error' => null];
    };
    $answer = static fn (array $r): string => $r['error'] ?? sprintf('HTTP %d %s', $r['status'], json_encode($r['vars']));
    $governedLr = $services->get(\OERManager\Service\Workflow\ReaStateReader::class)->item($lrF)
        ->governed($services->get(ReaSite::class)->governingSiteId());
    $row(34, 'F\'s LR item in S2 is not a governed REA (the controller\'s test)', false === $governedLr,
        'not governed', var_export($governedLr, true));
    $lrStatus = $storedStatus($lrF);
    $lrPublic = $storedPublic($lrF);
    $discardTerms = $services->get(\OERManager\Service\Workflow\ReasonVocabularies::class)->terms('discard');
    foreach ([
        35 => ['discard', ['id' => $lrF, 'reason' => $discardTerms[0] ?? 'motivo de prueba']],
        36 => ['unpublish', ['id' => $lrF, 'reason' => 'motivo de prueba']],
        37 => ['propose', ['id' => $lrF, 'declaration' => $declaration]],
    ] as $n => [$action, $fields]) {
        $r = $post('C', $action, $fields);
        $row($n, "C posts «{$action}» on F's LR item in S2", null === $r['error']
            && 'not_found' === ($r['vars']['error'] ?? null) && false === ($r['vars']['updated'] ?? null)
            && '[]' === $storedStatus($lrF) && $lrStatus === $storedStatus($lrF) && $lrPublic === $storedPublic($lrF),
            "not_found; no status; visibility unchanged ($lrPublic)",
            $answer($r) . '; status ' . $storedStatus($lrF) . '; public ' . $storedPublic($lrF));
    }
    $draftOfA = $rea('Borrador');
    $r = $post('B', 'propose', ['id' => $draftOfA,
        'declaration' => $declaration]);
    $row(38, 'B posts «propose» on A\'s Borrador', null === $r['error'] && 403 === $r['status']
        && 'not_owner' === ($r['vars']['error'] ?? null) && '[]' === $storedStatus($draftOfA) && 0 === $storedPublic($draftOfA),
        'HTTP 403 not_owner; no status; still private', $answer($r) . '; status ' . $storedStatus($draftOfA));
    $r = $post('A', 'propose', ['id' => $draftOfA,
        'declaration' => $declaration]);
    $row(39, 'A posts «propose» on own Borrador (control)', null === $r['error'] && true === ($r['vars']['updated'] ?? null)
        && 'Propuesto' === $workflow->statusOf($read($draftOfA)), 'updated, Propuesto', $answer($r));

    // 24: batch update with continueOnError
    $draftBatch = $rea('Borrador');
    $as('E');
    $o = attempt(static fn () => $api->batchUpdate('items', [$plain, $draftBatch], [
        'dcterms:description' => [['type' => 'literal', 'property_id' => $descProperty, '@value' => TAG . ' lote']],
    ], ['continueOnError' => true, 'collectionAction' => 'append']));
    $plainDesc = (string) $read($plain)->value('dcterms:description');
    $reaDesc = $read($draftBatch)->value('dcterms:description');
    $row(24, 'E batchUpdate with continueOnError over [plain item, a REA]',
        expectOk($o) && TAG . ' lote' === $plainDesc && null === $reaDesc,
        'plain item updated, REA unchanged', describe($o) . '; plain "' . $plainDesc . '", REA ' . ($reaDesc ? 'changed' : 'unchanged'));

    // 29-33: the status guard on a REA the proposer IS allowed to write (layer 1 lets
    // these through, so only StatusGuard / ReaWriteGuard stand in the way).
    $rejectedStatus = $storedStatus($rejectedA);
    $o = $edit('A', $rejectedA, static function (array &$json): void {
        $json['curation:status'][0]['@value'] = 'Publicado';
    });
    $row(29, 'A writes status «Publicado» by hand on own Rechazado', expectValidation($o, 'curation:status')
        && $rejectedStatus === $storedStatus($rejectedA), 'ValidationException(curation:status), status unchanged', describe($o));
    $o = $edit('A', $rejectedA, static function (array &$json): void {
        $json['curation:status'][0]['is_public'] = true;
    });
    $row(30, 'A makes the status value public on own Rechazado', expectValidation($o, 'curation:status')
        && $rejectedStatus === $storedStatus($rejectedA), 'ValidationException(curation:status), unchanged', describe($o));
    $o = $edit('A', $rejectedA, static function (array &$json): void {
        $json['curation:status'][] = $json['curation:status'][0];
    });
    $row(31, 'A adds a second status value on own Rechazado', expectValidation($o, 'curation:status')
        && $rejectedStatus === $storedStatus($rejectedA), 'ValidationException(curation:status), unchanged', describe($o));
    $o = $edit('A', $rejectedA, static function (array &$json): void {
        $json['curation:status'][0]['@value'] = 'Publicado';
        $json['o:is_public'] = true;
    });
    $row(32, 'A sets o:is_public together with a status change on own Rechazado', !expectOk($o)
        && $rejectedStatus === $storedStatus($rejectedA) && 0 === $storedPublic($rejectedA),
        'refused, status unchanged, item still private', describe($o));
    $draftStatus = $rea('Borrador');
    $o = $edit('A', $draftStatus, static function (array &$json) use ($statusProperty): void {
        $json['curation:status'] = [['type' => 'literal', 'property_id' => $statusProperty, '@value' => 'Publicado']];
        $json['o:is_public'] = true;
    });
    $row(33, 'A writes status «Publicado» and o:is_public on own Borrador', !expectOk($o)
        && '[]' === $storedStatus($draftStatus) && 0 === $storedPublic($draftStatus),
        'refused, no status, item still private', describe($o));

    // 25-26: ACL layer 1
    $ownProposed = $rea('Propuesto');
    $ownDraft = $rea('Borrador');
    $as('A');
    $allowedProposed = $acl->userIsAllowed($em->find(\Omeka\Entity\Item::class, $ownProposed), 'update');
    $allowedDraft = $acl->userIsAllowed($em->find(\Omeka\Entity\Item::class, $ownDraft), 'update');
    $row(25, 'A: userIsAllowed(own Propuesto, update)', false === $allowedProposed, 'false (layer 1)', var_export($allowedProposed, true));
    $row(26, 'A: userIsAllowed(own Borrador, update)', true === $allowedDraft, 'true', var_export($allowedDraft, true));

    // 27-28: oermanager_governed search
    $search = static function (string $key) use ($as, $api, $classId): array {
        $as('admin' === $key ? null : $key);
        $query = ['resource_class_id' => $classId, 'oermanager_governed' => 1, 'return_scalar' => 'id', 'limit' => 500,
            'property' => [['property' => 'dcterms:title', 'type' => 'in', 'text' => TAG]]];
        try {
            return [array_map('intval', $api->search('items', $query)->getContent()), null];
        } catch (\Throwable $e) {
            return [[], get_class($e) . ': ' . substr($e->getMessage(), 0, 160)];
        }
    };
    [$idsC, $errC] = $search('C');
    $fixtureReaIds = [$ownDraft, $ownProposed, $publishedA, $discardedA, $outOfFlow];
    $row(27, 'C searches items with resource_class_id and oermanager_governed=1',
        null === $errC && [] === array_diff($fixtureReaIds, $idsC) && !in_array($lrF, $idsC, true),
        'contains the fixture REA, not F\'s LR item',
        $errC ?? sprintf('%d ids; fixture REA %s; F\'s LR %s', count($idsC),
            [] === array_diff($fixtureReaIds, $idsC) ? 'present' : 'missing', in_array($lrF, $idsC, true) ? 'present' : 'absent'));
    [$idsAdmin, $errAdmin] = $search('admin');
    $row(28, 'the same search raises no Doctrine error (as C and as admin)', null === $errC && null === $errAdmin
        && !in_array($lrF, $idsAdmin, true) && !in_array($plain, $idsAdmin, true),
        'no exception; admin result also excludes the LR of S2 and the plain item',
        ($errC ?? 'C ok') . ' / ' . ($errAdmin ?? sprintf('admin ok, %d ids', count($idsAdmin))));
} catch (\Throwable $e) {
    check('harness ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' @' . $e->getLine());
} finally {
    // ------------------------------------------------------------ cleanup
    section('Cleanup');
    $em->clear();
    $auth->getStorage()->write($em->find(\Omeka\Entity\User::class, $adminId));
    $deleted = ['items' => 0, 'sites' => 0, 'users' => 0];
    foreach (array_reverse($created['items']) as $id) {
        try {
            if ($conn->fetchOne('SELECT COUNT(*) FROM item WHERE id = ?', [$id])) {
                $api->delete('items', $id);
                $deleted['items']++;
            }
        } catch (\Throwable $e) {
            echo '  cleanup: item ' . $id . ' ' . get_class($e) . ': ' . $e->getMessage() . "\n";
        }
        $em->clear();
        $auth->getStorage()->write($em->find(\Omeka\Entity\User::class, $adminId));
    }
    foreach ($created['sites'] as $id) {
        try {
            $api->delete('sites', $id);
            $deleted['sites']++;
        } catch (\Throwable $e) {
            echo '  cleanup: site ' . $id . ' ' . get_class($e) . ': ' . $e->getMessage() . "\n";
        }
    }
    $em->clear();
    foreach ($created['users'] as $userId) {
        if ($user = $em->find(\Omeka\Entity\User::class, $userId)) {
            $em->remove($user);
            $deleted['users']++;
        }
    }
    $em->flush();
    $settings->set(ReaSite::SETTING, $previousReaSite);
    printf("  fixture ids deleted: %d (items %d of %d created, sites %d of %d, users %d of %d)\n",
        array_sum($deleted), $deleted['items'], count($created['items']), $deleted['sites'], count($created['sites']),
        $deleted['users'], count($created['users']));
    $leftValues = (int) $conn->fetchOne('SELECT COUNT(*) FROM value WHERE value LIKE ?', [TAG . '%']);
    $leftUsers = (int) $conn->fetchOne("SELECT COUNT(*) FROM user WHERE email LIKE 't078-%@example.invalid'");
    $leftSites = (int) $conn->fetchOne("SELECT COUNT(*) FROM site WHERE slug LIKE 't078-%'");
    $leftPermissions = (int) $conn->fetchOne('SELECT COUNT(*) FROM site_permission WHERE user_id NOT IN (SELECT id FROM user)');
    check('no test item or value left', 0 === $leftValues);
    check('no test user or site left', 0 === $leftUsers && 0 === $leftSites && 0 === $leftPermissions);
    check('REA site setting restored', $previousReaSite === $settings->get(ReaSite::SETTING));
    $resourcesAfter = (int) $conn->fetchOne('SELECT COUNT(*) FROM resource');
    $itemsAfter = (int) $conn->fetchOne('SELECT COUNT(*) FROM item');
    $usersAfter = (int) $conn->fetchOne('SELECT COUNT(*) FROM user');
    $sitesAfter = (int) $conn->fetchOne('SELECT COUNT(*) FROM site');
    check(sprintf('catalogue unchanged: resources %d -> %d, items %d -> %d, users %d -> %d, sites %d -> %d',
        $resourcesBefore, $resourcesAfter, $itemsBefore, $itemsAfter, $usersBefore, $usersAfter, $sitesBefore, $sitesAfter),
        $resourcesBefore === $resourcesAfter && $itemsBefore === $itemsAfter && $usersBefore === $usersAfter
        && $sitesBefore === $sitesAfter);
}

printf("\n%d checks, %d failures\n", $checks, $failures);
exit($failures ? 1 : 0);
