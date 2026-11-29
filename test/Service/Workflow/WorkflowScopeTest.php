<?php

declare(strict_types=1);

namespace OERManager\Test\Service\Workflow;

use OERManager\Service\Workflow\WorkflowScope;
use PHPUnit\Framework\TestCase;

final class WorkflowScopeTest extends TestCase
{
    public function testScopeCoversOnlyItsItem(): void
    {
        $scope = new WorkflowScope();
        $seen = $scope->run(7, fn () => [$scope->covers(7), $scope->covers(8), $scope->covers(null)]);
        $this->assertSame([true, false, false], $seen);
        $this->assertFalse($scope->covers(7));
    }

    public function testNestedScopesOfTheSameItemUnwind(): void
    {
        $scope = new WorkflowScope();
        $scope->run(7, function () use ($scope): void {
            $scope->run(7, fn () => null);
            $this->assertTrue($scope->covers(7));
        });
        $this->assertFalse($scope->covers(7));
    }

    public function testScopeIsClosedAfterAnException(): void
    {
        $scope = new WorkflowScope();
        try {
            $scope->run(7, fn () => throw new \RuntimeException('write failed'));
        } catch (\RuntimeException) {
        }
        $this->assertFalse($scope->covers(7));
    }

    public function testRunReturnsTheWriteResult(): void
    {
        $this->assertSame('ok', (new WorkflowScope())->run(1, fn () => 'ok'));
    }
}
