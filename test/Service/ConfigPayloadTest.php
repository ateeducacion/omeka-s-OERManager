<?php

declare(strict_types=1);

namespace OERManager\Test\Service;

use OERManager\Service\ConfigPayload;
use OERManager\Service\CurriculumSearch;
use OERManager\Service\Curriculum\CurriculumTerms;
use OERManager\Service\GovernanceSettings;
use OERManager\Service\Llm\LlmSettings;
use PHPUnit\Framework\TestCase;

/**
 * Mapeo entre los settings y el formulario de configuración (TASK-029).
 *
 * Al mover la configuración al menú lateral, estas ~120 líneas dejaron de vivir
 * en `Module.php` —donde no hay forma de probarlas, porque `getConfigForm()`
 * exige el contenedor de Omeka— y pasaron a una clase pura. Lo que aquí se
 * protege es lo que duele si se rompe: que la clave API nunca se devuelva en
 * claro, que un valor vacío no machaque la clave guardada, y que los defectos
 * de cada campo sigan siendo los mismos que antes del traslado.
 */
final class ConfigPayloadTest extends TestCase
{
    /** @param array<string,mixed> $stored */
    private static function reader(array $stored): callable
    {
        return static fn (string $key, mixed $default = null): mixed => $stored[$key] ?? $default;
    }

    public function testTheApiKeyIsNeverSentBackToTheForm(): void
    {
        $data = ConfigPayload::read(self::reader([LlmSettings::API_KEY => 'sk-secreta']));

        $this->assertArrayNotHasKey(LlmSettings::API_KEY, $data);
        $this->assertNotContains('sk-secreta', $data);
    }

    public function testASavedKeySurvivesSubmittingTheFormWithTheFieldBlank(): void
    {
        // El campo se pinta vacío por ser write-only: si el guardado escribiera
        // ese vacío, abrir la configuración y darle a guardar dejaría el módulo
        // sin credenciales sin que nadie lo hubiera pedido.
        $settings = ConfigPayload::write([LlmSettings::API_KEY => '   ']);

        $this->assertArrayNotHasKey(LlmSettings::API_KEY, $settings);
    }

    /** TASK-082: kept as written, so a line with a mistake can be corrected. */
    public function testTheTypeExtensionsAreKeptAsText(): void
    {
        $key = GovernanceSettings::RESOURCE_TYPE_EXTENSIONS;
        $this->assertSame("pdf = Documento\nmal", ConfigPayload::write([$key => " pdf = Documento\r\nmal\n"])[$key]);
        $this->assertSame('', ConfigPayload::write([$key => ['x']])[$key]);
        $this->assertSame('pdf = A', ConfigPayload::read(self::reader([$key => 'pdf = A']))[$key]);
        $this->assertSame('', ConfigPayload::read(self::reader([]))[$key]);
    }

    public function testTheDeclarationIsKeptAsText(): void
    {
        $key = GovernanceSettings::DECLARATION_TEXT;
        $this->assertSame("Declaro:\n1. Uno.", ConfigPayload::write([$key => " Declaro:\r\n1. Uno.\n"])[$key]);
        $this->assertSame('', ConfigPayload::write([$key => ['x']])[$key]);
        $this->assertSame('<p>Uno</p>', ConfigPayload::write([$key => "<p onclick=\"x\">Uno</p>\r\n"])[$key]);
        $this->assertSame('Declaro', ConfigPayload::read(self::reader([$key => 'Declaro']))[$key]);
        $this->assertSame('', ConfigPayload::read(self::reader([]))[$key]);
    }

    public function testANewKeyIsSaved(): void
    {
        $settings = ConfigPayload::write([LlmSettings::API_KEY => 'sk-nueva']);

        $this->assertSame('sk-nueva', $settings[LlmSettings::API_KEY]);
    }

