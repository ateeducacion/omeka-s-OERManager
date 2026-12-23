<?php

declare(strict_types=1);

namespace OERManager\Test\Service\Governance;

use OERManager\Service\Governance\GovernanceFields;
use PHPUnit\Framework\TestCase;

final class GovernanceFieldsTest extends TestCase
{
    public function testTrimsValuesAndDropsEmptyOnes(): void
    {
        $result = GovernanceFields::normalise(['dcterms:creator' => ['  Ana Pérez ', '   ', 'Luis Gil']]);

        $this->assertSame([], $result['errors']);
        $this->assertSame([
            ['type' => 'literal', 'value' => 'Ana Pérez'],
            ['type' => 'literal', 'value' => 'Luis Gil'],
        ], $result['values']['dcterms:creator']);
    }

    public function testKeepsAuthorOrderAsEntered(): void
    {
        $result = GovernanceFields::normalise(['dcterms:creator' => ['Zoe', 'Ana']]);

        $this->assertSame(['Zoe', 'Ana'], array_column($result['values']['dcterms:creator'], 'value'));
    }

    public function testSingleValuedFieldRejectsASecondValue(): void
    {
        $result = GovernanceFields::normalise(['dcterms:rightsHolder' => ['Consejería', 'Otro']]);

        $this->assertSame('too-many', $result['errors']['dcterms:rightsHolder']);
        $this->assertArrayNotHasKey('dcterms:rightsHolder', $result['values']);
    }

    public function testSourceMustBeHttpUri(): void
    {
        $result = GovernanceFields::normalise(['dcterms:source' => ['ftp://example.org/x']]);

        $this->assertSame('not-http-uri', $result['errors']['dcterms:source']);
    }

    public function testSourceAcceptsHttpsAndKeepsItAsUri(): void
    {
        $result = GovernanceFields::normalise(['dcterms:source' => ['https://example.org/rea/7']]);

        $this->assertSame([['type' => 'uri', 'uri' => 'https://example.org/rea/7']], $result['values']['dcterms:source']);
    }

    public function testClearingAFieldIsAnEmptyListNotAnAbsentTerm(): void
    {
        $result = GovernanceFields::normalise(['dcterms:creator' => ['']]);

        $this->assertSame([], $result['values']['dcterms:creator']);
        $this->assertArrayNotHasKey('dcterms:license', $result['values']);
    }

    public function testUnknownTermsAreIgnored(): void
    {
        $result = GovernanceFields::normalise(['dcterms:title' => ['Hola']]);

        $this->assertSame([], $result['values']);
        $this->assertSame([], $result['errors']);
    }

    public function testAllListsTheGovernanceFields(): void
    {
        $this->assertSame([
            GovernanceFields::LICENCE, GovernanceFields::CREATOR, GovernanceFields::PUBLISHER,
            GovernanceFields::RIGHTS_HOLDER, GovernanceFields::SOURCE,
            GovernanceFields::ACCESSIBILITY, GovernanceFields::RESOURCE_TYPE,
        ], GovernanceFields::all());
    }

    /** ADR-0037 §1: the only governance value the public site must not show. */
    public function testOnlyTheAccessibilityWarningIsPrivate(): void
    {
        $this->assertSame(
            [GovernanceFields::ACCESSIBILITY],
            array_values(array_filter(GovernanceFields::all(), [GovernanceFields::class, 'isPrivate']))
        );
    }

    /** ADR-0037 §5: 500 characters, counted as characters and with one per line break. */
    public function testTheAccessibilityWarningTakesAtMostFiveHundredCharacters(): void
    {
        $fits = str_repeat('ñ', 498) . "\r\n" . 'x';
        $ok = GovernanceFields::normalise([GovernanceFields::ACCESSIBILITY => [$fits]]);
        $this->assertSame([], $ok['errors']);
        $this->assertSame(
            [['type' => 'literal', 'value' => str_repeat('ñ', 498) . "\n" . 'x']],
            $ok['values'][GovernanceFields::ACCESSIBILITY]
        );
        $long = GovernanceFields::normalise([GovernanceFields::ACCESSIBILITY => [str_repeat('ñ', 501)]]);
        $this->assertSame([GovernanceFields::ACCESSIBILITY => 'too-long'], $long['errors']);
    }

    public function testIsMultipleIsTrueOnlyForCreator(): void
    {
        $this->assertTrue(GovernanceFields::isMultiple(GovernanceFields::CREATOR));
        $this->assertFalse(GovernanceFields::isMultiple(GovernanceFields::LICENCE));
    }
}
