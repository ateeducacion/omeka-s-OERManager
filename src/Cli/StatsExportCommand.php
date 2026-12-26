<?php

declare(strict_types=1);

namespace OERManager\Cli;

use OERManager\Service\Stats\StatsReport;
use OERManager\Service\Stats\YearFilter;
use OSC\Extension\Context;
use OSC\Extension\Definition;
use OSC\Extension\Input;

/**
 * The CSV exports of the statistics page (StatsReport::export()): the same files, from the same query.
 */
final class StatsExportCommand extends AbstractOerCommand
{
    public function configure(Definition $definition): void
    {
        $dimensions = implode('|', StatsReport::DIMENSIONS);
        $definition
            ->name('oer:stats-export')
            ->description('Export one CSV of the statistics page, as its download links do')
            ->option('--type <type>', 'completeness, coverage (stage, course, subject), service (review) or usage')
            ->option('--dimension <name>', "Counts by dimension: {$dimensions}")
            ->option('--cross <name>', 'With --dimension: cross it with this other dimension')
            ->option('--year <year>', 'Only REA created that year (service and usage: what happened that year)')
            ->option('--stage <id>', 'With --type coverage or --dimension materia: only this stage')
            ->option('--course <id>', 'With --dimension materia: only this course')
            ->option('-o --output <file>', 'Write the CSV to this file instead of standard output')
            ->usage('oer:stats-export --type completeness')
            ->usage('oer:stats-export --type service --year 2026')
            ->usage('oer:stats-export --dimension etapa --cross licencia --year 2026 -o etapa-licencia.csv');
    }

    public function execute(Input $input, Context $context): int
    {
        $year = $input->value('year');
        if ($year !== null && YearFilter::parse($year) === null) {
            throw new \InvalidArgumentException("Year must be a year, got: '{$year}'.");
        }
        foreach (['stage' => 'Stage', 'course' => 'Course'] as $name => $what) {
            if ($input->value($name) !== null) {
                self::parseId($input->value($name), $what);
            }
        }
        $query = ['year' => $year, 'type' => $input->value('type'), 'dimension' => $input->value('dimension'),
            'stage' => $input->value('stage'), 'course' => $input->value('course')];
        if ($input->value('cross') !== null) {
            $query['dimension1'] = $query['dimension'];
            $query['dimension2'] = $input->value('cross');
            unset($query['dimension']);
        }

        $export = $this->services($context)->get(StatsReport::class)->export($query);
        if ($export === null) {
            throw new \InvalidArgumentException(sprintf(
                'Choose --type completeness|coverage|service|usage or --dimension %s, '
                    . 'optionally with a different --cross. Usage is counted only when it is turned on.',
                implode('|', StatsReport::DIMENSIONS)
            ));
        }
        self::emit($context, $input->value('output'), $export['csv'], 'statistics CSV');
        return 0;
    }
}