    public function testReadFillsInTheDefaultsOfAnUnconfiguredModule(): void
    {
        $data = ConfigPayload::read(self::reader([]));

        $this->assertSame(LlmSettings::PROVIDER_ANTHROPIC, $data[LlmSettings::PROVIDER]);
        $this->assertSame(LlmSettings::DEFAULT_CONTENT_TOKEN_CAP, $data[LlmSettings::CONTENT_TOKEN_CAP]);
        $this->assertSame(LlmSettings::DEFAULT_MAX_TOKENS, $data[LlmSettings::MAX_TOKENS]);
        $this->assertSame(LlmSettings::DEFAULT_VISION_MAX_IMAGES, $data[LlmSettings::VISION_MAX_IMAGES]);
        $this->assertSame(LlmSettings::DEFAULT_VISION_MAX_PDF_BYTES, $data[LlmSettings::VISION_MAX_PDF_BYTES]);
    }

    public function testReadCastsTheSwitchesToBooleanSoTheCheckboxesReflectReality(): void
    {
        $data = ConfigPayload::read(self::reader([
            LlmSettings::ENABLED => '1',
            LlmSettings::VISION_ENABLED => '0',
        ]));

        $this->assertTrue($data[LlmSettings::ENABLED]);
        $this->assertFalse($data[LlmSettings::VISION_ENABLED]);
    }

    public function testTheReasonVocabulariesAreSavedAsIds(): void
    {
        $settings = ConfigPayload::write([
            GovernanceSettings::REJECT_REASON_VOCAB_ID => '12',
            GovernanceSettings::DISCARD_REASON_VOCAB_ID => 'no soy un id',
        ]);
        $this->assertSame(12, $settings[GovernanceSettings::REJECT_REASON_VOCAB_ID]);
        $this->assertNull($settings[GovernanceSettings::DISCARD_REASON_VOCAB_ID]);
    }

    public function testReadCoversEveryFieldOfTheForm(): void
    {
        $data = ConfigPayload::read(self::reader([]));

        $expected = array_merge(
            [CurriculumSearch::AXIS_SETTING, CurriculumTerms::SCHEME_SETTING],
            [
                GovernanceSettings::LICENCE_VOCAB_ID,
                GovernanceSettings::RESOURCE_TYPE_VOCAB_ID,
                GovernanceSettings::PUBLISHER_VOCAB_ID,
                GovernanceSettings::REJECT_REASON_VOCAB_ID,
                GovernanceSettings::DISCARD_REASON_VOCAB_ID,
                GovernanceSettings::REA_TEMPLATE_ID,
                GovernanceSettings::DEFAULT_RIGHTS_HOLDER,
                GovernanceSettings::DEFAULT_LICENCE,
                LlmSettings::ENABLED,
                LlmSettings::PROVIDER,
                LlmSettings::BASE_URL,
                LlmSettings::MODEL,
                LlmSettings::CONTENT_TOKEN_CAP,
                LlmSettings::TEMPERATURE,
                LlmSettings::MAX_TOKENS,
                LlmSettings::EXTRACTION_MODEL,
                LlmSettings::VISION_ENABLED,
                LlmSettings::VISION_MAX_IMAGES,
                LlmSettings::VISION_MAX_PDF_BYTES,
                LlmSettings::DECISION_ENABLED,
                LlmSettings::DECISION_MODEL,
                LlmSettings::DECISION_THRESHOLD,
                LlmSettings::DECISION_MAX_TEACHES,
                LlmSettings::DECISION_MAX_ASSESSES,
            ]
        );
        foreach ($expected as $key) {
            $this->assertArrayHasKey($key, $data, "falta $key en el formulario");
        }
    }

    public function testAnUnsetAxisIsStoredAsNullNotAsZero(): void
    {
        // «Sin configurar» tiene que ser null: un 0 sería un id de item válido
        // para el código que luego lo compara.
        $this->assertNull(ConfigPayload::write([CurriculumSearch::AXIS_SETTING => ''])[
            CurriculumSearch::AXIS_SETTING
        ]);
        $this->assertNull(ConfigPayload::write([CurriculumSearch::AXIS_SETTING => '0'])[
            CurriculumSearch::AXIS_SETTING
        ]);
        $this->assertSame(42, ConfigPayload::write([CurriculumSearch::AXIS_SETTING => '42'])[
            CurriculumSearch::AXIS_SETTING
        ]);
    }

