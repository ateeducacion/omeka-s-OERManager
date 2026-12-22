<?php

declare(strict_types=1);

namespace OERManager\Cli;

use OERManager\Permissions\ReaAcl;
use OERManager\Service\Import\LotFile;
use OERManager\Service\Import\LotImporter;
use OERManager\Service\Import\LotUrlPolicy;
use Omeka\Api\Exception\NotFoundException;
use OSC\Extension\Context;
use OSC\Extension\Definition;
use OSC\Extension\Input;
use OSC\Extension\OutputFormat;

/**
 * TASK-072: imports a migration lot (`oermanager-lot/1`, spec of 2026-12-18) through the module's own
 * workflow. Each record is created private in --site and in the lot's item set, owned by the --as
 * curator, and proposed with a curation event in their name. The result is written next to the lot
 * (lote.json → resultado.json, lote-02.json → resultado-02.json; a dry run adds .dry-run). That file is
 * always the last run's: a rerun keeps the earlier one under its own time (resultado.20261221-103000.json).
 */
class ImportLotCommand extends AbstractOerCommand
{
    /**
     * A guard against a runaway download, not a rule about resources: the migration loads packages over
     * 100 MB as downloadable files (spec addendum 7). 1 GB is also what the ExeLearning module extracts.
     */
    private const DEFAULT_MAX_MB = 1024;
    /** Roles that may own and propose an imported REA. */
    private const ROLES = [ReaAcl::CURATOR, 'global_admin'];

    public function configure(Definition $definition): void
    {
        $definition
            ->name('oer:import-lot')
            ->description('Import a migration lot (oermanager-lot/1) as proposed REA through the module workflow')
            ->argument('<source>', 'The lot file (lote.json)')
            ->option('--site <id>', 'Numeric ID of the site the resources go to')
            ->option('--as <email>', 'Email of the curator who owns the resources and proposes them')
            ->option('--allow-host <hosts>', 'Comma-separated hosts media may come from; .domain allows subdomains')
            ->option('--max-mb <mb>', 'Largest medium to fetch, in MB (default 1024)')
            ->option('--dry-run', 'Validate and resolve everything; fetch and write nothing')
            ->usage('oer:import-lot lote.json --site 7 --as curadora@example.org --allow-host .gobiernodecanarias.org')
            ->usage('oer:import-lot lote-02.json --site 7 --as curadora@example.org --allow-host h.example --dry-run')
            ->outputFormats(OutputFormat::Table, OutputFormat::Json);
    }

