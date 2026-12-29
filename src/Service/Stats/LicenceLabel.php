<?php

declare(strict_types=1);

namespace OERManager\Service\Stats;

use OERManager\Service\Governance\ValueText;

/**
 * The name a licence is counted under (TASK-115). The text stored with a
 * licence varies («CC BY-SA», the full name, nothing), so one licence showed
 * up as several rows. A Creative Commons URI says which licence it is; any
 * other licence keeps its own text.
 */
final class LicenceLabel
{
    /** The current version is not named; an older one is a different licence and says so. */
    private const CURRENT = '4.0';

    public static function of(?string $text, ?string $uri): string
    {
        $path = '~^https?://(?:www\.)?creativecommons\.org/';
        $uri = trim((string) $uri);
        if (preg_match($path . 'licenses/(by(?:-nc)?(?:-sa|-nd)?)(?:/(\d\.\d))?(?:/|$)~i', $uri, $match)) {
            $version = $match[2] ?? self::CURRENT;
            return 'CC ' . strtoupper($match[1]) . (self::CURRENT === $version ? '' : ' ' . $version);
        }
        if (preg_match($path . 'publicdomain/zero(?:/|$)~i', $uri)) {
            return 'CC0';
        }
        return ValueText::of($text, $uri);
    }
}
