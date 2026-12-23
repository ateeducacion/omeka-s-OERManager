<?php

declare(strict_types=1);

namespace OERManager\Test;

use OERManager\Service\RecatalogService;
use OERManager\Service\Wizard\ResourceTypeExtensions;
use PHPUnit\Framework\TestCase;

/**
 * The themes of the content team (TASK-086, 2026-12-23) and the provisional
 * reasons and types of TASK-082/TASK-083 keep the promises of the brief
 * (T-612): every previous axis has one destination and every term can be found
 * by its identifier.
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

    /** The content team set the limit of 600 characters. */
    public function testEveryThemeHasAUniqueIdentifierAndADefinition(): void
    {
        $ids = array_column($this->data['themes'], 'id');
        $this->assertCount(18, $ids);
        $this->assertSame($ids, array_unique($ids));
        foreach ($this->data['themes'] as $theme) {
            $this->assertMatchesRegularExpression('/^tematica:[a-z0-9-]+$/', $theme['id']);
            $this->assertNotSame('', trim($theme['definition']), $theme['id']);
            $this->assertLessThanOrEqual(600, mb_strlen($theme['definition']), $theme['id']);
        }
    }

    /** A definition that sends the reader to another theme uses its current name. */
    public function testEveryThemeNamedInADefinitionExists(): void
    {
        $titles = array_column($this->data['themes'], 'title');
        preg_match_all('/«([^»]+)»/u', implode(' ', array_column($this->data['themes'], 'definition')), $named);
        $this->assertNotSame([], $named[1]);
        $this->assertSame([], array_values(array_diff($named[1], $titles)));
    }

    /** The decisions of the final proposal that move previous axes to another theme. */
    public function testEqualityJoinsEmotionsAndSolidarityJoinsValues(): void
    {
        $themes = array_column($this->data['themes'], null, 'id');
        $this->assertArrayNotHasKey('tematica:igualdad-y-educacion-afectivo-sexual', $themes);
        $this->assertContains('Educar para la Igualdad', $themes['tematica:emociones-y-convivencia']['replaces']);
        $this->assertContains('Escuelas solidarias', $themes['tematica:filosofia-y-valores']['replaces']);
    }

    public function testEachOfThe72PreviousAxesHasExactlyOneDestination(): void
    {
        $previous = array_merge($this->data['retired'], ...array_column($this->data['themes'], 'replaces'));
        $this->assertCount(72, $previous);
        $this->assertSame($previous, array_unique($previous));
    }

    /** ADR-0027: a subject is never left without a theme, and the limit of three holds. */
    public function testASubjectBelongsToThreeThemesAtMost(): void
    {
        $subjects = array_merge(...array_column($this->data['themes'], 'subjects'));
        $this->assertNotSame([], $subjects);
        $this->assertLessThanOrEqual(RecatalogService::MAX_AXES, max(array_count_values($subjects)));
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
