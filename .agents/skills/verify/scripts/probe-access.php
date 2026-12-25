<?php

/**
 * Requests EVERY action of the module's controllers as every role and as an
 * anonymous visitor, by GET and by POST without a CSRF token, and checks that:
 *  - who is not granted the action in ReaAcl::GRANTS is refused by the server;
 *  - who is granted it gets no server error;
 *  - no GET, and no POST without a token, changes the data;
 *  - the same request with a token does change it (so the check can fail).
 *
 * The actions come from the controllers, so a new one is covered with no change
 * here. It complements test/container/rea-roles-check.php, which follows the
 * workflow in depth. Usage: disposable-omeka.sh probe. Exit 1 if a check fails.
 */

if (PHP_SAPI !== 'cli' || '1' !== getenv('OER_VERIFY_DISPOSABLE')) {
    fwrite(STDERR, "Only inside the container of disposable-omeka.sh\n");
    exit(2);
}

chdir('/var/www/html');
require 'bootstrap.php';

use OERManager\Permissions\ReaAcl;

const BASE = 'http://localhost:8080';

$services = \Omeka\Mvc\Application::init(require 'application/config/application.config.php')->getServiceManager();
$api = $services->get('Omeka\ApiManager');
$em = $services->get('Omeka\EntityManager');
$connection = $services->get('Omeka\Connection');
$admin = $em->getRepository(\Omeka\Entity\User::class)->findOneBy(['role' => 'global_admin'], ['id' => 'ASC']);
$services->get('Omeka\AuthenticationService')->getStorage()->write($admin);

$checks = 0;
$failures = [];
$check = static function (string $label, bool $ok, string $detail) use (&$checks, &$failures): void {
    $checks++;
    if (!$ok) {
        $failures[] = "$label: $detail";
    }
};

// ---------------------------------------------------------------- actions
$config = require dirname(__DIR__, 4) . '/config/module.config.php';
$paths = [];
foreach ($config['router']['routes']['admin']['child_routes'] as $route) {
    $path = '/admin' . strstr($route['options']['route'], '[', true);
    $paths[$route['options']['defaults']['controller']] = $path;
}
$actions = [];
foreach ($paths as $controller => $path) {
    foreach ((new ReflectionClass($controller))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
        if ($method->class !== $controller || !str_ends_with($method->name, 'Action')) {
            continue;
        }
        $name = strtolower(preg_replace('/[A-Z]/', '-$0', substr($method->name, 0, -6)));
        $actions[] = [$controller, $name, "$path/$name"];
    }
}

// ---------------------------------------------------------------- users and data
$roles = array_keys($services->get('Omeka\Acl')->getRoleLabels());
$reaSiteId = (int) $services->get('Omeka\Settings')->get(\OERManager\Service\ReaSite::SETTING);
$site = $em->find(\Omeka\Entity\Site::class, $reaSiteId);
$suffix = bin2hex(random_bytes(3));
$jars = ['anonymous' => tempnam(sys_get_temp_dir(), 'probe')];
$users = [];
foreach ($roles as $role) {
    $user = new \Omeka\Entity\User();
    $user->setEmail("verify-$role-$suffix@example.invalid");
    $user->setName("verify $role");
    $user->setRole($role);
    $user->setIsActive(true);
    $password = bin2hex(random_bytes(12));
    $user->setPassword($password);
    $em->persist($user);
    $permission = new \Omeka\Entity\SitePermission();
    $permission->setSite($site);
    $permission->setUser($user);
    $permission->setRole('editor');
    $em->persist($permission);
    $users[$role] = [$user, $password];
    $jars[$role] = tempnam(sys_get_temp_dir(), 'probe');
}
$em->flush();

$class = $api->search('resource_classes', ['term' => 'lrmi:LearningResource'])->getContent()[0];
$titleId = $api->search('properties', ['term' => 'dcterms:title'])->getContent()[0]->id();
$rea = (int) $api->create('items', [
    'o:resource_class' => ['o:id' => $class->id()],
    'o:owner' => ['o:id' => $users[ReaAcl::PROPOSER][0]->getId()],
    'o:site' => [['o:id' => $reaSiteId]],
    'o:is_public' => false,
    'dcterms:title' => [['type' => 'literal', 'property_id' => $titleId, '@value' => "Probe $suffix"]],
])->getContent()->id();

