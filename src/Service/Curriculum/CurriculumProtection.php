<?php

declare(strict_types=1);

namespace OERManager\Service\Curriculum;

use OERManager\Service\CurriculumSearch;
use OERManager\Service\GovernanceSettings;
use OERManager\Service\Workflow\Actor;
use OERManager\Service\Workflow\GovernedRea;
use OERManager\Service\Workflow\ReaState;
use OERManager\Service\Workflow\StatusGuard;
use Omeka\Settings\Settings;

/**
 * The curriculum is read only for the REA roles (ADR-0039).
 *
 * Proposers and curators need a permission on the «Currículo» site to find
 * the terms (TASK-069), and IsolatedSites takes any permission on a site,
 * «viewer» included, as the right to edit and delete its items. So the module
 * refuses those writes for its own two roles. Other roles keep their rules
 * (spec F12 of ADR-0026).
 *
 * Asked from inside Laminas' isAllowed(): no API call and no ACL check here
 * (ADR-0026, R8), only the stored state and one setting.
 */
class CurriculumProtection
{
    // phpcs:ignore Generic.Files.LineLength.TooLong -- one msgid for the catalogue
    public const MESSAGE = 'El currículo y los ejes temáticos son de solo lectura: solo un administrador puede cambiarlos.'; // @translate

    private const CLASS_PREFIX = 'cur:';

    public function __construct(private readonly Settings $settings)
    {
    }

    /** Whether this actor may not change or delete the item in this stored state. */
    public function denies(ReaState $state, Actor $actor, ?int $reaSiteId): bool
    {
        // The axes have a class of schema.org: their site tells them apart.
        return self::restricts($actor)
            && !$state->governed($reaSiteId)
            && (self::isTermClass($state->classTerm) || $this->inSite($state->siteIds));
    }

    /**
     * Whether this actor may not leave an item like this: nobody forges a term
     * or an axis. The module finds the terms by their item set, and the axes by
     * the set they point to, in whatever site they are.
     *
     * @param object $item the hydrated Omeka\Entity\Item
     */
    public function deniesResult(object $item, ReaState $after, Actor $actor, ?int $reaSiteId): bool
    {
        if (!self::restricts($actor)) {
            return false;
        }
        // Not ReaState::governed(): a new item has no id yet.
        $governed = GovernedRea::is($after->classTerm, $after->siteIds, null !== $after->status, $reaSiteId);
        if (self::isTermClass($after->classTerm) || (!$governed && $this->inSite($after->siteIds))) {
            return true;
        }
        $scheme = $this->id(CurriculumTerms::SCHEME_SETTING);
        foreach (null === $scheme ? [] : $item->getItemSets() as $set) {
            if ($scheme === (int) $set->getId()) {
                return true;
            }
        }
        $axes = $this->id(CurriculumSearch::AXIS_SETTING);
        foreach (null === $axes ? [] : $item->getValues() as $value) {
            $target = $value->getValueResource();
            if (
                $target && $axes === (int) $target->getId()
                && CurriculumSearch::IN_TERMSET_TERM === StatusGuard::term($value->getProperty())
            ) {
                return true;
            }
        }
        return false;
    }

    private static function restricts(Actor $actor): bool
    {
        return in_array($actor->kind, [Actor::PROPOSER, Actor::CURATOR], true);
    }

    private static function isTermClass(?string $classTerm): bool
    {
        return null !== $classTerm && str_starts_with($classTerm, self::CLASS_PREFIX);
    }

    /** @param list<int> $siteIds */
    private function inSite(array $siteIds): bool
    {
        $siteId = $this->id(CurriculumSite::SETTING);
        return null !== $siteId && in_array($siteId, $siteIds, true);
    }

    private function id(string $setting): ?int
    {
        return GovernanceSettings::parseId($this->settings->get($setting));
    }
}
