<?php

declare(strict_types=1);

namespace OERManager\Test\Service\Workflow;

use OERManager\Service\GovernanceSettings;
use OERManager\Service\Workflow\ResponsibleDeclaration;
use Omeka\Settings\Settings;
use PHPUnit\Framework\TestCase;

/** ADR-0040: the text is a setting, and its version comes from the text. */
final class ResponsibleDeclarationTest extends TestCase
{
    private static function declaration(mixed $text): ResponsibleDeclaration
    {
        $settings = new Settings();
        $settings->set(GovernanceSettings::DECLARATION_TEXT, $text);
        return ResponsibleDeclaration::from($settings);
    }

    public function testOnlyTheTextThePersonReadIsAccepted(): void
    {
        $read = self::declaration("Declaro:\n1. Uno.")->forForm()['version'];
        $this->assertTrue(self::declaration("Declaro:\n1. Uno.")->accepts($read));
        $changed = self::declaration("Declaro:\n1. Dos.");
        foreach ([$read, '', null, [$read]] as $posted) {
            $this->assertFalse($changed->accepts($posted));
        }
    }

    public function testTheRecordIsTheTextAsShownWithItsVersion(): void
    {
        $declaration = self::declaration("Declaro:\n1. Uno.");
        $form = $declaration->forForm();
        $this->assertSame('<p>Declaro:<br>1. Uno.</p>', $form['html']);
        $this->assertSame(
            "Declaración responsable aceptada ({$form['version']})\nDeclaro:\n1. Uno.",
            $declaration->record()
        );
    }

    /** ADR-0043: shown with its format, recorded with the same words as plain text. */
    public function testAFormattedTextIsShownCleanAndRecordedPlain(): void
    {
        $html = '<p>Declaro <strong>que</strong>:</p><ol><li>Uno.</li></ol>';
        $declaration = self::declaration($html . '<script>alert(1)</script>');
        $form = $declaration->forForm();
        $this->assertSame($html, $form['html']);
        $this->assertStringEndsWith(")\nDeclaro que:\n1. Uno.", $declaration->record());
        $this->assertTrue(self::declaration($html)->accepts($form['version']));
        $this->assertNull(self::declaration('<p>&nbsp;</p>')->forForm());
    }

    /** Saving the page again from another browser must not make a new version of the same text. */
    public function testTheLineBreaksOfTheBrowserDoNotChangeTheVersion(): void
    {
        $this->assertEquals(self::declaration("a\nb"), self::declaration("a\r\nb\r\n"));
    }

    public function testWithoutATextNothingIsAskedNorRecorded(): void
    {
        foreach ([null, '', " \n ", ['x']] as $text) {
            $declaration = self::declaration($text);
            $this->assertNull($declaration->forForm());
            $this->assertNull($declaration->record());
            $this->assertTrue($declaration->accepts(null));
        }
    }
}
