<?php

declare(strict_types=1);

namespace OERManager\Cli;

use OERManager\Job\ResyncDerivedValues;
use OSC\Extension\Context;
use OSC\Extension\Definition;
use OSC\Extension\Input;
use OSC\Extension\OutputFormat;

/**
 * Job\ResyncDerivedValues run in the foreground: recomputes the stage subject and the REA seal of every
 * REA and writes only the REA that differ, as the «Recalcular» button of the configuration page does.
 */
final class ResyncDerivedCommand extends AbstractOerCommand
{
    public function configure(Definition $definition): void
    {
        $definition
            ->name('oer:resync-derived')
            ->description('Recompute the derived stage subject and REA seal of every REA; exit 1 if one fails')
            ->outputFormats(OutputFormat::Json);
    }

    public function execute(Input $input, Context $context): int
    {
        $reporter = $context->reporter();
        $result = ResyncDerivedValues::resync(
            $this->services($context),
            static fn (): bool => false,
            static function (int $id, \Throwable $e) use ($reporter): void {
                $reporter->error("REA #{$id}: {$e->getMessage()}");
            }
        );
        if ($result === null) {
            $reporter->warning('No lrmi:LearningResource class: nothing to do.');
            $result = ['examined' => 0, 'changed' => 0, 'failed' => 0];
        } else {
            $summary = sprintf(
                '%d REA examined, %d changed, %d failed.',
                $result['examined'],
                $result['changed'],
                $result['failed']
            );
            $result['failed'] > 0 ? $reporter->warning($summary) : $reporter->success($summary);
        }

        if ($context->output()->format(OutputFormat::Table) === OutputFormat::Json) {
            $context->output()->formatted($result);
        }
        return $result['failed'] > 0 ? 1 : 0;
    }
}