    public function testAnUnknownProviderFallsBackInsteadOfBeingStored(): void
    {
        $settings = ConfigPayload::write([LlmSettings::PROVIDER => 'proveedor-inventado']);

        $this->assertSame(LlmSettings::PROVIDER_ANTHROPIC, $settings[LlmSettings::PROVIDER]);
    }

    public function testBothSupportedProvidersAreAccepted(): void
    {
        foreach ([LlmSettings::PROVIDER_ANTHROPIC, LlmSettings::PROVIDER_OPENAI] as $provider) {
            $this->assertSame(
                $provider,
                ConfigPayload::write([LlmSettings::PROVIDER => $provider])[LlmSettings::PROVIDER]
            );
        }
    }

    public function testAnAbsentCheckboxMeansOffNotUnchanged(): void
    {
        // Un checkbox desmarcado no viaja en el POST: si no se interpretara como
        // «apagado», la visión no podría desactivarse nunca desde el formulario.
        $settings = ConfigPayload::write([]);

        $this->assertFalse($settings[LlmSettings::ENABLED]);
        $this->assertFalse($settings[LlmSettings::VISION_ENABLED]);
    }

    public function testZeroedNumbersFallBackToTheirDefault(): void
    {
        $settings = ConfigPayload::write([
            LlmSettings::CONTENT_TOKEN_CAP => '0',
            LlmSettings::VISION_MAX_IMAGES => '0',
        ]);

        $this->assertSame(LlmSettings::DEFAULT_CONTENT_TOKEN_CAP, $settings[LlmSettings::CONTENT_TOKEN_CAP]);
        $this->assertSame(LlmSettings::DEFAULT_VISION_MAX_IMAGES, $settings[LlmSettings::VISION_MAX_IMAGES]);
    }

    public function testAnEmptyTemperatureIsStoredAsEmptySoItIsNotSentToTheProvider(): void
    {
        $this->assertSame('', ConfigPayload::write([LlmSettings::TEMPERATURE => ''])[LlmSettings::TEMPERATURE]);
        $this->assertSame('0.7', ConfigPayload::write([LlmSettings::TEMPERATURE => '0.7'])[
            LlmSettings::TEMPERATURE
        ]);
    }

    public function testTextFieldsAreTrimmed(): void
    {
        $settings = ConfigPayload::write([
            LlmSettings::MODEL => '  claude-opus-5  ',
        ]);

        $this->assertSame('claude-opus-5', $settings[LlmSettings::MODEL]);
    }

    /**
     * TASK-064 (ADR-0022): the curriculum is one item set by id; the dimension
     * literals and the framework value are gone from the form and the payload.
     */
    public function testTheCurriculumIsOneItemSetIdAndLegacySettingsAreGone(): void
    {
        $this->assertNull(ConfigPayload::write([CurriculumTerms::SCHEME_SETTING => ''])[
            CurriculumTerms::SCHEME_SETTING
        ]);
        $this->assertNull(ConfigPayload::write([CurriculumTerms::SCHEME_SETTING => 'abc'])[
            CurriculumTerms::SCHEME_SETTING
        ]);
        $this->assertSame(46259, ConfigPayload::write([CurriculumTerms::SCHEME_SETTING => '46259'])[
            CurriculumTerms::SCHEME_SETTING
        ]);
        $written = ConfigPayload::write(array_fill_keys(ConfigPayload::LEGACY_SETTINGS, 'x'));
        $read = ConfigPayload::read(self::reader([]));
        foreach (ConfigPayload::LEGACY_SETTINGS as $legacy) {
            $this->assertArrayNotHasKey($legacy, $written);
            $this->assertArrayNotHasKey($legacy, $read);
        }
        $this->assertSame([
            'oermanager_type_educationallevel',
            'oermanager_type_about',
            'oermanager_type_teaches',
            'oermanager_type_assesses',
            'oermanager_educational_framework',
        ], ConfigPayload::LEGACY_SETTINGS);
    }

