<?php

declare(strict_types=1);

namespace OERManager\Test\Service;

use OERManager\Service\ConfigChoices;
use OERManager\Service\Curriculum\CurriculumSite;
use OERManager\Service\Curriculum\CurriculumTerms;
use OERManager\Service\CurriculumSearch;
use OERManager\Service\Governance\VocabEntries;
use OERManager\Service\GovernanceSettings;
use OERManager\Service\ReaSite;
use Omeka\Api\Manager;
use Omeka\Api\Response;
use PHPUnit\Framework\TestCase;

/** TASK-092: what each drop-down of the configuration page offers. */
final class ConfigChoicesTest extends TestCase
{
    /** @var array<string, array<int,mixed>> rows by resource; a missing one throws */
    private array $rows = [];
    /** @var list<array<string,string>> */
    private array $licences = [];

    protected function setUp(): void
    {
        $this->rows = [
            'custom_vocabs' => [
                $this->vocab(1, 'Tipos', 'literal'),
                $this->vocab(2, 'Licencias', 'uri'),
                $this->vocab(3, 'Proyectos', 'resource'),
            ],
            'sites' => [5 => 'Mediateca', 6 => 'Mediateca', 7 => 'Zoco', 8 => ''],
            'resource_templates' => [3 => 'REA'],
            'items' => [40 => 'Temáticas'],
            'item_sets' => [],
        ];
    }

    private function vocab(int $id, string $label, string $type): object
    {
        return new class ($id, $label, $type) {
            public function __construct(private int $id, private string $label, private string $type)
            {
            }
            public function id(): int
            {
                return $this->id;
            }
            public function label(): string
            {
                return $this->label;
            }
            public function type(): string
            {
                return $this->type;
            }
        };
    }

    /** @return array<string, array<int|string,string>|null> */
    private function choices(): array
    {
        $api = $this->createMock(Manager::class);
        $api->method('search')->willReturnCallback(function (string $resource): Response {
            if (!isset($this->rows[$resource])) {
                throw new \RuntimeException('no adapter for ' . $resource);
            }
            return new Response($this->rows[$resource]);
        });
        return (new ConfigChoices($api, new VocabEntries(2, fn (int $id): array => $this->licences)))->all();
    }

    public function testEachVocabularyFieldOffersOnlyTheTypesItsReaderUnderstands(): void
    {
        $choices = $this->choices();

        $this->assertSame([2 => 'Licencias'], $choices[GovernanceSettings::LICENCE_VOCAB_ID]);
        $this->assertSame([1 => 'Tipos'], $choices[GovernanceSettings::REJECT_REASON_VOCAB_ID]);
        $this->assertSame([1 => 'Tipos'], $choices[GovernanceSettings::DISCARD_REASON_VOCAB_ID]);
        $this->assertSame([1 => 'Tipos', 2 => 'Licencias'], $choices[GovernanceSettings::PUBLISHER_VOCAB_ID]);
        $this->assertSame(
            [1 => 'Tipos', 2 => 'Licencias', 3 => 'Proyectos'],
            $choices[GovernanceSettings::RESOURCE_TYPE_VOCAB_ID]
        );
    }

    public function testRepeatedOrEmptyNamesCarryTheIdSoTheyCanBeToldApart(): void
    {
        $expected = [5 => 'Mediateca (id 5)', 6 => 'Mediateca (id 6)', 7 => 'Zoco', 8 => '(id 8)'];

        $this->assertSame($expected, $this->choices()[ReaSite::SETTING]);
        $this->assertSame($expected, $this->choices()[CurriculumSite::SETTING]);
    }

    public function testTemplateAndAxesAreOfferedByName(): void
    {
        $this->assertSame([3 => 'REA'], $this->choices()[GovernanceSettings::REA_TEMPLATE_ID]);
        $this->assertSame([40 => 'Temáticas'], $this->choices()[CurriculumSearch::AXIS_SETTING]);
    }

    public function testTheDefaultLicenceIsChosenAmongTheConfiguredVocabulary(): void
    {
        $this->licences = [['uri' => 'https://e.org/by', 'label' => 'CC BY'], ['uri' => 'https://e.org/x']];

        $this->assertSame(
            ['https://e.org/by' => 'CC BY', 'https://e.org/x' => 'https://e.org/x'],
            $this->choices()[GovernanceSettings::DEFAULT_LICENCE]
        );
    }

    public function testAnInactiveCustomVocabLeavesTheOtherListsWorking(): void
    {
        unset($this->rows['custom_vocabs']);
        $choices = $this->choices();

        $this->assertNull($choices[GovernanceSettings::LICENCE_VOCAB_ID], 'null = the list could not be read');
        $this->assertNull($choices[GovernanceSettings::REJECT_REASON_VOCAB_ID]);
        $this->assertSame([3 => 'REA'], $choices[GovernanceSettings::REA_TEMPLATE_ID]);
        $this->assertSame([], $choices[CurriculumTerms::SCHEME_SETTING]);
    }
}
