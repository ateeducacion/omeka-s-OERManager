<?php
// CLI only: these harnesses bootstrap Omeka and some write to the catalogue,
// so they must never run over HTTP (security review of TASK-067).
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/**
 * TASK-052: time, SQL statements and peak memory of the statistics page and its exports. READ ONLY.
 * One action per process, so the peak memory is that action's. Meant for a disposable database filled
 * with stats-scale-fixture.sql; the user should be a curator, so the IsolatedSites joins are included.
 *
 *   php stats-scale-bench.php <userEmail> <index|coverage|completeness|licencia>
 */

require '/var/www/html/bootstrap.php';

[, $email, $action] = $argv + [1 => '', 2 => 'index'];
$services = Omeka\Mvc\Application::init(require '/var/www/html/application/config/application.config.php')
    ->getServiceManager();
$entityManager = $services->get('Omeka\EntityManager');
$user = $entityManager->getRepository(Omeka\Entity\User::class)->findOneBy(['email' => $email]);
if (null === $user) {
    fwrite(STDERR, "user not found: '$email'\n");
    exit(2);
}
$services->get('Omeka\AuthenticationService')->getStorage()->write($user);
$services->get('Omeka\Settings\User')->setTargetId($user->getId());

$connection = $entityManager->getConnection();
$statements = static fn (): int => (int) $connection->executeQuery("SHOW SESSION STATUS LIKE 'Questions'")
    ->fetchAllNumeric()[0][1];
$before = $statements();
$start = microtime(true);
$report = $services->get(OERManager\Service\Stats\StatsReport::class);
$result = match ($action) {
    'index' => $report->dashboard(null),
    'coverage', 'completeness' => $report->export(['type' => $action]),
    default => $report->export(['dimension' => $action]),
};
if (null === $result) {
    fwrite(STDERR, "unknown action: '$action'\n");
    exit(2);
}
$seconds = microtime(true) - $start;
printf(
    "%s %s: %.1f s, %d SQL, peak %d MB, %s\n",
    $user->getRole(),
    $action,
    $seconds,
    $statements() - $before,
    memory_get_peak_usage(true) >> 20,
    'index' === $action
        ? $result['total'] . ' REA, ' . (strlen(json_encode($result['statsData'])) >> 10) . ' KB of data'
        : strlen($result['csv']) . ' bytes'
);
