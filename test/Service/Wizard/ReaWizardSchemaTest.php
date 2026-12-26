<?php

declare(strict_types=1);

namespace OERManager\Test\Service\Wizard;

use OERManager\Service\Wizard\ReaWizardSchema;
use PHPUnit\Framework\TestCase;

final class ReaWizardSchemaTest extends TestCase
{
    private static function prop(string $term, array $dataTypes = ['literal'], bool $required = false, ?string $alt = null): array
    {
        return ['term' => $term, 'label' => 'L ' . $term, 'alternateLabel' => $alt, 'required' => $required, 'dataTypes' => $dataTypes];
    }

    public function testDataFieldsKeepTheTemplateOrderAndItsLabels(): void
    {
        $schema = ReaWizardSchema::fromTemplate([
            self::prop('dcterms:title', ['literal'], true, 'Título del recurso'),
            self::prop('dcterms:description'),
        ]);
        $this->assertSame(['dcterms:title', 'dcterms:description', 'dcterms:license', 'dcterms:rightsHolder'], array_column($schema['data'], 'term'));
        $this->assertSame('Título del recurso', $schema['data'][0]['label']);
        $this->assertSame('L dcterms:description', $schema['data'][1]['label']);
        $this->assertTrue($schema['data'][0]['required']);
        $this->assertFalse($schema['data'][1]['required']);
    }

    public function testControlsByTermAndDataType(): void
    {
        $schema = ReaWizardSchema::fromTemplate([
            self::prop('dcterms:title'),
            self::prop('dcterms:description'),
            self::prop('lrmi:learningResourceType', ['customvocab:7']),
            self::prop('dcterms:language', ['customvocab:9']),
            self::prop('dcterms:license', ['customvocab:3']),
            self::prop('dcterms:references', ['uri']),
            self::prop('dcterms:creator', ['literal']),
        ]);
        $controls = array_column($schema['data'], 'control', 'term');
        $this->assertSame([
            'dcterms:title' => 'text',
            'dcterms:description' => 'textarea',
            'lrmi:learningResourceType' => 'cards',
            'dcterms:language' => 'select',
            'dcterms:license' => 'licence',
            'dcterms:references' => 'url',
            'dcterms:creator' => 'text',
            'dcterms:rightsHolder' => 'text',
        ], $controls);
        $vocabs = array_column($schema['data'], 'vocabId', 'term');
        $this->assertSame(7, $vocabs['lrmi:learningResourceType']);
        $this->assertSame(9, $vocabs['dcterms:language']);
        $this->assertNull($vocabs['dcterms:title']);
    }

    public function testAnchoringAndMachineTermsAreNeverDataFields(): void
    {
        $this->assertContains('schema:accessibilitySummary', ReaWizardSchema::MACHINE_TERMS);
        $terms = array_merge(ReaWizardSchema::ANCHORING_TERMS, ReaWizardSchema::MACHINE_TERMS);
        $schema = ReaWizardSchema::fromTemplate(array_map(fn (string $t) => self::prop($t), [...$terms, 'dcterms:title']));
        $this->assertSame(['dcterms:title', 'dcterms:license', 'dcterms:rightsHolder'], array_column($schema['data'], 'term'));
        $this->assertSame(ReaWizardSchema::ANCHORING_TERMS, $schema['anchoring']);
    }

    public function testTheTitleAndTheLicenceAreAlwaysThereEvenIfTheTemplateLacksThem(): void
    {
        $schema = ReaWizardSchema::fromTemplate([self::prop('dcterms:description')]);
        $this->assertSame(['dcterms:title', 'dcterms:description', 'dcterms:license', 'dcterms:rightsHolder'], array_column($schema['data'], 'term'));
        $this->assertSame(['text', 'textarea', 'licence', 'text'], array_column($schema['data'], 'control'));
        $this->assertSame(ReaWizardSchema::ANCHORING_TERMS, $schema['anchoring']);
    }

    /** Code review of PR #100: a resource value (the project) cannot be edited as text, so it is not touched. */
    public function testResourceValuedAndLinkTermsAreNeverDataFields(): void
    {
        $schema = ReaWizardSchema::fromTemplate([
            self::prop('dcterms:title'),
            self::prop('schema:isPartOf', ['resource:item']),
            self::prop('dcterms:hasPart', ['resource']),
            self::prop('schema:url', ['uri']),
        ]);
        $this->assertSame(['dcterms:title', 'dcterms:license', 'dcterms:rightsHolder'], array_column($schema['data'], 'term'));
    }

