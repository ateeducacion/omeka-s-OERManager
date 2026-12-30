<?php

declare(strict_types=1);

namespace OERManager\Job;

use OERManager\Service\Import\LotFile;
use OERManager\Service\Import\LotImporter;
use OERManager\Service\Import\LotUrlPolicy;
use OERManager\Service\Import\PackedJson;
use Omeka\Job\AbstractJob;

/**
 * TASK-118 (ADR-0054): simulates or imports a lot from the administration, with the importer of
 * `oer:import-lot`. Launched by a global administrator (ImportController), so it runs with the same rights as
 * the command; the resources belong to the chosen curator, who proposes them.
 *
 * Arguments: `lot` (PackedJson of the file), `lot_key`, `dry_run`, `site`, `curator` (user id), `hosts`,
 * `max_mb`. It adds `counts` (outcome => resources) and `result` (PackedJson of the
 * `oermanager-lot-result/1` report); Omeka saves them with the job when it ends. The log has one line per
 * resource, so a job that is killed still says how far it got.
 *
 * It can be stopped between two resources. Run it again to go on: what is already imported is skipped.
 */
class ImportLotJob extends AbstractJob
{
    private const LOCK = "CONCAT('oermanager-import-', MD5(DATABASE()))";

    public function perform(): void
    {
        $dryRun = (bool) $this->getArg('dry_run', true);
        $connection = $dryRun ? null : $this->getServiceLocator()->get('Omeka\Connection');
        if (null !== $connection && !self::lock($connection)) {
            throw new \RuntimeException('OERManager import: another import is running. Nothing was imported.');
        }
        try {
            $result = $this->import($dryRun);
        } finally {
            if (null !== $connection) {
                self::unlock($connection);
            }
        }
        $this->job->setArgs(array_merge((array) $this->job->getArgs(), [
            'counts' => array_count_values(array_column($result['resources'], 'outcome')),
            'result' => PackedJson::pack($result),
        ]));
    }

    /** @return array<string,mixed> */
    private function import(bool $dryRun): array
    {
        $services = $this->getServiceLocator();
        $logger = $services->get('Omeka\Logger');
        $lot = PackedJson::unpack($this->getArg('lot'));
        $parsed = LotFile::parse((string) json_encode($lot));
        if ([] !== $parsed['errors']) {
            throw new \RuntimeException('OERManager import: ' . implode(' ', $parsed['errors']));
        }
        $curator = $services->get('Omeka\ApiManager')->read('users', (int) $this->getArg('curator'))->getContent();
        if (!$curator->isActive() || !in_array($curator->role(), LotImporter::OWNER_ROLES, true)) {
            throw new \RuntimeException('OERManager import: the owner is no longer an active curator.');
        }
        $factory = $services->get(LotImporter::FACTORY);
        return $factory((int) $curator->id())->import($parsed, [
            'site' => (int) $this->getArg('site'),
            'contributor' => (string) $curator->name(),
            'policy' => new LotUrlPolicy(array_map('strval', (array) $this->getArg('hosts', []))),
            'maxBytes' => (int) $this->getArg('max_mb', LotImporter::DEFAULT_MAX_MB) * 1024 * 1024,
            'dryRun' => $dryRun,
            'probe' => true,
            'shouldStop' => fn (): bool => (bool) $this->shouldStop(),
            'onRow' => static function (array $row, int $done, int $total) use ($logger): void {
                $logger->info("{$done}/{$total} {$row['key']}: {$row['outcome']}"
                    . (isset($row['item']) ? ", item {$row['item']}" : '')
                    . (isset($row['reason']) ? " ({$row['reason']})" : ''));
            },
        ]);
    }

    /**
     * One import writes at a time: two at once would each miss what the other is creating. The lock belongs to
     * the database session, so it disappears with a job that is killed. A database without this function
     * (SQLite, in development) goes on without it.
     */
    private static function lock(object $connection): bool
    {
        try {
            return '0' !== (string) $connection->fetchOne('SELECT GET_LOCK(' . self::LOCK . ', 0)');
        } catch (\Throwable $e) {
            return true;
        }
    }

    private static function unlock(object $connection): void
    {
        try {
            $connection->fetchOne('SELECT RELEASE_LOCK(' . self::LOCK . ')');
        } catch (\Throwable $e) {
            // The session ends with the job, and the lock with it.
        }
    }
}
