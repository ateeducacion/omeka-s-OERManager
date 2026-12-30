<?php

declare(strict_types=1);

namespace OERManager\Job;

use OERManager\Service\Import\ImportLock;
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
    public function perform(): void
    {
        $dryRun = (bool) $this->getArg('dry_run', true);
        $result = $dryRun ? $this->import(true) : ImportLock::during(
            $this->getServiceLocator()->get('Omeka\Connection'),
            fn (): array => $this->import(false)
        );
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
}