    public function testGovernanceIdsDegradeToNullWhenTheyAreNotUsableIds(): void
    {
        $settings = ConfigPayload::write([
            GovernanceSettings::LICENCE_VOCAB_ID => 'no soy un id',
            GovernanceSettings::REA_TEMPLATE_ID => '7',
        ]);

        $this->assertNull($settings[GovernanceSettings::LICENCE_VOCAB_ID]);
        $this->assertSame(7, $settings[GovernanceSettings::REA_TEMPLATE_ID]);
    }

    public function testWriteCoversEveryFieldOfTheFormExceptTheWriteOnlyKey(): void
    {
        $settings = ConfigPayload::write([]);

        foreach (array_keys(ConfigPayload::read(self::reader([]))) as $key) {
            $this->assertArrayHasKey($key, $settings, "el guardado ignora $key");
        }
        $this->assertArrayNotHasKey(LlmSettings::API_KEY, $settings);
    }

    public function testEveryFieldOfTheFormIsReadAndWritten(): void
    {
        $form = new \OERManager\Form\ConfigForm();
        $form->init();
        $read = ConfigPayload::read(self::reader([]));
        $written = ConfigPayload::write([]);
        foreach (array_keys($form->getElements()) as $name) {
            if (in_array($name, ['csrf', LlmSettings::API_KEY], true)) {
                continue;
            }
            $this->assertArrayHasKey($name, $read, "the form shows $name but read() does not fill it");
            $this->assertArrayHasKey($name, $written, "the form shows $name but write() ignores it");
        }
    }

    /** TASK-062: the Jev decision model is off by default and shows its adopted configuration. */
    public function testTheDecisionModelIsOffByDefaultWithTheAdoptedConfiguration(): void
    {
        $data = ConfigPayload::read(self::reader([]));

        $this->assertFalse($data[LlmSettings::DECISION_ENABLED]);
        $this->assertSame(LlmSettings::DEFAULT_DECISION_MODEL, $data[LlmSettings::DECISION_MODEL]);
        $this->assertSame(0.6, $data[LlmSettings::DECISION_THRESHOLD]);
        $this->assertSame(4, $data[LlmSettings::DECISION_MAX_TEACHES]);
        $this->assertSame(3, $data[LlmSettings::DECISION_MAX_ASSESSES]);
    }

    public function testTheDecisionSettingsAreNormalisedOnSave(): void
    {
        $settings = ConfigPayload::write([
            LlmSettings::DECISION_ENABLED => '1',
            LlmSettings::DECISION_MODEL => '  typesafe/jev-1.13  ',
            LlmSettings::DECISION_THRESHOLD => '0.7',
            LlmSettings::DECISION_MAX_TEACHES => '0',
            LlmSettings::DECISION_MAX_ASSESSES => '5',
        ]);
        $this->assertTrue($settings[LlmSettings::DECISION_ENABLED]);
        $this->assertSame('typesafe/jev-1.13', $settings[LlmSettings::DECISION_MODEL]);
        $this->assertSame(0.7, $settings[LlmSettings::DECISION_THRESHOLD]);
        $this->assertSame(0, $settings[LlmSettings::DECISION_MAX_TEACHES]);
        $this->assertSame(5, $settings[LlmSettings::DECISION_MAX_ASSESSES]);

        $invalid = ConfigPayload::write([
            LlmSettings::DECISION_THRESHOLD => '1.5',
            LlmSettings::DECISION_MAX_TEACHES => '-2',
            LlmSettings::DECISION_MAX_ASSESSES => 'x',
        ]);
        $this->assertFalse($invalid[LlmSettings::DECISION_ENABLED]);
        $this->assertSame('', $invalid[LlmSettings::DECISION_MODEL]);
        $this->assertSame(LlmSettings::DEFAULT_DECISION_THRESHOLD, $invalid[LlmSettings::DECISION_THRESHOLD]);
        $this->assertSame(4, $invalid[LlmSettings::DECISION_MAX_TEACHES]);
        $this->assertSame(3, $invalid[LlmSettings::DECISION_MAX_ASSESSES]);
    }

