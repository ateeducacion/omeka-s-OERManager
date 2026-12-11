<?php

declare(strict_types=1);

namespace OERManager\Cli;

use OERManager\Service\ConfigPayload;
use OSC\Extension\Context;
use OSC\Extension\Definition;
use OSC\Extension\Input;

/**
 * The settings of the configuration page (ConfigPayload::read()) as a JSON object, in the form
 * oer:config-import takes. Like the page, it never includes the LLM API key.
 */
final class ConfigExportCommand extends AbstractOerCommand
{
    public function configure(Definition $definition): void
    {
        $definition
            ->name('oer:config-export')
            ->description('Export the settings of the configuration page as JSON, without the LLM API key')
            ->option('-o --output <file>', 'Write the configuration to this file instead of standard output')
            ->usage('oer:config-export > oer-config.json');
    }

    public function execute(Input $input, Context $context): int
    {
        $settings = $this->services($context)->get('Omeka\Settings');
        $config = ConfigPayload::read(
            static fn (string $key, mixed $default = null): mixed => $settings->get($key, $default)
        );
        $json = json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
            | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
        self::emit($context, $input->value('output'), $json . PHP_EOL, 'configuration');
        return 0;
    }
}