    public function testHelpOnlyForTheKnownTerms(): void
    {
        $schema = ReaWizardSchema::fromTemplate([self::prop('dcterms:title'), self::prop('ex:other')]);
        $this->assertNotSame('', $schema['data'][0]['help']);
        $this->assertSame('', $schema['data'][1]['help']);
    }

    public function testATermListedTwiceIsShownOnce(): void
    {
        $schema = ReaWizardSchema::fromTemplate([self::prop('dcterms:title'), self::prop('dcterms:title')]);
        $this->assertSame(['dcterms:title', 'dcterms:license', 'dcterms:rightsHolder'], array_column($schema['data'], 'term'));
    }

    public function testRequiredTermsAndGovernance(): void
    {
        $schema = ReaWizardSchema::fromTemplate([
            self::prop('dcterms:title', ['literal'], true),
            self::prop('dcterms:license', ['customvocab:3'], true),
            self::prop('lrmi:teaches', ['resource:item'], true),
        ]);
        $this->assertSame(['dcterms:title', 'dcterms:license'], ReaWizardSchema::requiredDataTerms($schema));
        $this->assertTrue(ReaWizardSchema::isGovernance('dcterms:license'));
        $this->assertFalse(ReaWizardSchema::isGovernance('dcterms:title'));
        // TASK-095: the template requires the type, so the item is created with it.
        $this->assertFalse(ReaWizardSchema::isGovernance('lrmi:learningResourceType'));
    }

    public function testVocabularyOptionsForTermsUrisAndItems(): void
    {
        // CustomVocab::listValues(): term => term, uri => label, item id => title.
        $this->assertSame(
            [['value' => 'Vídeo'], ['value' => 'Juego']],
            ReaWizardSchema::vocabOptions('literal', ['Vídeo' => 'Vídeo', 'Juego' => 'Juego'])
        );
        $this->assertSame(
            [['uri' => 'https://example.org/a', 'label' => 'A']],
            ReaWizardSchema::vocabOptions('uri', ['https://example.org/a' => 'A'])
        );
        // An item-set vocabulary («Proyectos», schema:isPartOf): its items, by id (owner's report on PR #100).
        $this->assertSame(
            [['value' => '41371', 'label' => 'Impulsa', 'resource' => 41371], ['value' => '41372', 'label' => 'Radio', 'resource' => 41372]],
            ReaWizardSchema::vocabOptions('resource', [41371 => 'Impulsa', 41372 => 'Radio'])
        );
        $this->assertSame([], ReaWizardSchema::vocabOptions(null, []));
    }

    /** TASK-104: the holder has a place next to the authorship, once, whatever the template says. */
    public function testTheRightsHolderIsAlwaysOfferedNextToTheAuthorship(): void
    {
        $schema = ReaWizardSchema::fromTemplate([self::prop('dcterms:creator'), self::prop('dcterms:license')]);
        $this->assertSame(
            ['dcterms:title', 'dcterms:creator', 'dcterms:rightsHolder', 'dcterms:license'],
            array_column($schema['data'], 'term')
        );
        $own = ReaWizardSchema::fromTemplate([self::prop('dcterms:rightsHolder', ['literal'], true, 'Titular')]);
        $holders = array_filter($own['data'], static fn (array $f): bool => 'dcterms:rightsHolder' === $f['term']);
        $this->assertCount(1, $holders);
        $this->assertSame('Titular', reset($holders)['label']);
        $this->assertTrue(ReaWizardSchema::isGovernance('dcterms:rightsHolder'));
    }

    /** TASK-104: Spanish names for what the vocabularies call in English; the template's own label wins. */
    public function testKnownTermsHaveASpanishNameUnlessTheTemplateGivesOne(): void
    {
        $schema = ReaWizardSchema::fromTemplate([
            self::prop('lrmi:learningResourceType', ['customvocab:7']),
            self::prop('lrmi:educationalRole', ['literal'], false, 'Público'),
        ]);
        $labels = array_column($schema['data'], 'label', 'term');
        $this->assertSame('Tipo de recurso', $labels['lrmi:learningResourceType']);
        $this->assertSame('Público', $labels['lrmi:educationalRole']);
    }
}
