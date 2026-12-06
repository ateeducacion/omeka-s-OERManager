<?php

declare(strict_types=1);

namespace OERManager\Service\Seal;

/**
 * TASK-085, ADR-0027 Q2 and addendum 1: a REA carries the REA seal when its
 * licence is CC0 or public domain, CC BY or CC BY-SA, it has an author
 * (`dcterms:creator`) and it has a licensor (`dcterms:rightsHolder`). The
 * seal is derived, never set by hand. Pure, so it is tested on the host;
 * ReaSealWriter feeds it from the entity.
 */
final class ReaSeal
{
    /** Where the seal is stored on the REA (spec ruling R3). */
    public const TERM = 'schema:additionalType';

    /** The seal's value; the facet shows it, so it is the content team's label (ADR-0027 Q3). */
    public const LABEL = 'Recurso educativo abierto';

    /**
     * CC BY, CC BY-SA, CC0 and the Public Domain Mark, any version, with an
     * optional jurisdiction port and an optional deed or legal code suffix.
     * Anchored, so `licenses/by-nc` never matches `licenses/by`.
     */
    private const OPEN = '~^https?://(www\.)?creativecommons\.org/'
        . '(licenses/(by|by-sa)|publicdomain/(zero|mark))/\d+(\.\d+)?'
        . '(/[a-z]{2}(-[a-z]{2})?)?'
        . '(/(deed\.[a-z_-]+|legalcode(\.[a-z_-]+)?)?)?/?$~i';

    public static function isOpenLicence(?string $uri): bool
    {
        return null !== $uri && 1 === preg_match(self::OPEN, trim($uri));
    }

    /**
     * Ruling R1: with several licences, every one must be open.
     *
     * @param list<?string> $licenceUris one per public licence value; null when it has no URI
     */
    public static function qualifies(array $licenceUris, bool $hasCreator, bool $hasRightsHolder): bool
    {
        if (!$hasCreator || !$hasRightsHolder || [] === $licenceUris) {
            return false;
        }
        foreach ($licenceUris as $uri) {
            if (!self::isOpenLicence($uri)) {
                return false;
            }
        }
        return true;
    }
}
