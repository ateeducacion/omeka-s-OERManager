<?php

declare(strict_types=1);

namespace OERManager\Service\Workflow;

use OERManager\Service\IdConstraints;
use OERManager\Service\MasterViewQuery;
use Omeka\Api\Manager as ApiManager;

/**
 * The two queues in the curator's navigation (TASK-067, ADR-0023 §3): REA in
 * Propuesto plus public REA outside the flow (status none of Propuesto,
 * Publicado, Descartado). Descartado never counts.
 *
 * Two COUNT-only searches (`limit => 0`: the core runs only the count query
 * and hydrates nothing). One query is not possible through the API: it cannot
 * OR a property condition with `is_public`. The queue's definition lives in
 * `IdConstraints::queueBranches()` (TASK-070), shared with the master view's
 * «En cola» filter.
 *
 * Not final so Module's navigation test can stand it in.
 */
class QueueCounter
{
    public function __construct(
        private readonly MasterViewQuery $masterViewQuery,
        private readonly ApiManager $api
    ) {
    }

    public function count(): int
    {
        return array_sum($this->counts());
    }

    /**
     * Each half on its own (TASK-106): a proposal has somebody waiting for an
     * answer; a public REA outside the flow does not.
     *
     * @return array{proposed:int, out_of_flow:int}
     */
    public function counts(): array
    {
        $base = $this->masterViewQuery->buildSearchParams([]);
        if (null === ($base['resource_class_id'] ?? null)) {
            return ['proposed' => 0, 'out_of_flow' => 0];
        }
        $base['limit'] = 0;
        $total = fn (array $branch): int => (int) $this->api->search('items', $base + $branch)->getTotalResults();
        [$proposed, $outOfFlow] = IdConstraints::queueBranches();
        return ['proposed' => $total($proposed), 'out_of_flow' => $total($outOfFlow)];
    }
}
