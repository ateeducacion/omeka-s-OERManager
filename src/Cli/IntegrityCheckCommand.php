<?php

declare(strict_types=1);

namespace OERManager\Cli;

use OERManager\Job\ResyncDerivedValues;
use OERManager\Service\IntegrityChecker;
use OERManager\Service\IntegrityResult;
use OSC\Extension\Context;
use OSC\Extension\Definition;
use OSC\Extension\Input;
use OSC\Extension\OutputFormat;

/**
 * The integrity check of the master view's column and the item drawer (IntegrityChecker), with the
 * live-link rule on, over every lrmi:LearningResource item or one item.
 */
final class IntegrityCheckCommand extends AbstractOerCommand
{
    public function configure(Definition $definition): void
    {
        $definition
            ->name('oer:integrity-check')
            ->description('Check the RDF integrity of every REA, or of one item; exit 1 when one has errors')
            ->option('--item <id>', 'Numeric ID of the only item to check')
            ->usage('oer:integrity-check --csv > integrity.csv')
            ->usage('oer:integrity-check --item 42')
            ->outputFormats(OutputFormat::Table, OutputFormat::Json, OutputFormat::Csv);
    }

    public function execute(Input $input, Context $context): int
    {
        $services = $this->services($context);
        $item = $input->value('item');
        $ids = $item === null ? ResyncDerivedValues::reaIds($services) : [self::parseId($item, 'Item')];
        if ($ids === null) {
            $context->reporter()->warning('No lrmi:LearningResource class: nothing to check.');
            $context->output()->formatted([], OutputFormat::Table);
            return 0;
        }

        $checker = $services->get(IntegrityChecker::class);
        $api = $context->omeka()->getApi();
        $rows = [];
        $count = [IntegrityResult::STATUS_ERROR => 0, IntegrityResult::STATUS_WARNING => 0];
        foreach ($ids as $id) {
            $rea = $api->read('items', $id)->getContent();
            $result = $checker->check($rea, true);
            if ($result->isOk()) {
                continue;
            }
            $count[$result->getStatus()]++;
            foreach ($result->getIssues() as $issue) {
                $rows[] = ['id' => $id, 'title' => (string) $rea->displayTitle(), 'status' => $result->getStatus(),
                    'severity' => $issue['severity'], 'code' => $issue['code'], 'field' => $issue['field'],
                    'message' => $issue['message']];
            }
        }

        $context->output()->formatted($rows, OutputFormat::Table);
        $checked = count($ids) . ' REA checked: ';
        if ($rows === []) {
            $context->reporter()->success($checked . 'no issues.');
            return 0;
        }
        $context->reporter()->warning(sprintf(
            '%s%d with errors, %d with warnings.',
            $checked,
            $count[IntegrityResult::STATUS_ERROR],
            $count[IntegrityResult::STATUS_WARNING]
        ));
        return $count[IntegrityResult::STATUS_ERROR] > 0 ? 1 : 0;
    }
}
