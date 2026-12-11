<?php

declare(strict_types=1);

namespace OERManager\Cli;

use Laminas\ServiceManager\ServiceManager;
use OSC\Extension\Command;
use OSC\Extension\Context;

/**
 * Shared helpers of the oer:* commands of omeka-s-cli.
 *
 * The classes in this namespace are loaded only by omeka-s-cli, which provides the OSC\Extension
 * interfaces (omeka-s-contrib/omeka-s-cli-extension) and runs them with administrator rights; the
 * module never loads them in the web interface.
 */
abstract class AbstractOerCommand implements Command
{
    protected function services(Context $context): ServiceManager
    {
        return $context->omeka()->getServiceManager();
    }

    /**
     * @throws \InvalidArgumentException When $id is not a positive integer written in plain digits.
     */
    protected static function parseId(string $id, string $what): int
    {
        $int = preg_match('/^[1-9]\d*$/', $id) ? filter_var($id, FILTER_VALIDATE_INT) : false;
        if ($int === false) {
            throw new \InvalidArgumentException("{$what} ID must be a positive integer, got: '{$id}'.");
        }
        return $int;
    }

    /**
     * Print $text on standard output, or write it to the --output file when one is given.
     */
    protected static function emit(Context $context, ?string $file, string $text, string $what): void
    {
        if ($file === null) {
            $context->output()->raw($text);
            return;
        }
        if (@file_put_contents($file, $text) === false) {
            throw new \RuntimeException("Failed to write {$what} to file '{$file}'.");
        }
        $context->reporter()->success(ucfirst($what) . " written to '{$file}'.");
    }
}
