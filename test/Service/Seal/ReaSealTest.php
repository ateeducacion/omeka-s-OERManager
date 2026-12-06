<?php

declare(strict_types=1);

namespace OERManager\Test\Service\Seal;

use OERManager\Service\Seal\ReaSeal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReaSealTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function openLicences(): array
    {
        return [
            'CC BY 4.0' => ['https://creativecommons.org/licenses/by/4.0/'],
            'CC BY-SA 4.0' => ['https://creativecommons.org/licenses/by-sa/4.0/'],
            'CC0 1.0' => ['https://creativecommons.org/publicdomain/zero/1.0/'],
            'Public Domain Mark' => ['https://creativecommons.org/publicdomain/mark/1.0/'],
            'http, no trailing slash' => ['http://creativecommons.org/licenses/by/4.0'],
            'www' => ['https://www.creativecommons.org/licenses/by-sa/4.0/'],
            'jurisdiction port' => ['https://creativecommons.org/licenses/by-sa/3.0/es/'],
            'deed in Spanish' => ['https://creativecommons.org/licenses/by/4.0/deed.es'],
            'legal code' => ['https://creativecommons.org/licenses/by-sa/4.0/legalcode'],
            'legal code, language' => ['https://creativecommons.org/licenses/by/4.0/legalcode.es'],
            'upper case' => ['HTTPS://CreativeCommons.org/Licenses/BY/4.0/'],
            'surrounding spaces' => ['  https://creativecommons.org/licenses/by/4.0/ '],
        ];
    }

    #[DataProvider('openLicences')]
    public function testOpenLicences(string $uri): void
    {
        $this->assertTrue(ReaSeal::isOpenLicence($uri));
    }

    /** @return array<string, array{?string}> */
    public static function notOpenLicences(): array
    {
        return [
            'BY-NC' => ['https://creativecommons.org/licenses/by-nc/4.0/'],
            'BY-ND' => ['https://creativecommons.org/licenses/by-nd/4.0/'],
            'BY-NC-SA' => ['https://creativecommons.org/licenses/by-nc-sa/4.0/'],
            'BY-NC-ND' => ['https://creativecommons.org/licenses/by-nc-nd/4.0/'],
            'BY-SA lookalike' => ['https://creativecommons.org/licenses/by-sa-nc/4.0/'],
            'no version' => ['https://creativecommons.org/licenses/by/'],
            'in copyright' => ['http://rightsstatements.org/vocab/InC/1.0/'],
            'another host' => ['https://creativecommons.org.example.com/licenses/by/4.0/'],
            'host prefix' => ['https://notcreativecommons.org/licenses/by/4.0/'],
            'extra path' => ['https://creativecommons.org/licenses/by/4.0/evil/'],
            'label only' => ['CC BY'],
            'empty' => [''],
            'null' => [null],
        ];
    }

    #[DataProvider('notOpenLicences')]
    public function testNotOpenLicences(?string $uri): void
    {
        $this->assertFalse(ReaSeal::isOpenLicence($uri));
    }

    public function testQualifiesNeedsAnOpenLicenceACreatorAndARightsHolder(): void
    {
        $by = 'https://creativecommons.org/licenses/by/4.0/';
        $this->assertTrue(ReaSeal::qualifies([$by], true, true));
        $this->assertFalse(ReaSeal::qualifies([$by], false, true), 'no creator');
        $this->assertFalse(ReaSeal::qualifies([$by], true, false), 'no rights holder');
        $this->assertFalse(ReaSeal::qualifies([], true, true), 'no licence');
        $this->assertFalse(ReaSeal::qualifies([null], true, true), 'a licence without URI');
    }

    /** Ruling R1 of the TASK-085 spec: with several licences, every one must be open. */
    public function testEveryLicenceMustBeOpen(): void
    {
        $this->assertTrue(ReaSeal::qualifies([
            'https://creativecommons.org/licenses/by/4.0/',
            'https://creativecommons.org/licenses/by-sa/4.0/',
        ], true, true));
        $this->assertFalse(ReaSeal::qualifies([
            'https://creativecommons.org/licenses/by/4.0/',
            'https://creativecommons.org/licenses/by-nc/4.0/',
        ], true, true));
    }

    public function testMissingSaysWhatKeepsTheSealAway(): void
    {
        $by = 'https://creativecommons.org/licenses/by/4.0/';
        $byNc = 'https://creativecommons.org/licenses/by-nc/4.0/';
        $this->assertSame([], ReaSeal::missing([$by], true, true));
        $this->assertSame(
            [ReaSeal::MISSING_LICENCE, ReaSeal::MISSING_CREATOR, ReaSeal::MISSING_RIGHTS_HOLDER],
            ReaSeal::missing([], false, false)
        );
        $this->assertSame([ReaSeal::NOT_OPEN], ReaSeal::missing([$by, $byNc], true, true));
        $this->assertSame([ReaSeal::NOT_OPEN], ReaSeal::missing([null], true, true), 'a licence without URI');
        $this->assertSame([ReaSeal::MISSING_RIGHTS_HOLDER], ReaSeal::missing([$by], true, false));
    }

    public function testStatusComparesTheRuleWithWhatIsStored(): void
    {
        $this->assertSame(ReaSeal::GRANTED, ReaSeal::status([], true));
        $this->assertSame(ReaSeal::NOT_GRANTED, ReaSeal::status([ReaSeal::MISSING_CREATOR], false));
        $this->assertSame(ReaSeal::STALE, ReaSeal::status([], false), 'qualifies, not stored yet');
        $this->assertSame(ReaSeal::STALE, ReaSeal::status([ReaSeal::NOT_OPEN], true), 'stored, no longer qualifies');
    }
}
