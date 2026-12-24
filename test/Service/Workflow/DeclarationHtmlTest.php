<?php

declare(strict_types=1);

namespace OERManager\Test\Service\Workflow;

use OERManager\Service\Workflow\DeclarationHtml;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** ADR-0043: a closed list of tags, safe to print and stable, and its plain text for the record. */
final class DeclarationHtmlTest extends TestCase
{
    private const LINK = ' target="_blank" rel="noopener noreferrer"';

    /** @return iterable<string,array{string,string}> */
    public static function inputs(): iterable
    {
        yield 'what the editor writes' => [
            "<p>Declaro <strong>que</strong> <em>sí</em>:</p>\n\n<ol>\n\t<li>Uno.</li>\n\t<li>Dos.</li>\n</ol>\n",
            '<p>Declaro <strong>que</strong> <em>sí</em>:</p><ol><li>Uno.</li><li>Dos.</li></ol>',
        ];
        yield 'old tags and attributes' => [
            '<p class="x" style="color:red" onclick="a()"><b>A</b> <i>b</i> <u>c</u></p>',
            '<p><strong>A</strong> <em>b</em> c</p>',
        ];
        yield 'scripts and frames' => [
            '<p>A<script>alert(1)</script><img src=x onerror=alert(1)></p><iframe src="//x">z</iframe><style>p{}</style>',
            '<p>A</p>',
        ];
        yield 'escaped markup stays escaped' => [
            '<p>&lt;script&gt;alert(1)&lt;/script&gt; &amp;lt; &amp;</p>',
            '<p>&lt;script&gt;alert(1)&lt;/script&gt; &amp;lt; &amp;</p>',
        ];
        yield 'safe links' => [
            '<p><a href="https://x.es/?a=1&amp;b=%22">web</a> <a href="mailto:a@x.es">a@x.es</a></p>',
            '<p><a href="https://x.es/?a=1&amp;b=%22"' . self::LINK . '>web</a> '
                . '<a href="mailto:a@x.es"' . self::LINK . '>a@x.es</a></p>',
        ];
        yield 'unsafe links' => [
            '<p><a href="javascript:alert(1)">a</a> <a href="java&#10;script:alert(1)">b</a> <a href="data:x">c</a></p>',
            '<p>a b c</p>',
        ];
        yield 'text outside a block' => ['Hola<div>a &amp; b</div><h2>T</h2>', '<p>Hola</p><p>a &amp; b</p><p>T</p>'];
        yield 'nested lists' => [
            '<ul><li><p>a</p><p>b</p><ol start="3"><li>c</li></ol></li><li> </li></ul>',
            '<ul><li>a<br>b<ol start="3"><li>c</li></ol></li></ul>',
        ];
        yield 'a list straight inside a list' => [
            '<ul><li>a</li><ul><li>b</li></ul></ul>',
            '<ul><li>a</li><li><ul><li>b</li></ul></li></ul>',
        ];
        yield 'a wrapper closed early' => ['</div></body><p>a</p>', '<p>a</p>'];
        yield 'nothing to read' => ['<p>&nbsp;</p><p><br /></p><ul><li></li></ul>', ''];
        yield 'plain text' => ["Declaro:\n1. a < b & <nombre>", "Declaro:\n1. a < b & <nombre>"];
    }

    #[DataProvider('inputs')]
    public function testOnlyTheAllowedTagsStayAndCleaningTwiceChangesNothing(string $input, string $expected): void
    {
        $clean = DeclarationHtml::clean($input);
        $this->assertSame($expected, $clean);
        $this->assertSame($clean, DeclarationHtml::clean($clean));
    }

    public function testPlainTextIsShownWithItsLineBreaksAndEscaped(): void
    {
        $this->assertSame('<p>a &lt; b<br>&lt;script&gt;</p>', DeclarationHtml::toHtml("a < b\n<script>"));
        $this->assertSame('', DeclarationHtml::toHtml(''));
    }

    public function testTheTextKeepsTheNumbersAndTheAddresses(): void
    {
        $this->assertSame(
            "Declaro que:\n1. Soy autora.\n   - Una\n   - Dos\n2. Acepto la licencia (https://x.es/l).\n   Y más.\nFin & «ñ»",
            DeclarationHtml::toText(
                '<p>Declaro <strong>que</strong>:</p><ol><li>Soy autora.<ul><li>Una</li><li>Dos</li></ul></li>'
                . '<li>Acepto la <a href="https://x.es/l">licencia</a>.<br>Y más.</li></ol><p>Fin &amp; «ñ»</p>'
            )
        );
        $this->assertSame("a < b\n1. c", DeclarationHtml::toText("a < b\n1. c"));
    }
}
