<?php

declare(strict_types=1);

namespace OERManager\Test\Service\Import;

use OERManager\Service\Import\PackedJson;
use PHPUnit\Framework\TestCase;

/** TASK-118: how a lot and a report travel in the arguments of a job. */
final class PackedJsonTest extends TestCase
{
    public function testGivesBackWhatItPacked(): void
    {
        $data = ['title' => 'El volcán', 'rows' => [['id' => 1, 'ok' => true, 'none' => null]]];
        $this->assertSame($data, PackedJson::unpack(PackedJson::pack($data)));
    }

    /** Omeka's job page prints the arguments without escaping them. */
    public function testMarkupNeverTravelsInTheClear(): void
    {
        $packed = PackedJson::pack(['title' => '<img src=x onerror=alert(1)>']);
        $this->assertMatchesRegularExpression('#^[A-Za-z0-9+/=]+\z#', $packed);
    }

    public function testBadUtf8DoesNotLoseTheReport(): void
    {
        $this->assertSame(['m' => "a\u{FFFD}"], PackedJson::unpack(PackedJson::pack(['m' => "a\xff"])));
    }

    public function testAnythingElseIsNull(): void
    {
        foreach ([null, 7, [], '', 'not base64 !', base64_encode('not gzip'), base64_encode((string) gzencode('no'))] as $bad) {
            $this->assertNull(PackedJson::unpack($bad));
        }
    }
}
