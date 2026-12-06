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

    /** Why a REA lacks the seal, in this order; the drawer shows them (translated). */
    public const MISSING_LICENCE = 'no tiene licencia pública'; // @translate
    public const NOT_OPEN = 'la licencia no es CC BY, CC BY-SA, CC0 ni dominio público'; // @translate
    public const MISSING_CREATOR = 'falta la autoría pública'; // @translate
    public const MISSING_RIGHTS_HOLDER = 'falta el titular de derechos público'; // @translate

    /** What the drawer says about a REA's stored seal (status()). */
    public const GRANTED = 'granted';
    public const NOT_GRANTED = 'not_granted';
    /** The stored seal disagrees with the rule: a save or the resync job fixes it. */
    public const STALE = 'stale';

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
        return [] === self::missing($licenceUris, $hasCreator, $hasRightsHolder);
    }

    /**
     * What keeps a REA from the seal, empty when it qualifies.
     *
     * @param list<?string> $licenceUris one per public licence value; null when it has no URI
     * @return list<string> MISSING_LICENCE, NOT_OPEN, MISSING_CREATOR, MISSING_RIGHTS_HOLDER
     */
    public static function missing(array $licenceUris, bool $hasCreator, bool $hasRightsHolder): array
    {
        $missing = [];
        if ([] === $licenceUris) {
            $missing[] = self::MISSING_LICENCE;
        } elseif ([] !== array_filter($licenceUris, static fn (?string $uri): bool => !self::isOpenLicence($uri))) {
            $missing[] = self::NOT_OPEN;
        }
        if (!$hasCreator) {
            $missing[] = self::MISSING_CREATOR;
        }
        if (!$hasRightsHolder) {
            $missing[] = self::MISSING_RIGHTS_HOLDER;
        }
        return $missing;
    }

    /**
     * @param list<string> $missing what missing() returned
     * @param bool $stored the REA stores exactly the seal, public
     * @return string GRANTED, NOT_GRANTED or STALE
     */
    public static function status(array $missing, bool $stored): string
    {
        $qualifies = [] === $missing;
        if ($qualifies !== $stored) {
            return self::STALE;
        }
        return $qualifies ? self::GRANTED : self::NOT_GRANTED;
    }
}
