<?php

declare(strict_types=1);

namespace OERManager\Test\Service\Stats;

use OERManager\Service\Stats\LicenceLabel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** TASK-115: a licence is counted by its URI, whatever text was stored with it. */
final class LicenceLabelTest extends TestCase
{
    /** @return array<string, array{string, string, string}> */
    public static function licences(): array
    {
        $cc = 'https://creativecommons.org/';
        return [
            'vocabulary label' => ['CC BY-SA', $cc . 'licenses/by-sa/4.0/', 'CC BY-SA'],
            'long label' => ['creative commons: attribution - share alike 4.0', $cc . 'licenses/by-sa/4.0/', 'CC BY-SA'],
            'no label, http, no slash' => ['', 'http://CreativeCommons.org/licenses/by-nc-nd/4.0', 'CC BY-NC-ND'],
            'translated deed' => ['x', $cc . 'licenses/by/4.0/deed.es', 'CC BY'],
            'an older version is another licence' => ['CC BY-SA', $cc . 'licenses/by-sa/3.0/es/', 'CC BY-SA 3.0'],
            'CC0' => ['Dominio público', $cc . 'publicdomain/zero/1.0/', 'CC0'],
            'not Creative Commons' => ['Licencia propia', 'https://example.org/licencia', 'Licencia propia'],
            'only a URI' => ['', 'https://example.org/licencia', 'https://example.org/licencia'],
            'only a text' => ['CC BY', '', 'CC BY'],
        ];
    }

    #[DataProvider('licences')]
    public function testTheUriDecidesTheName(string $text, string $uri, string $expected): void
    {
        $this->assertSame($expected, LicenceLabel::of($text, $uri));
    }
}
