<?php

declare(strict_types=1);

namespace OERManager\Service\Usage;

use OERManager\Permissions\ReaAcl;
use OERManager\Service\GovernanceSettings;
use OERManager\Service\ReaSite;
use OERManager\Service\Workflow\ReaStateReader;
use Omeka\Settings\Settings;

/**
 * What counts as a use (TASK-112, ADR-0051): somebody opens or downloads a
 * public REA, with the count turned on. Its owner and those who look after the
 * catalogue do not count. Not final so tests can stub it.
 */
class UsageCounter
{
    private const TEAM = [ReaAcl::CURATOR, 'global_admin', 'site_admin'];

    public function __construct(
        private readonly Settings $settings,
        private readonly UsageStore $store,
        private readonly ReaStateReader $states,
        private readonly ReaSite $reaSite
    ) {
    }

    public function enabled(): bool
    {
        return (bool) $this->settings->get(GovernanceSettings::COUNT_USAGE);
    }

    /** @param object|null $user the signed-in user, null for a visitor */
    public function counts(int $itemId, ?object $user): bool
    {
        if (!$this->enabled() || $itemId < 1) {
            return false;
        }
        $state = $this->states->item($itemId);
        return $state->isPublic
            && $state->governed($this->reaSite->governingSiteId())
            && (null === $user || (!in_array($user->getRole(), self::TEAM, true)
                && (int) $user->getId() !== $state->ownerId));
    }

    public function add(string $kind, int $itemId, ?object $user): void
    {
        if ($this->counts($itemId, $user)) {
            $this->store->add($kind, $itemId);
        }
    }

    /** @return array<int, array{open:int, download:int}>|null null while it is off */
    public function totals(?int $year = null): ?array
    {
        return $this->enabled() ? $this->store->totals($year) : null;
    }
}