    /** TASK-068: reasoning and the reranker are off by default and normalised on save. */
    public function testTheReasoningAndRerankerSettingsAreOffByDefaultAndNormalised(): void
    {
        $data = ConfigPayload::read(self::reader([]));
        $this->assertSame('', $data[LlmSettings::REASONING_EFFORT]);
        $this->assertSame('', $data[LlmSettings::RERANK_MODEL]);
        $this->assertSame('', $data[LlmSettings::RERANK_REASONING_EFFORT]);

        $settings = ConfigPayload::write([
            LlmSettings::REASONING_EFFORT => 'MEDIUM',
            LlmSettings::RERANK_MODEL => '  google/gemini-3.7-flash ',
            LlmSettings::RERANK_REASONING_EFFORT => 'low',
        ]);
        $this->assertSame('medium', $settings[LlmSettings::REASONING_EFFORT]);
        $this->assertSame('google/gemini-3.7-flash', $settings[LlmSettings::RERANK_MODEL]);
        $this->assertSame('low', $settings[LlmSettings::RERANK_REASONING_EFFORT]);

        $invalid = ConfigPayload::write([
            LlmSettings::REASONING_EFFORT => 'maximum',
            LlmSettings::RERANK_REASONING_EFFORT => ['low'],
        ]);
        $this->assertSame('', $invalid[LlmSettings::REASONING_EFFORT]);
        $this->assertSame('', $invalid[LlmSettings::RERANK_MODEL]);
        $this->assertSame('', $invalid[LlmSettings::RERANK_REASONING_EFFORT]);
    }

    /** TASK-067: the REA site id round-trips; empty means «not configured». */
    public function testReaSiteSetting(): void
    {
        $this->assertSame(1, ConfigPayload::write([\OERManager\Service\ReaSite::SETTING => '1'])[\OERManager\Service\ReaSite::SETTING]);
        $this->assertNull(ConfigPayload::write([\OERManager\Service\ReaSite::SETTING => ''])[\OERManager\Service\ReaSite::SETTING]);
        $read = ConfigPayload::read(static fn (string $key, $default = null) => \OERManager\Service\ReaSite::SETTING === $key ? 3 : $default);
        $this->assertSame(3, $read[\OERManager\Service\ReaSite::SETTING]);
    }

    /** TASK-069: the «Currículo» site id round-trips; empty means «not configured». */
    public function testCurriculumSiteSetting(): void
    {
        $key = \OERManager\Service\Curriculum\CurriculumSite::SETTING;
        $this->assertSame(4, ConfigPayload::write([$key => '4'])[$key]);
        $this->assertNull(ConfigPayload::write([$key => ''])[$key]);
        $this->assertSame(4, ConfigPayload::read(static fn (string $k, $default = null) => $key === $k ? 4 : $default)[$key]);
    }

    /** TASK-110: off unless ticked, and only valid addresses are kept. */
    public function testTheMailNotices(): void
    {
        $this->assertFalse(ConfigPayload::write([])[GovernanceSettings::MAIL_NOTICES]);
        $this->assertFalse(ConfigPayload::read(self::reader([]))[GovernanceSettings::MAIL_NOTICES]);
        $saved = ConfigPayload::write([
            GovernanceSettings::MAIL_NOTICES => '1',
            GovernanceSettings::MAIL_TEAM => "rea@example.org\r\nnope",
        ]);
        $this->assertTrue($saved[GovernanceSettings::MAIL_NOTICES]);
        $this->assertSame('rea@example.org', $saved[GovernanceSettings::MAIL_TEAM]);
    }
}
