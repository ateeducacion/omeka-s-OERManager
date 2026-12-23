<?php

declare(strict_types=1);

namespace OERManager\Test;

use OERManager\Service\Wizard\ResourceTypeExtensions;
use PHPUnit\Framework\TestCase;

/**
 * The provisional themes and reasons of TASK-083/TASK-086 keep the promises of
 * the brief (T-612): every previous axis has one destination and every term
 * can be found by its identifier.
 */
final class ProvisionalVocabulariesTest extends TestCase
{
    /** @var array<string,mixed> */
    private array $data;

    protected function setUp(): void
    {
        $json = (string) file_get_contents(__DIR__ . '/container/provisional-vocabularies.json');
        $this->data = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
    }

    public function testEveryThemeHasAUniqueIdentifierAndADefinition(): void
    {
        $ids = array_column($this->data['themes'], 'id');
        $this->assertCount(19, $ids);
        $this->assertSame($ids, array_unique($ids));
        foreach ($this->data['themes'] as $theme) {
            $this->assertMatchesRegularExpression('/^tematica:[a-z0-9-]+$/', $theme['id']);
            $this->assertNotSame('', trim($theme['definition']), $theme['id']);
        }
    }

    public function testEachOfThe72PreviousAxesHasExactlyOneDestination(): void
    {
        $previous = array_merge($this->data['retired'], ...array_column($this->data['themes'], 'replaces'));
        $this->assertCount(72, $previous);
        $this->assertSame($previous, array_unique($previous));
    }

    /** ADR-0027: a subject is never left without a theme, and the limit of three holds. */
    public function testASubjectBelongsToOneOrTwoThemes(): void
    {
        $subjects = array_merge(...array_column($this->data['themes'], 'subjects'));
        $this->assertNotSame([], $subjects);
        $this->assertLessThanOrEqual(2, max(array_count_values($subjects)));
    }

    /** ADR-0027 Q4: accessibility is a warning, never a reason. */
    public function testReasonsAreUniqueShortAndLeaveAccessibilityOut(): void
    {
        foreach (['rejectReasons', 'discardReasons'] as $list) {
            $this->assertCount(7, $this->data[$list]);
            $this->assertSame($this->data[$list], array_unique($this->data[$list]));
            $this->assertSame('Otro motivo', end($this->data[$list]));
            $this->assertStringNotContainsStringIgnoringCase('accesib', implode(' ', $this->data[$list]));
        }
    }

    /** TASK-082 (section 3 of the brief): six types, and an extension suggests only one. */
    public function testEachExtensionSuggestsOneOfTheSixTypes(): void
    {
        $names = array_column($this->data['resourceTypes'], 'title');
        $this->assertCount(6, array_unique($names));
        $extensions = array_merge(...array_column($this->data['resourceTypes'], 'extensions'));
        $this->assertSame($extensions, array_unique($extensions));
        $lines = array_map(
            static fn (array $type): string => implode(', ', $type['extensions']) . ' = ' . $type['title'],
            $this->data['resourceTypes']
        );
        $parsed = ResourceTypeExtensions::parse(implode("\n", $lines));
        $this->assertSame([], $parsed['invalid']);
        $this->assertSame($extensions, array_map('strval', array_keys($parsed['map'])));
        $this->assertSame([], ResourceTypeExtensions::unknownTypes($parsed['map'], $names));
    }
}
