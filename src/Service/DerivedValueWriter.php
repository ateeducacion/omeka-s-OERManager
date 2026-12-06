<?php

declare(strict_types=1);

namespace OERManager\Service;

/**
 * A value derived on every REA save (`api.hydrate.post`) and back-filled by
 * Job\ResyncDerivedValues: the stage subject (TASK-076) and the REA seal
 * (TASK-085). Never a curation dimension (ADR-0002, ADR-0015).
 */
interface DerivedValueWriter
{
    /** Rewrites the derived values on the entity when they differ; true when it changed something. */
    public function apply(object $entity): bool;

    /** True when the stored values already equal the derived ones, so apply() would change nothing. */
    public function inSync(object $entity): bool;
}
