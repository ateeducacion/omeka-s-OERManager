<?php

declare(strict_types=1);

namespace OERManager\Cli;

use OERManager\Form\ConfigForm;
use OERManager\Service\ConfigPayload;
use OERManager\Service\Curriculum\CurriculumTerms;
use OERManager\Service\ReaSite;
use OSC\Extension\Context;
use OSC\Extension\Definition;
use OSC\Extension\Input;

/**
 * Saves settings of the configuration page from a JSON object, such as oer:config-export writes. Each
 * value goes through the page's form validation (for the given settings only), ConfigPayload::write()
 * and ConfigPayload::checkTargets(); unlike the page, a single invalid value saves nothing. Settings
 * the file leaves out keep their value. The LLM API key is not accepted: set it on the page.
 */
class ConfigImportCommand extends AbstractOerCommand
{
    public function configure(Definition $definition): void
    {
        $definition
            ->name('oer:config-import')
            ->description('Import settings of the configuration page from JSON; nothing is saved if one is invalid')
            ->argument('<source>', 'JSON file to read, or - for standard input')
            ->usage('oer:config-import oer-config.json');
    }

    public function execute(Input $input, Context $context): int
    {
        $source = $input->value('source');
        $json = $source === '-' ? $this->readStdin() : @file_get_contents($source);
        if ($json === false) {
            throw new \RuntimeException("Cannot read '{$source}'.");
        }
        $config = json_decode($json, true);
        if (!is_array($config) || ($config !== [] && array_is_list($config))) {
            throw new \InvalidArgumentException('The configuration must be a JSON object of settings.');
        }
        $known = ConfigPayload::read(static fn (string $key, mixed $default = null): mixed => $default);
        $unknown = array_diff_key($config, $known);
        if ($unknown !== []) {
            throw new \InvalidArgumentException('Unknown settings: ' . implode(', ', array_keys($unknown)) . '.');
        }
        if ($config === []) {
            $context->reporter()->warning('No settings to import.');
            return 0;
        }

        // The values as a browser posts them, so the form validates them as on the page.
        $post = [];
        foreach ($config as $key => $value) {
            if (!is_scalar($value) && $value !== null) {
                throw new \InvalidArgumentException("{$key} must be a scalar or null.");
            }
            $post[$key] = is_bool($value) ? ($value ? '1' : '0') : (string) $value;
        }
        $services = $this->services($context);
        $form = $services->get('FormElementManager')->get(ConfigForm::class);
        $form->setValidationGroup(array_keys($post));
        $form->setData($post);
        if (!$form->isValid()) {
            $errors = [];
            foreach ($form->getMessages() as $key => $messages) {
                $errors[] = $key . ': ' . implode(' ', (array) $messages);
            }
            throw new \InvalidArgumentException('Invalid configuration, nothing imported: ' . implode('; ', $errors));
        }

        [$settings, $rejected] = ConfigPayload::checkTargets(
            array_intersect_key(ConfigPayload::write($post), $post),
            $services->get(CurriculumTerms::class),
            $services->get(ReaSite::class)
        );
        if ($rejected !== []) {
            $errors = [];
            foreach ($rejected as $key => $id) {
                $errors[] = "{$key} {$id} is " . ($key === CurriculumTerms::SCHEME_SETTING
                    ? 'not the curriculum item set' : 'not a site');
            }
            throw new \InvalidArgumentException('Nothing imported: ' . implode('; ', $errors) . '.');
        }

        $store = $services->get('Omeka\Settings');
        foreach ($settings as $key => $value) {
            $store->set($key, $value);
        }
        $context->reporter()->success(count($settings) . (count($settings) === 1 ? ' setting' : ' settings')
            . ' imported.');
        return 0;
    }

    protected function readStdin(): string|false
    {
        return stream_get_contents(STDIN);
    }
}