/** One request per role at the same time. @return array<string, array{int, string}> status and body by role */
$request = static function (string $method, string $path, array $who, array $data = [], bool $ajax = true) use ($jars) {
    $multi = curl_multi_init();
    $handles = [];
    foreach ($who as $role) {
        $curl = curl_init(BASE . $path);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_COOKIEJAR => $jars[$role],
            CURLOPT_COOKIEFILE => $jars[$role],
            CURLOPT_TIMEOUT => 60,
            CURLOPT_HTTPHEADER => $ajax ? ['X-Requested-With: XMLHttpRequest'] : [],
        ]);
        if ('POST' === $method) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($data[$role] ?? $data));
        }
        curl_multi_add_handle($multi, $curl);
        $handles[$role] = $curl;
    }
    do {
        curl_multi_exec($multi, $running);
        curl_multi_select($multi, 0.2);
    } while ($running > 0);
    $answers = [];
    foreach ($handles as $role => $curl) {
        $answers[$role] = [
            (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE),
            (string) curl_multi_getcontent($curl),
            (string) curl_getinfo($curl, CURLINFO_REDIRECT_URL),
        ];
        curl_multi_remove_handle($multi, $curl);
    }
    // The cookies are written when the handles are freed.
    unset($handles, $curl);
    curl_multi_close($multi);
    return $answers;
};

$logins = [];
foreach ($request('GET', '/login', $roles, [], false) as $role => [, $page]) {
    preg_match('/name="loginform_csrf" value="([^"]+)"/', $page, $token);
    $logins[$role] = [
        'loginform_csrf' => $token[1] ?? '',
        'email' => $users[$role][0]->getEmail(),
        'password' => $users[$role][1],
        'submit' => 'Log in',
    ];
}
$request('POST', '/login', $roles, $logins, false);
foreach ($request('GET', '/admin', $roles, [], false) as $role => [$status]) {
    $check("$role logs in", 200 === $status, "GET /admin → $status");
}
if ($failures) {
    echo implode("\n", $failures), "\nThe roles cannot log in: nothing else was checked.\n";
    exit(1);
}

/** Everything a request could write, sessions aside. */
$fingerprint = static function () use ($connection): string {
    $state = [];
    $tables = ['resource', 'value', 'value_annotation', 'media', 'item_site', 'job', 'setting', 'user_setting',
        'site_setting', 'site_permission', 'user', 'api_key', 'asset', 'vocabulary', 'resource_template'];
    foreach ($tables as $table) {
        $state[$table] = md5(serialize($connection->fetchAllAssociative("SELECT * FROM $table")));
    }
    return serialize($state);
};
$changed = static function (string $before, string $after): string {
    return implode(', ', array_keys(array_diff_assoc(unserialize($after), unserialize($before))));
};

// ---------------------------------------------------------------- the matrix
$everyone = array_keys($jars);
// Some core builds answer a refusal with 500 and the exception's name, not 403:
// the core's own settings page says which, so a crash is not taken for a refusal.
// The module's own answers (a missing token among them) are JSON, never that page.
[$baseline, $page] = $request('GET', '/admin/setting', ['author'])['author'];
$named = str_contains($page, 'PermissionDenied');
$check('the core refuses the settings page to an author', 403 === $baseline || $named, "got $baseline");
$refused = static fn (int $status, string $body): bool => $baseline === $status
    && null === json_decode($body)
    && (!$named || str_contains($body, 'PermissionDenied'));
$granted = 0;
foreach ($actions as [$controller, $name, $path]) {
    foreach (['GET' => "$path?id=$rea", 'POST' => $path] as $method => $url) {
        $before = $fingerprint();
        $answers = $request($method, $url, $everyone, ['id' => $rea]);
        foreach ($answers as $role => [$status, $body, $redirect]) {
            $label = "$method $path as $role";
            if ('anonymous' === $role) {
                $check($label, 302 === $status && str_contains($redirect, '/login'), "expected the login, got $status");
            } elseif (
                'global_admin' === $role
                || in_array($name, ReaAcl::GRANTS[$controller][$role] ?? [], true)
            ) {
                $granted++;
                $check($label, $status < 500 && !$refused($status, $body), "granted, got $status");
            } else {
                $check($label, $refused($status, $body), "must be refused, got $status");
            }
        }
        $after = $fingerprint();
        $check("$method $path without a token", $before === $after, 'it changed ' . $changed($before, $after));
    }
}

// ---------------------------------------------------------------- positive control
[, $page] = $request('GET', "/admin/item/$rea", [ReaAcl::PROPOSER], [], false)[ReaAcl::PROPOSER];
preg_match('/name="csrf" value="([^"]+)"/', $page, $token);
$declaration = \OERManager\Service\Workflow\ResponsibleDeclaration::from($services->get('Omeka\Settings'))->forForm();
$before = $fingerprint();
$answer = $request('POST', '/admin/oer-manager/propose', [ReaAcl::PROPOSER], [
    'id' => $rea,
    'csrf' => $token[1] ?? '',
    'declaration' => $declaration['version'] ?? '',
])[ReaAcl::PROPOSER];
$check('control: propose WITH a token changes the data', $before !== $fingerprint(), substr($answer[1], 0, 200));

array_map('unlink', $jars);
printf(
    "%d actions x %d identities; %d granted requests\n%d checks, %d failures\n",
    count($actions),
    count($everyone),
    $granted,
    $checks,
    count($failures)
);
foreach ($failures as $failure) {
    echo "  FAIL $failure\n";
}
exit($failures ? 1 : 0);
