<?php

declare(strict_types=1);

namespace OERManager\Service\Curriculum;

use OERManager\Service\CurriculumSearch;
use Omeka\Api\Manager as ApiManager;

/**
 * The «Currículo» site (TASK-069 (c), ADR-0023 §1.5): what the configuration
 * page warns about when the curriculum or the thematic axes are outside it.
 *
 * IsolatedSites limits every item and item-set search in an admin route to the
 * sites the user holds a permission on, for every user who is not
 * `global_admin`. The curriculum terms and the axes belong to no site unless
 * someone assigns them, so a curator or proposer would find no term in the
 * cascade, the tree, the AI or the wizard. EducationalCurriculum assigns the
 * site to the terms each synchronisation creates, and the deployment runbook
 * (TASK-071) assigns the existing ones; this module never writes the
 * curriculum (it is a read-only input), it only says what is missing.
 *
 * Counts only: each check asks the API for a total, never for the rows. The
 * page runs as `global_admin`, whom IsolatedSites never filters, so the totals
 * are the catalogue's. A count that fails skips its own check, never the page.
 */
final class CurriculumSite
{
    public const SETTING = 'oermanager_curriculum_site_id';

    // phpcs:ignore Generic.Files.LineLength.TooLong -- one msgid for the catalogue
    public const NO_SITE = 'Sin sitio Currículo configurado: con IsolatedSites, los curadores y proponentes que no son administradores no verán el currículo ni los ejes temáticos.'; // @translate
    // phpcs:ignore Generic.Files.LineLength.TooLong -- one msgid for the catalogue
    public const SET_OUTSIDE = 'El conjunto %1$d no está en el sitio Currículo (%2$d): los curadores y proponentes no lo encontrarán.'; // @translate
    // phpcs:ignore Generic.Files.LineLength.TooLong -- one msgid for the catalogue
    public const TERMS_OUTSIDE = 'Hay %1$d de %2$d términos del currículo fuera del sitio Currículo (%3$d): los curadores y proponentes no los verán. Los asigna la sincronización de EducationalCurriculum.'; // @translate
    // phpcs:ignore Generic.Files.LineLength.TooLong -- one msgid for the catalogue
    public const RETIRED_OUTSIDE = 'Hay %1$d de %2$d términos retirados fuera del sitio Currículo (%3$d): para curadores y proponentes no se avisará de ellos.'; // @translate
    // phpcs:ignore Generic.Files.LineLength.TooLong -- one msgid for the catalogue
    public const AXES_OUTSIDE = 'Hay %1$d de %2$d ejes temáticos fuera del sitio Currículo (%3$d): los curadores y proponentes no los verán. Asígnalos con la edición por lotes.'; // @translate

    private \Closure $count;

    /** @param callable(string,array<string,mixed>):int $count total results of an API search */
    public function __construct(callable $count)
    {
        $this->count = \Closure::fromCallable($count);
    }

    public static function forApi(ApiManager $api): self
    {
        return new self(static fn (string $resource, array $query): int => (int) $api
            ->search($resource, $query + ['page' => 1, 'per_page' => 1])
            ->getTotalResults());
    }

    /**
     * @param bool $isolated whether IsolatedSites is installed (its `site_editor` role exists)
     * @return list<array{0:string,1:list<int>}> message templates and their arguments
     */
    public function warnings(bool $isolated, ?int $siteId, ?int $schemeId, ?int $retiredSetId, ?int $axesId): array
    {
        if (!$isolated) {
            return [];
        }
        if (null === $siteId) {
            return [[self::NO_SITE, []]];
        }
        $warnings = [];
        foreach ([$schemeId, $retiredSetId] as $setId) {
            if (null !== $setId && 0 === $this->counted('item_sets', ['id' => $setId, 'site_id' => $siteId])) {
                $warnings[] = [self::SET_OUTSIDE, [$setId, $siteId]];
            }
        }
        $terms = [
            self::TERMS_OUTSIDE => null === $schemeId ? null : ['item_set_id' => $schemeId],
            self::RETIRED_OUTSIDE => null === $retiredSetId ? null : ['item_set_id' => $retiredSetId],
            self::AXES_OUTSIDE => null === $axesId ? null : ['property' => [[
                'property' => CurriculumSearch::IN_TERMSET_TERM, 'type' => 'res', 'text' => (string) $axesId,
            ]]],
        ];
        foreach ($terms as $template => $query) {
            if (null === $query) {
                continue;
            }
            $total = $this->counted('items', $query);
            $inside = null === $total ? null : $this->counted('items', $query + ['site_id' => $siteId]);
            if (null !== $inside && $total > $inside) {
                $warnings[] = [$template, [$total - $inside, $total, $siteId]];
            }
        }
        return $warnings;
    }

    /** The total, or null when the API fails (the check is skipped). */
    private function counted(string $resource, array $query): ?int
    {
        try {
            return ($this->count)($resource, $query);
        } catch (\Throwable $e) {
            return null;
        }
    }
}
