<?php

declare(strict_types=1);

namespace OERManager\Cli;

use OERManager\Job\ResyncDerivedValues;
use OERManager\Permissions\ReaAcl;
use OERManager\Service\Axis\AxisMigration;
use OERManager\Service\CurriculumSearch;
use OERManager\Service\RecatalogService;
use OSC\Extension\Context;
use OSC\Extension\Definition;
use OSC\Extension\Input;
use OSC\Extension\OutputFormat;

/**
 * TASK-086: moves the axes of every REA from one vocabulary to another, following a mapping file. It only
 * simulates unless --write is given. The report is written before the first change and again at the end,
 * so --revert works even after a run that was cut short. It never changes the settings.
 */
final class MigrateAxesCommand extends AbstractOerCommand
{
    private const FORMAT = 'oermanager-axis-migration/1';
    private const ROLES = [ReaAcl::CURATOR, 'global_admin'];

    public function configure(Definition $definition): void
    {
        $definition
            ->name('oer:migrate-axes')
            ->description('Move the thematic axes of every REA to another vocabulary; simulates without --write')
            ->argument('<source>', 'The mapping file, or with --revert the report of the migration')
            ->option('--from <id>', 'Item ID of the previous schema:DefinedTermSet')
            ->option('--to <id>', 'Item ID of the new schema:DefinedTermSet')
            ->option('--as <email>', 'Email of the curator who signs the changes')
            ->option('--write', 'Write the changes; without it nothing is written to the catalogue')
            ->option('--revert', 'Give each REA back the axes it had before the migration')
            ->usage('oer:migrate-axes axes.json --from 40260 --to 63895 --as curadora@example.org')
            ->usage('oer:migrate-axes axes.migration-20270110-093000.json --revert --as curadora@example.org')
            ->outputFormats(OutputFormat::Table, OutputFormat::Json);
    }

    public function execute(Input $input, Context $context): int
    {
        $source = (string) $input->value('source');
        $data = json_decode((string) @file_get_contents($source), true);
        if (!is_array($data)) {
            throw new \InvalidArgumentException("'{$source}' is not a readable JSON file.");
        }
        $write = (bool) $input->value('write');
        $contributor = $this->contributor($context, trim((string) $input->value('as')));
        $services = $this->services($context);
        $migration = new AxisMigration($services->get(RecatalogService::class));

        if ($input->value('revert')) {
            if (self::FORMAT !== ($data['format'] ?? null)) {
                throw new \InvalidArgumentException("'{$source}' is not the report of a migration.");
            }
            $from = (int) $data['to'];
            $to = (int) $data['from'];
            $run = static fn (bool $write): array => $migration->revert($data['resources'], $contributor, $write);
        } else {
            $from = self::parseId((string) $input->value('from'), '--from');
            $to = self::parseId((string) $input->value('to'), '--to');
            $plan = $this->plan($context, $from, $to, $data);
            $ids = ResyncDerivedValues::reaIds($services) ?? [];
            $run = static fn (bool $write): array => $migration->run($ids, $plan, $contributor, $write);
        }

        if ($write && $to !== (int) $services->get('Omeka\Settings')->get(CurriculumSearch::AXIS_SETTING)) {
            throw new \InvalidArgumentException('Nothing written: first point ' . CurriculumSearch::AXIS_SETTING
                . " to {$to} in the module configuration. The axes are validated against that set.");
        }

        $suffix = $write ? ($input->value('revert') ? 'revert-' : 'migration-') . date('Ymd-His') : 'dry-run';
        $target = preg_replace('/\.json\z/', '', $source) . ".{$suffix}.json";
        $rows = $run(false);
        self::report($target, $from, $to, $rows);
        if ($write) {
            $rows = $run(true);
            self::report($target, $from, $to, $rows);
        }

        $count = [];
        $table = [];
        foreach ($rows as $row) {
            foreach ([$row['outcome'], ...$row['notes']] as $key) {
                $count[$key] = ($count[$key] ?? 0) + 1;
            }
            if ('unchanged' !== $row['outcome']) {
                $table[] = ['item' => $row['item'], 'before' => implode(', ', $row['before']),
                    'after' => implode(', ', $row['after']), 'outcome' => $row['outcome'],
                    'notes' => implode(', ', $row['notes']), 'error' => $row['error'] ?? ''];
            }
        }
        $context->output()->formatted($table, OutputFormat::Table);
        ksort($count);
        $summary = implode(', ', array_map(static fn ($k, $v) => "{$v} {$k}", array_keys($count), $count));
        $context->reporter()->success(($write ? '' : 'Simulation, nothing written to the catalogue: ')
            . ('' === $summary ? 'no REA' : $summary) . ". Report: '{$target}'.");
        return isset($count['failed']) ? 1 : 0;
    }

    private function contributor(Context $context, string $email): string
    {
        if ('' === $email) {
            throw new \InvalidArgumentException('--as is required: the email of the curator who signs the changes.');
        }
        $users = $context->omeka()->getApi()->search('users', ['email' => $email, 'limit' => 1])->getContent();
        if ([] === $users) {
            throw new \InvalidArgumentException("No user has the email {$email}.");
        }
        if (!in_array($users[0]->role(), self::ROLES, true)) {
            throw new \InvalidArgumentException("{$email} must be a curator (rea_curador) or a global administrator.");
        }
        return (string) $users[0]->name();
    }

    /**
     * @param array<string,mixed> $data
     * @return array<int,int|null>
     */
    private function plan(Context $context, int $from, int $to, array $data): array
    {
        $axes = static fn (int $setId): array => $context->omeka()->getApi()->search('items', ['property' => [
            ['property' => CurriculumSearch::IN_TERMSET_TERM, 'type' => 'res', 'text' => (string) $setId],
        ]])->getContent();
        $previous = [];
        foreach ($axes($from) as $axis) {
            $previous[(int) $axis->id()] = trim((string) $axis->displayTitle());
        }
        $new = [];
        foreach ($axes($to) as $axis) {
            $new[(string) $axis->value('dcterms:identifier')] = (int) $axis->id();
        }
        if ([] === $previous || [] === $new) {
            throw new \InvalidArgumentException('--from and --to must be sets with axes.');
        }
        $plan = AxisMigration::map($previous, $new, $data);
        if ([] !== $plan['errors']) {
            throw new \InvalidArgumentException('The mapping is not complete, nothing done: '
                . implode(' ', $plan['errors']));
        }
        return $plan['map'];
    }

    /** @param list<array<string,mixed>> $rows */
    private static function report(string $target, int $from, int $to, array $rows): void
    {
        $json = json_encode(
            ['format' => self::FORMAT, 'from' => $from, 'to' => $to, 'resources' => $rows],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        );
        if (false === @file_put_contents($target, $json . "\n")) {
            throw new \RuntimeException("Failed to write the report '{$target}'.");
        }
    }
}
