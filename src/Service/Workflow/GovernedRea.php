<?php

declare(strict_types=1);

namespace OERManager\Service\Workflow;

/**
 * Which items the curation workflow governs (spec 2026-11-27 §4, ADR-0026):
 * learning resources of the REA site, plus any learning resource that has
 * entered the workflow (it carries `curation:status`, which only
 * WorkflowService and global_admin write), so a REA dropped from the site by
 * raw SQL stays governed. Without a REA site the class alone decides (fail
 * closed). Callers evaluate it on the stored and the hydrated state and
 * govern the write when either is governed.
 */
final class GovernedRea
{
    public const CLASS_TERM = 'lrmi:LearningResource';

    /** @param list<int> $siteIds */
    public static function is(?string $classTerm, array $siteIds, bool $hasStatus, ?int $reaSiteId): bool
    {
        if (self::CLASS_TERM !== $classTerm) {
            return false;
        }
        if (null === $reaSiteId) {
            return true;
        }
        return $hasStatus || in_array($reaSiteId, array_map('intval', $siteIds), true);
    }
}
