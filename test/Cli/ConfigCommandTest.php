<?php

declare(strict_types=1);

namespace OERManager\Test\Cli;

use OERManager\Cli\ConfigExportCommand;
use OERManager\Cli\ConfigImportCommand;
use OERManager\Form\ConfigForm;
use OERManager\Service\Curriculum\CurriculumSite;
use OERManager\Service\Curriculum\CurriculumTerms;
use OERManager\Service\GovernanceSettings;
use OERManager\Service\Llm\LlmSettings;
use OERManager\Service\ReaSite;
use OERManager\Test\Support\CliHarness;
use Omeka\Settings\Settings;
use PHPUnit\Framework\TestCase;

/** The configuration page's settings (ConfigPayload), exported and imported. */
final class ConfigCommandTest extends TestCase
{
    private Settings $settings;

    /** @var ConfigForm&\PHPUnit\Framework\MockObject\MockObject */
    private ConfigForm $form;

    /** @var string[] */
    private array $files = [];

    protected function setUp(): void
    {
        $this->settings = new Settings();
        $this->form = $this->getMockBuilder(ConfigForm::class)
            ->onlyMethods(['setValidationGroup', 'setData', 'isValid', 'getMessages'])->getMock();
    }

    protected function tearDown(): void
    {
        array_map('unlink', array_filter($this->files, 'is_file'));
    }

    private function cli(): CliHarness
    {
        $terms = $this->createMock(CurriculumTerms::class);
        $terms->method('isScheme')->willReturnCallback(static fn (int $id): bool => 50 === $id);
        $terms->method('detectSchemeId')->willReturn(50);
        $reaSite = $this->createMock(ReaSite::class);
        $reaSite->method('exists')->willReturnCallback(static fn (int $id): bool => 2 === $id);
        $form = $this->form;
        return new CliHarness([
            'Omeka\\Settings' => $this->settings,
            'FormElementManager' => new class ($form) {
                public function __construct(private ConfigForm $form)
                {
                }
                public function get($name)
                {
                    return ConfigForm::class === $name ? $this->form : null;
                }
            },
            CurriculumTerms::class => $terms,
            ReaSite::class => $reaSite,
        ]);
    }

    private function file(string $contents): string
    {
        $file = $this->files[] = tempnam(sys_get_temp_dir(), 'config');
        file_put_contents($file, $contents);
        return $file;
    }

    public function testExportPrintsTheSettingsWithoutTheApiKey(): void
    {
        $this->settings->values = [GovernanceSettings::LICENCE_VOCAB_ID => 12, LlmSettings::API_KEY => 'sk-secret'];
        $cli = $this->cli();

        $this->assertSame(0, $cli->run(new ConfigExportCommand()));
        $config = json_decode($cli->stdout, true);
        $this->assertSame(12, $config[GovernanceSettings::LICENCE_VOCAB_ID]);
        $this->assertArrayNotHasKey(LlmSettings::API_KEY, $config);
        $this->assertStringNotContainsString('sk-secret', $cli->stdout);
        $this->assertSame([], $cli->messages);
    }

    public function testExportWritesAFileThatImportsBack(): void
    {
        $this->settings->values = [GovernanceSettings::LICENCE_VOCAB_ID => 12, ReaSite::SETTING => 2,
            CurriculumTerms::SCHEME_SETTING => 50, LlmSettings::ENABLED => true];
        $file = $this->file('');
        $cli = $this->cli();
        $cli->run(new ConfigExportCommand(), ['output' => $file]);
        $this->assertSame([['success', "Configuration written to '{$file}'."]], $cli->messages);

        $exported = $this->settings->values;
        $this->settings->values = [];
        $this->form->method('isValid')->willReturn(true);
        $this->assertSame(0, $cli->run(new ConfigImportCommand(), ['source' => $file]));
        foreach ($exported as $key => $value) {
            $this->assertSame($value, $this->settings->values[$key], $key);
        }
        $this->assertArrayNotHasKey(LlmSettings::API_KEY, $this->settings->values);
    }

