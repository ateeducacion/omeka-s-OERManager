<?php

declare(strict_types=1);

namespace OERManager\Service\Import;

/**
 * TASK-118: what the import and integrity screens say about their job. Omeka never marks a job that did not
 * start, or that was killed: only the time that has passed tells. Pure.
 */
final class JobState
{
    public const RUNNING = 'running';
    /** Launched and never started: the server cannot run Omeka's jobs. */
    public const NOT_STARTED = 'not_started';
    /** Working for more than an hour: a long lot, or a job that was killed. */
    public const SILENT = 'silent';
    /** It has a report, whole or up to where it was stopped. */
    public const DONE = 'done';
    public const STOPPED = 'stopped';
    public const FAILED = 'failed';

    private const START_SECONDS = 60;
    private const SILENT_SECONDS = 3600;

    /** @param array{status:string, started:?string, args:array<string,mixed>} $job from BatchJobLookup */
    public static function of(array $job, ?\DateTimeImmutable $now = null): string
    {
        if (isset($job['args']['result'])) {
            return self::DONE;
        }
        $now ??= new \DateTimeImmutable();
        $started = null === $job['started'] ? $now : new \DateTimeImmutable($job['started']);
        $age = $now->getTimestamp() - $started->getTimestamp();
        return match ($job['status']) {
            'starting' => $age > self::START_SECONDS ? self::NOT_STARTED : self::RUNNING,
            'in_progress', 'stopping' => $age > self::SILENT_SECONDS ? self::SILENT : self::RUNNING,
            'stopped' => self::STOPPED,
            default => self::FAILED,
        };
    }
}
