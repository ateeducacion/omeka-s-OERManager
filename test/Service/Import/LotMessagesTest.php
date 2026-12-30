<?php

declare(strict_types=1);

namespace OERManager\Test\Service\Import;

use OERManager\Service\Import\LotMessages;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** TASK-118: the import reports in English codes; the screen says them in Spanish. */
final class LotMessagesTest extends TestCase
{
    /** @return iterable<array{string, string}> */
    public static function known(): iterable
    {
        yield ['host not allowed', 'el servidor no está entre los permitidos'];
        yield ['HTTP 404', 'el servidor responde con el código 404'];
        yield ['HTTP 0', 'no hay conexión con el servidor'];
        yield ['redirect: not https', 'redirige a otra dirección: no usa https'];
        yield ['cut to 10000 characters', 'se corta a 10000 caracteres'];
        yield ['dcterms:title is required.', 'Falta dcterms:title.'];
        yield ['more than 50 values', 'hay más de 50 valores'];
        yield 'several at once' => ['dcterms:title is required. Every link needs a url. Otra cosa.',
            'Falta dcterms:title. Cada enlace necesita una url. Otra cosa.'];
        yield ['scorm_as_zip', 'Un paquete SCORM se ha guardado como ZIP: no se podrá abrir en la página.'];
    }

    #[DataProvider('known')]
    public function testSaysItInSpanish(string $code, string $expected): void
    {
        $this->assertSame($expected, $this->say($code));
    }

    public function testAnUnknownMessageIsShownAsItCame(): void
    {
        $this->assertSame('100% <b>raro</b>', $this->say('100% <b>raro</b>'));
    }

    private function say(string $code): string
    {
        return LotMessages::say($code, static fn (string $text): string => $text);
    }
}
