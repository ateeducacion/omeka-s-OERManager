<?php

declare(strict_types=1);

namespace OERManager\Test\Form;

use OERManager\Form\ConfigForm;
use OERManager\Service\Curriculum\CurriculumSite;
use OERManager\Service\Curriculum\CurriculumTerms;
use OERManager\Service\CurriculumSearch;
use OERManager\Service\GovernanceSettings;
use OERManager\Service\Llm\LlmSettings;
use OERManager\Service\ReaSite;
use PHPUnit\Framework\TestCase;

/** TASK-092: the configuration form chooses by name and stores the id. */
final class ConfigFormTest extends TestCase
{
    private const CHOSEN = [
        CurriculumSearch::AXIS_SETTING,
        CurriculumTerms::SCHEME_SETTING,
        GovernanceSettings::LICENCE_VOCAB_ID,
        GovernanceSettings::RESOURCE_TYPE_VOCAB_ID,
        GovernanceSettings::PUBLISHER_VOCAB_ID,
        GovernanceSettings::REJECT_REASON_VOCAB_ID,
        GovernanceSettings::DISCARD_REASON_VOCAB_ID,
        GovernanceSettings::REA_TEMPLATE_ID,
        ReaSite::SETTING,
        CurriculumSite::SETTING,
        GovernanceSettings::DEFAULT_LICENCE,
    ];

    private function form(): ConfigForm
    {
        $form = new ConfigForm();
        $form->init();
        return $form;
    }

    public function testEveryReferenceIsASearchableDropDown(): void
    {
        $elements = $this->form()->getElements();
        foreach (self::CHOSEN as $name) {
            $this->assertSame('Select', $elements[$name]['type'], $name);
            $this->assertSame('chosen-select', $elements[$name]['attributes']['class'], $name);
            $this->assertTrue(
                $elements[$name]['options']['disable_inarray_validator'],
                "$name: a stored id that is no longer offered must not block saving the rest"
            );
        }
    }

    public function testTheOptionsStartWithTheEmptyChoice(): void
    {
        $form = $this->form();
        $form->offer([ReaSite::SETTING => [1 => 'REA', 2 => 'IES']], [ReaSite::SETTING => 1]);

        $options = $form->get(ReaSite::SETTING)->getValueOptions();
        $this->assertSame(['', 1, 2], array_keys($options));
        $this->assertSame('REA', $options[1]);
    }

    public function testAStoredValueThatIsNotOfferedIsShownAndCanBeSavedAgain(): void
    {
        $form = $this->form();
        $form->offer(
            [ReaSite::SETTING => [1 => 'REA'], GovernanceSettings::LICENCE_VOCAB_ID => null],
            [ReaSite::SETTING => '99', GovernanceSettings::LICENCE_VOCAB_ID => 2]
        );

        foreach ([ReaSite::SETTING => '99', GovernanceSettings::LICENCE_VOCAB_ID => '2'] as $name => $id) {
            $group = $form->get($name)->getValueOptions()['stored'];
            $this->assertSame([$id => $id], array_map('strval', $group['options']), $name);
            $this->assertSame(ConfigForm::NOT_OFFERED, $group['label']);
        }
    }

    public function testNothingStoredAddsNoGroup(): void
    {
        $form = $this->form();
        $form->offer([ReaSite::SETTING => [1 => 'REA']], [ReaSite::SETTING => null]);
        $this->assertArrayNotHasKey('stored', $form->get(ReaSite::SETTING)->getValueOptions());
    }

    /** The key is stored as written: the help must not promise an encryption that no code does. */
    public function testTheApiKeyHelpIsTrue(): void
    {
        $info = $this->form()->getElements()[LlmSettings::API_KEY]['options']['info'];
        $this->assertStringNotContainsString('Se guarda cifrada', $info);
        $this->assertStringContainsString('sin cifrar', $info);
    }

    /** Written for an administrator: no RDF property, class or «type an ID» in what is read. */
    public function testLabelsAndHelpAvoidInternalNames(): void
    {
        foreach ($this->form()->getElements() as $name => $element) {
            $text = ($element['options']['label'] ?? '') . ' ' . ($element['options']['info'] ?? '');
            $this->assertDoesNotMatchRegularExpression(
                '/\b(dcterms|lrmi|schema|cur):|\bID del\b|\(id\)|DefinedTermSet|resource_template/',
                $text,
                $name
            );
            if ('csrf' !== $name) {
                $this->assertNotSame('', trim($element['options']['info'] ?? ''), "$name has help");
            }
        }
    }
}
