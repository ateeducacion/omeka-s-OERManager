<?php

declare(strict_types=1);

namespace OERManager\Test\Service\Import;

use OERManager\Service\Import\JobState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** TASK-118: what the screens say about a job. */
final class JobStateTest extends TestCase
{
    /** @return iterable<string, array{string, int, bool, string}> status, seconds since it was launched, report, state */
    public static function states(): iterable
    {
        yield 'just launched' => ['starting', 5, false, JobState::RUNNING];
        yield 'never started' => ['starting', 120, false, JobState::NOT_STARTED];
        yield 'working' => ['in_progress', 120, false, JobState::RUNNING];
        yield 'stopping' => ['stopping', 120, false, JobState::RUNNING];
        yield 'long or killed' => ['in_progress', 4000, false, JobState::SILENT];
        yield 'done' => ['completed', 120, true, JobState::DONE];
        yield 'stopped with what it did' => ['stopped', 120, true, JobState::DONE];
        yield 'stopped with nothing' => ['stopped', 120, false, JobState::STOPPED];
        yield 'failed' => ['error', 120, false, JobState::FAILED];
        yield 'ended without a report' => ['completed', 120, false, JobState::FAILED];
    }

    #[DataProvider('states')]
    public function testTellsTheStateOfAJob(string $status, int $age, bool $report, string $expected): void
    {
        $now = new \DateTimeImmutable('2026-12-30T12:00:00+00:00');
        $job = ['status' => $status, 'started' => $now->modify("-{$age} seconds")->format(DATE_ATOM),
            'args' => $report ? ['result' => 'x'] : []];
        $this->assertSame($expected, JobState::of($job, $now));
    }
}
