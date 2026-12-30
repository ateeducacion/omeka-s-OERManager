<?php

declare(strict_types=1);

namespace OERManager\Test\Support;

use Laminas\ServiceManager\ServiceManager;

/**
 * Runs a job of the module without Omeka's dispatcher: its arguments are kept on a job double, so a job that
 * stores its report in them can be checked, and its log lines are collected. For TestCase classes.
 */
trait JobHarness
{
    /** @var array<string,mixed> the arguments, as the job leaves them */
    private array $jobArgs = [];
    /** @var list<array{string,string}> */
    private array $jobLog = [];
    private bool $jobStops = false;

    /**
     * @param class-string $class
     * @param array<string,mixed> $args
     * @param array<string,mixed> $services
     */
    private function performJob(string $class, array $args, array $services): void
    {
        $this->jobArgs = $args;
        $this->jobLog = [];
        $entity = $this->createMock(\Omeka\Entity\Job::class);
        $entity->method('getArgs')->willReturnCallback(fn (): array => $this->jobArgs);
        $entity->method('setArgs')->willReturnCallback(function ($new): void {
            $this->jobArgs = $new;
        });
        $log = function (string $level): \Closure {
            return function ($message) use ($level): void {
                $this->jobLog[] = [$level, (string) $message];
            };
        };
        $logger = new class ($log('err'), $log('warn'), $log('info')) {
            public function __construct(private \Closure $err, private \Closure $warn, private \Closure $info)
            {
            }
            public function err($m): void
            {
                ($this->err)($m);
            }
            public function warn($m): void
            {
                ($this->warn)($m);
            }
            public function info($m): void
            {
                ($this->info)($m);
            }
        };
        $job = $this->getMockBuilder($class)->disableOriginalConstructor()
            ->onlyMethods(['shouldStop', 'getServiceLocator', 'getArg'])->getMock();
        $job->job = $entity;
        $job->method('shouldStop')->willReturnCallback(fn (): bool => $this->jobStops);
        $job->method('getArg')->willReturnCallback(
            fn ($name, $default = null) => $this->jobArgs[$name] ?? $default
        );
        $job->method('getServiceLocator')->willReturn(
            new ServiceManager(['services' => $services + ['Omeka\Logger' => $logger]])
        );
        $job->perform();
    }
}