    public function testImportValidatesOnlyTheGivenSettingsWithTheFormAndKeepsTheRest(): void
    {
        $this->settings->values = [LlmSettings::MODEL => 'kept', ReaSite::SETTING => 9];
        $this->form->expects($this->once())->method('setValidationGroup')
            ->with([GovernanceSettings::LICENCE_VOCAB_ID, LlmSettings::VISION_ENABLED]);
        // Sent as a browser would post them.
        $this->form->expects($this->once())->method('setData')
            ->with([GovernanceSettings::LICENCE_VOCAB_ID => '7', LlmSettings::VISION_ENABLED => '0']);
        $this->form->method('isValid')->willReturn(true);
        $cli = $this->cli();

        $json = json_encode([GovernanceSettings::LICENCE_VOCAB_ID => 7, LlmSettings::VISION_ENABLED => false]);
        $this->assertSame(0, $cli->run(new ConfigImportCommand(), ['source' => $this->file($json)]));
        $this->assertSame([LlmSettings::MODEL => 'kept', ReaSite::SETTING => 9,
            GovernanceSettings::LICENCE_VOCAB_ID => 7, LlmSettings::VISION_ENABLED => false], $this->settings->values);
        $this->assertSame([['success', '2 settings imported.']], $cli->messages);
    }

    public function testAnEmptyCurriculumItemSetIsDetected(): void
    {
        $this->form->method('isValid')->willReturn(true);
        $this->cli()->run(new ConfigImportCommand(), [
            'source' => $this->file(json_encode([CurriculumTerms::SCHEME_SETTING => null])),
        ]);
        $this->assertSame([CurriculumTerms::SCHEME_SETTING => 50], $this->settings->values);
    }

    public function testAnInvalidFormSavesNothing(): void
    {
        $this->form->method('isValid')->willReturn(false);
        $this->form->method('getMessages')->willReturn([
            GovernanceSettings::LICENCE_VOCAB_ID => ['notGreaterThanInclusive' => 'The input is less than 1'],
        ]);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'Invalid configuration, nothing imported: ' . GovernanceSettings::LICENCE_VOCAB_ID
            . ': The input is less than 1'
        );
        try {
            $this->cli()->run(new ConfigImportCommand(), [
                'source' => $this->file(json_encode([GovernanceSettings::LICENCE_VOCAB_ID => 0])),
            ]);
        } finally {
            $this->assertSame([], $this->settings->values);
        }
    }

    public function testARejectedSiteOrCurriculumSavesNothing(): void
    {
        $this->form->method('isValid')->willReturn(true);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Nothing imported: ' . CurriculumTerms::SCHEME_SETTING
            . ' 51 is not the curriculum item set; ' . CurriculumSite::SETTING . ' 3 is not a site.');
        try {
            $this->cli()->run(new ConfigImportCommand(), ['source' => $this->file(json_encode([
                CurriculumTerms::SCHEME_SETTING => 51,
                ReaSite::SETTING => 2,
                CurriculumSite::SETTING => 3,
            ]))]);
        } finally {
            $this->assertSame([], $this->settings->values);
        }
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function invalidDocuments(): iterable
    {
        yield 'not json' => ['{nope', 'The configuration must be a JSON object of settings'];
        yield 'a list' => ['[1, 2]', 'The configuration must be a JSON object of settings'];
        yield 'the api key' => ['{"' . LlmSettings::API_KEY . '": "sk"}', 'Unknown settings: ' . LlmSettings::API_KEY];
        yield 'unknown' => ['{"site_title": "x"}', 'Unknown settings: site_title'];
        yield 'nested' => ['{"' . LlmSettings::MODEL . '": ["x"]}', LlmSettings::MODEL . ' must be a scalar or null'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidDocuments')]
    public function testRejectsInvalidDocuments(string $json, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        $this->cli()->run(new ConfigImportCommand(), ['source' => $this->file($json)]);
    }

    public function testImportFromStdin(): void
    {
        $this->form->method('isValid')->willReturn(true);
        $command = new class extends ConfigImportCommand {
            protected function readStdin(): string|false
            {
                return '{"' . LlmSettings::MODEL . '": "m"}';
            }
        };
        $this->assertSame(0, $this->cli()->run($command, ['source' => '-']));
        $this->assertSame([LlmSettings::MODEL => 'm'], $this->settings->values);
    }

    public function testImportMissingFileThrows(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Cannot read '/nonexistent/config.json'.");
        $this->cli()->run(new ConfigImportCommand(), ['source' => '/nonexistent/config.json']);
    }
}
