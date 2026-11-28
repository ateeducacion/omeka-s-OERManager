<?php

declare(strict_types=1);

namespace OERManager\Service\Workflow;

/**
 * The trusted scope of a workflow transition (spec §7): inside run($id), the
 * write guards accept changes of the workflow values and of the visibility of
 * THAT item only, so a nested write to another item gets no bypass. One
 * shared instance per request (service manager).
 */
final class WorkflowScope
{
    /** @var array<int, int> item id => depth */
    private array $open = [];

    public function run(int $itemId, callable $write): mixed
    {
        $this->open[$itemId] = ($this->open[$itemId] ?? 0) + 1;
        try {
            return $write();
        } finally {
            if (0 === --$this->open[$itemId]) {
                unset($this->open[$itemId]);
            }
        }
    }

    public function covers(?int $itemId): bool
    {
        return null !== $itemId && isset($this->open[$itemId]);
    }
}
