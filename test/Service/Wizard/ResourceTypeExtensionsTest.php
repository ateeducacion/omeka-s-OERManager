<?php

declare(strict_types=1);

namespace OERManager\Test\Service\Wizard;

use OERManager\Service\Wizard\ResourceTypeExtensions;
use PHPUnit\Framework\TestCase;

/** TASK-082, ADR-0038: which file extensions suggest each resource type. */
final class ResourceTypeExtensionsTest extends TestCase
{
    public function testALineMapsItsExtensionsToOneType(): void
    {
        $parsed = ResourceTypeExtensions::parse("PDF, .odt docx = Documentos y textos: Guías = manuales\r\n\r\nmp4=Vídeo");
        $type = 'Documentos y textos: Guías = manuales';
        $this->assertSame(['pdf' => $type, 'odt' => $type, 'docx' => $type, 'mp4' => 'Vídeo'], $parsed['map']);
        $this->assertSame([], $parsed['invalid']);
    }

    public function testALineThatCannotBeReadIsReportedAndTheRestIsKept(): void
    {
        $parsed = ResourceTypeExtensions::parse("pdf\n = Vídeo\nmp4 =\np/f = Documento\npng = Imagen\npng = Vídeo");
        $this->assertSame(['png' => 'Imagen'], $parsed['map']);
        $this->assertSame(['pdf', '= Vídeo', 'mp4 =', 'p/f = Documento', 'png = Vídeo'], $parsed['invalid']);
    }

    public function testAnythingButTextIsAnEmptyMap(): void
    {
        foreach ([null, ['pdf = x'], 3, ''] as $raw) {
            $this->assertSame(['map' => [], 'invalid' => []], ResourceTypeExtensions::parse($raw));
        }
    }

    public function testTypesOutsideTheVocabularyAreNamedOnce(): void
    {
        $map = ['pdf' => 'Documento', 'odt' => 'Texto', 'doc' => 'Texto'];
        $this->assertSame(['Texto'], ResourceTypeExtensions::unknownTypes($map, ['Documento']));
    }
}
