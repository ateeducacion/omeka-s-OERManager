<?php

declare(strict_types=1);

namespace OERManager\Job;

use Laminas\ServiceManager\ServiceLocatorInterface;
use OERManager\Service\Curriculum\DerivedSubjectWriter;
use OERManager\Service\DerivedValueWriter;
use OERManager\Service\MasterViewQuery;
use OERManager\Service\Seal\ReaSealWriter;
use Omeka\Job\AbstractJob;

/**
 * Recomputes every derived value of every REA and writes only the REA that
 * differ, so a second run changes nothing: the stage subject (TASK-076) and
 * the REA seal (TASK-085). It writes on the managed entity and flushes, not
 * through the API (TASK-076 final review): an API update would also validate
 * the REA against its template, so a REA lacking a required field could
 * never be repaired, and a refused update would still flush the derived
 * values it had removed. The write is derived-only (no curation dimension,
 * ADR-0002/0015), by a global administrator; `o:modified` does not move.
 * Run after deploying, after each curriculum release (a MateriaCurso may
 * change its cur:materia) and after changing the seal's label. Launched by a
 * global administrator from the configuration page.
 *
 * Does not clear the EntityManager, for the reason GovernanceBatchJob gives:
 * clearing detaches the job's owner; about 12 KB per item, some 35 MB for 3 000 REA.
 */
class ResyncDerivedValues extends AbstractJob
{
    public function perform(): void
    {
        $logger = $this->getServiceLocator()->get('Omeka\Logger');
        $result = self::resync(
            $this->getServiceLocator(),
            fn (): bool => $this->shouldStop(),
            static function (int $id, \Throwable $e) use ($logger): void {
                $logger->err(sprintf('OERManager resync derived values: item %d: %s', $id, $e->getMessage()));
            }
        );
        if (null === $result) {
            $logger->warn('OERManager resync derived values: no lrmi:LearningResource class, nothing to do.');
            return;
        }
        $logger->info(sprintf(
            'OERManager resync derived values: %d REA examined, %d changed, %d failed.',
            $result['examined'],
            $result['changed'],
            $result['failed']
        ));
    }

    /**
     * The whole resync with Omeka's services, shared by perform() and the
     * `oer:resync-derived` command of omeka-s-cli. Null without the REA class.
     *
     * @param callable():bool $shouldStop
     * @param callable(int, \Throwable):void $onError
     * @return array{examined:int, changed:int, failed:int}|null
     */
    public static function resync(ServiceLocatorInterface $services, callable $shouldStop, callable $onError): ?array
    {
        $ids = self::reaIds($services);
        if (null === $ids) {
            return null;
        }
        $entityManager = $services->get('Omeka\EntityManager');
        $writers = [$services->get(DerivedSubjectWriter::class), $services->get(ReaSealWriter::class)];
        return self::run(
            static fn (): array => $ids,
            static fn (int $id): ?object => $entityManager->find(\Omeka\Entity\Item::class, $id),
            $writers,
            static fn (int $id): bool => self::write($entityManager, $writers, $id),
            $shouldStop,
            $onError
        );
    }

    /**
     * Ids of every item of class lrmi:LearningResource, in one id-only search;
     * null without the class. No governed key on purpose: derivation is
     * catalogue-wide (ADR-0026 ruling R7).
     *
     * @return list<int>|null
     */
    public static function reaIds(ServiceLocatorInterface $services): ?array
    {
        $classId = $services->get(MasterViewQuery::class)->buildSearchParams([])['resource_class_id'] ?? null;
        if (null === $classId) {
            return null;
        }
        return array_map('intval', array_values($services->get('Omeka\ApiManager')->search('items', [
            'resource_class_id' => $classId,
            'return_scalar' => 'id',
        ])->getContent()));
    }

    /**
     * Applies every writer to one REA's managed entity, then flushes once if
     * any of them changed something. True when it wrote.
     *
     * @param object $entityManager the Doctrine EntityManager (find, flush)
     * @param list<DerivedValueWriter> $writers
     */
    public static function write(object $entityManager, array $writers, int $id): bool
    {
        $item = $entityManager->find(\Omeka\Entity\Item::class, $id);
        if (null === $item) {
            return false;
        }
        $changed = false;
        foreach ($writers as $writer) {
            // Every writer runs: no short-circuit once one has changed something.
            $changed = $writer->apply($item) || $changed;
        }
        if ($changed) {
            $entityManager->flush();
        }
        return $changed;
    }

    /**
     * @param callable():list<int> $ids
     * @param callable(int):?object $entity
     * @param list<DerivedValueWriter> $writers
     * @param callable(int):bool $update true when it wrote
     * @param callable():bool $shouldStop
     * @param (callable(int, \Throwable):void)|null $onError
     * @return array{examined:int, changed:int, failed:int}
     */
    public static function run(
        callable $ids,
        callable $entity,
        array $writers,
        callable $update,
        callable $shouldStop,
        ?callable $onError = null
    ): array {
        $result = ['examined' => 0, 'changed' => 0, 'failed' => 0];
        foreach ($ids() as $id) {
            if ($shouldStop()) {
                break;
            }
            $item = $entity($id);
            if (null === $item) {
                continue;
            }
            $result['examined']++;
            if (self::allInSync($writers, $item)) {
                continue;
            }
            try {
                if ($update($id)) {
                    $result['changed']++;
                }
            } catch (\Throwable $e) {
                $result['failed']++;
                if (null !== $onError) {
                    $onError($id, $e);
                }
            }
        }
        return $result;
    }

    /** @param list<DerivedValueWriter> $writers */
    private static function allInSync(array $writers, object $item): bool
    {
        foreach ($writers as $writer) {
            if (!$writer->inSync($item)) {
                return false;
            }
        }
        return true;
    }
}