    public function execute(Input $input, Context $context): int
    {
        $source = (string) $input->value('source');
        $json = @file_get_contents($source);
        if (false === $json) {
            throw new \RuntimeException("Cannot read '{$source}'.");
        }
        $parsed = LotFile::parse($json);
        if ([] !== $parsed['errors']) {
            $errors = implode(' ', $parsed['errors']);
            throw new \InvalidArgumentException("The lot is not valid, nothing imported: {$errors}");
        }

        $api = $context->omeka()->getApi();
        $siteValue = $input->value('site');
        if (null === $siteValue) {
            throw new \InvalidArgumentException('--site is required.');
        }
        $siteId = self::parseId((string) $siteValue, 'Site');
        try {
            $api->read('sites', $siteId);
        } catch (NotFoundException $e) {
            throw new \InvalidArgumentException("There is no site {$siteId}.");
        }

        $email = $input->value('as');
        if (null === $email || '' === trim((string) $email)) {
            throw new \InvalidArgumentException('--as is required: the email of the curator who proposes the lot.');
        }
        $users = $api->search('users', ['email' => (string) $email, 'limit' => 1])->getContent();
        if ([] === $users) {
            throw new \InvalidArgumentException("No user has the email {$email}.");
        }
        $user = $users[0];
        if (!in_array($user->role(), self::ROLES, true)) {
            throw new \InvalidArgumentException("{$email} must be a curator (rea_curador) or a global administrator.");
        }

        $hosts = array_filter(array_map('trim', explode(',', (string) $input->value('allowHost'))));
        if ([] === $hosts) {
            throw new \InvalidArgumentException('--allow-host is required: the hosts media may be fetched from.');
        }
        $maxMb = $input->value('maxMb') ?? (string) self::DEFAULT_MAX_MB;
        if (!preg_match('/^[1-9]\d{0,4}$/', (string) $maxMb)) {
            throw new \InvalidArgumentException("--max-mb must be a positive whole number, got: '{$maxMb}'.");
        }

        $dryRun = (bool) $input->value('dryRun');
        $factory = $this->services($context)->get(LotImporter::FACTORY);
        $result = $factory((int) $user->id())->import($parsed, [
            'site' => $siteId,
            'contributor' => (string) $user->name(),
            'policy' => new LotUrlPolicy(array_values($hosts)),
            'maxBytes' => (int) $maxMb * 1024 * 1024,
            'dryRun' => $dryRun,
        ]);

        $target = self::resultPath($source, $dryRun);
        $encoded = json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        $kept = $dryRun ? null : self::keepEarlierResult($target);
        if (false === @file_put_contents($target, $encoded . "\n")) {
            throw new \RuntimeException("Failed to write the result to '{$target}'.");
        }

        $rows = [];
        $count = [];
        foreach ($result['resources'] as $row) {
            $count[$row['outcome']] = ($count[$row['outcome']] ?? 0) + 1;
            $rows[] = ['key' => $row['key'], 'outcome' => $row['outcome'], 'item' => $row['item'] ?? '',
                'blocks' => implode(', ', $row['blocks_publishing'] ?? []), 'reason' => $row['reason'] ?? ''];
        }
        $context->output()->formatted($rows, OutputFormat::Table);
        ksort($count);
        $summary = implode(', ', array_map(static fn ($k, $v) => "{$v} {$k}", array_keys($count), $count));
        if ([] !== $result['unknown_keys']) {
            $context->reporter()->warning('Ignored keys: ' . implode(', ', $result['unknown_keys']) . '.');
        }
        if (null !== $kept) {
            $context->reporter()->info("The result of the earlier run is kept in '{$kept}'.");
        }
        $context->reporter()->success(($dryRun ? 'Dry run: ' : '') . "{$summary}. Result written to '{$target}'.");
        return isset($count['failed']) ? 1 : 0;
    }

    /**
     * Renames the result of an earlier run after the time it was written, so the report of the run that
     * created the resources survives a rerun that only skips them. Returns the new path, or null when
     * there was none. A file that cannot be renamed stops here, before it is overwritten.
     */
    private static function keepEarlierResult(string $target): ?string
    {
        if (!is_file($target)) {
            return null;
        }
        $base = substr($target, 0, -strlen('.json')) . '.' . date('Ymd-His', (int) filemtime($target));
        $kept = $base . '.json';
        for ($n = 2; file_exists($kept); $n++) {
            $kept = "{$base}-{$n}.json";
        }
        if (!@rename($target, $kept)) {
            throw new \RuntimeException("Failed to keep the earlier result '{$target}'; it was not overwritten.");
        }
        return $kept;
    }

    /**
     * lote.json → resultado.json; lote-02.json → resultado-02.json; other names get a .resultado.json suffix.
     * A dry run writes .dry-run.json beside it, so it never overwrites the result of a real run.
     */
    private static function resultPath(string $source, bool $dryRun): string
    {
        $dir = dirname($source);
        $name = basename($source, '.json');
        $result = preg_match('/^lote(-.+)?\z/', $name, $m) ? 'resultado' . ($m[1] ?? '') : $name . '.resultado';
        return $dir . DIRECTORY_SEPARATOR . $result . ($dryRun ? '.dry-run' : '') . '.json';
    }
}
