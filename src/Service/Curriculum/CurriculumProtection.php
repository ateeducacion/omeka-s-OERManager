<?php

declare(strict_types=1);

namespace OERManager\Service\Curriculum;

use OERManager\Service\GovernanceSettings;
use OERManager\Service\Workflow\Actor;
use OERManager\Service\Workflow\ReaState;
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
        if (!in_array($actor->kind, [Actor::PROPOSER, Actor::CURATOR], true) || $state->governed($reaSiteId)) {
            return false;
        }
        if ($this->deniesClass($state->classTerm, $actor)) {
            return true;
        }
        // The axes have a class of schema.org: their site tells them apart.
        $siteId = GovernanceSettings::parseId($this->settings->get(CurriculumSite::SETTING));
        return null !== $siteId && in_array($siteId, $state->siteIds, true);
    }

    /** Whether this actor may not give an item this class: nobody forges a term of the curriculum. */
    public function deniesClass(?string $classTerm, Actor $actor): bool
    {
        return in_array($actor->kind, [Actor::PROPOSER, Actor::CURATOR], true)
            && null !== $classTerm && str_starts_with($classTerm, self::CLASS_PREFIX);
    }
}
