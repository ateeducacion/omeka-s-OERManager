<?php

declare(strict_types=1);

namespace OERManager\Service\Governance;

use OERManager\Job\GovernanceBatchJob;
use OERManager\Job\GovernanceBatchUndoJob;

/**
 * Reads the Job entities behind batches (TASK-028 slices 4 and 5a) without the
 * API. In Omeka 4.2 `api()->read('jobs')` is denied to editor and reviewer —
 * the curators the batch is for — and allowed to site_admin for every user's
 * job, so ownership is decided by the callers from the entity, not by the job
 * ACL. The AI propose status and cancel actions (IndexController) use it for
 * the same reason.
 */
class BatchJobLookup
{
    public const FINISHED = ['completed', 'stopped', 'error'];
    /** Undo Jobs read to answer «is this batch undone?»; older ones count as none. */
    public const UNDO_SCAN = 200;
    /** An undo still «running» after this many seconds was killed (Omeka never marks it). */
    public const STALE_AFTER = 3600;

    private \Closure $now;

    /** @param object $entityManager Doctrine EntityManager (duck-typed: find() and getRepository()->findBy()) */
    public function __construct(private object $entityManager, ?\Closure $now = null)
    {
        $this->now = $now ?? static fn (): \DateTimeImmutable => new \DateTimeImmutable();
    }

    /** @return array{class:string, ownerId:?int, status:string, args:array, started:?string}|null */
    public function find(int $jobId): ?array
    {
        $job = $this->entityManager->find('Omeka\Entity\Job', $jobId);
        if (null === $job) {
            return null;
        }
        $owner = $job->getOwner();
        return [
            'class' => (string) $job->getClass(),
            'ownerId' => null === $owner ? null : (int) $owner->getId(),
            'status' => (string) $job->getStatus(),
            'args' => (array) ($job->getArgs() ?? []),
            'started' => self::iso($job->getStarted()),
        ];
    }

    /**
     * True when a Job is neither finished nor young enough to still
     * plausibly be running. Omeka never marks a killed Job `stopping`: it
     * stays `in_progress`/`stopping`/`starting` forever, so staleness is the
     * only signal. `$started` accepts the ISO string `find()` returns or a
     * `DateTimeInterface` straight from the entity, so callers inside and
     * outside this class share the one staleness rule.
     */
    public function hasDied(?string $status, \DateTimeInterface|string|null $started): bool
    {
        if (in_array($status, self::FINISHED, true)) {
            return false;
        }
        if (null === $started) {
            return false;
        }
        $startedAt = is_string($started) ? new \DateTimeImmutable($started) : $started;
        return ($this->now)()->getTimestamp() - $startedAt->getTimestamp() > self::STALE_AFTER;
    }

    /**
     * True when a Job of `$class` is starting, running or stopping and has not
     * died (TASK-011: one AI batch at a time, so the same REA are never paid
     * for twice). A killed Job stays `in_progress` forever, so staleness lets
     * the next batch start.
     */
    public function isActive(string $class): bool
    {
        $jobs = $this->entityManager->getRepository('Omeka\Entity\Job')->findBy(
            ['class' => $class, 'status' => ['starting', 'in_progress', 'stopping']],
            ['id' => 'DESC'],
            20
        );
        foreach ($jobs as $job) {
            if (!$this->hasDied((string) $job->getStatus(), $job->getStarted())) {
                return true;
            }
        }
        return false;
    }

    /**
     * The most recent finished or dead governance batches, newest first: the
     * owner's, or everyone's when $ownerId is null (a site_admin). Queried by
     * class (+owner) alone, newest first, bounded to `$limit * 2` rows and
     * filtered in PHP by status — never a catalogue scan, but wide enough
     * that a run of dead/running batches does not starve the finished ones
     * out of a small limit.
     *
     * @return list<array<string,mixed>>
     */
    public function recent(?int $ownerId, int $limit = 20): array
    {
        $criteria = ['class' => GovernanceBatchJob::class];
        if (null !== $ownerId) {
            $criteria['owner'] = $ownerId;
        }
        $jobs = $this->entityManager->getRepository('Omeka\Entity\Job')
            ->findBy($criteria, ['id' => 'DESC'], $limit * 2);
        $undo = $this->latestUndoByBatch();
        $rows = [];
        foreach ($jobs as $job) {
            $status = (string) $job->getStatus();
            $started = $job->getStarted();
            $died = $this->hasDied($status, $started);
            if (!in_array($status, self::FINISHED, true) && !$died) {
                continue;
            }
            $args = (array) ($job->getArgs() ?? []);
            $owner = $job->getOwner();
            $id = (int) $job->getId();
            $rows[] = [
                'jobId' => $id,
                'ownerId' => null === $owner ? null : (int) $owner->getId(),
                'ownerName' => null === $owner ? null : (string) $owner->getName(),
                'started' => self::iso($started),
                'ended' => self::iso($job->getEnded()),
                'terms' => array_values(array_map('strval', array_keys((array) ($args['raw'] ?? [])))),
                'mode' => (string) ($args['mode'] ?? ''),
                'planned' => count((array) ($args['ids'] ?? [])),
                'status' => $died ? 'died' : $status,
                'undo' => $undo[$id] ?? ['state' => 'none', 'jobId' => null],
            ];
            if (count($rows) >= $limit) {
                break;
            }
        }
        return $rows;
    }

    /**
     * The last jobs of one class, newest first, whoever launched them and in any state (TASK-118).
     *
     * @return list<array{id:int, status:string, started:?string, ended:?string, args:array<string,mixed>}>
     */
    public function latest(string $class, int $limit): array
    {
        $jobs = $this->entityManager->getRepository('Omeka\Entity\Job')
            ->findBy(['class' => $class], ['id' => 'DESC'], $limit);
        return array_map(static fn (object $job): array => [
            'id' => (int) $job->getId(),
            'status' => (string) $job->getStatus(),
            'started' => self::iso($job->getStarted()),
            'ended' => self::iso($job->getEnded()),
            'args' => (array) ($job->getArgs() ?? []),
        ], $jobs);
    }

    /** @return array{state:string, jobId:?int} */
    public function undoState(int $batchJobId): array
    {
        return $this->latestUndoByBatch()[$batchJobId] ?? ['state' => 'none', 'jobId' => null];
    }

    /** @return array<int, array{state:string, jobId:int}> latest undo Job per batch id */
    private function latestUndoByBatch(): array
    {
        $jobs = $this->entityManager->getRepository('Omeka\Entity\Job')
            ->findBy(['class' => GovernanceBatchUndoJob::class], ['id' => 'DESC'], self::UNDO_SCAN);
        $latest = [];
        foreach ($jobs as $job) {
            $batchJobId = ((array) ($job->getArgs() ?? []))['batchJobId'] ?? null;
            if (!is_int($batchJobId) || $batchJobId <= 0 || isset($latest[$batchJobId])) {
                continue;
            }
            $latest[$batchJobId] = ['state' => $this->stateOf($job), 'jobId' => (int) $job->getId()];
        }
        return $latest;
    }

    private function stateOf(object $job): string
    {
        $status = (string) $job->getStatus();
        if ('completed' === $status) {
            return 'done';
        }
        if (in_array($status, ['stopped', 'error'], true)) {
            return 'partial';
        }
        if ($this->hasDied($status, $job->getStarted())) {
            return 'partial';
        }
        return 'running';
    }

    private static function iso(?\DateTimeInterface $date): ?string
    {
        return $date?->format(DATE_ATOM);
    }
}
