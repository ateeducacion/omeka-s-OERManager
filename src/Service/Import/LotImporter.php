<?php

declare(strict_types=1);

namespace OERManager\Service\Import;

use OERManager\Media\Ingester\WizardIngester;
use OERManager\Permissions\ReaAcl;
use OERManager\Service\Curation\CurationWriter;
use OERManager\Service\Governance\IntegrityPolicy;
use OERManager\Service\GovernanceService;
use OERManager\Service\IntegrityChecker;
use OERManager\Service\RecatalogService;
use OERManager\Service\Workflow\WorkflowService;
use Omeka\Api\Exception\ValidationException;
use Omeka\Api\Manager as ApiManager;

/**
 * TASK-072: imports a lot read by LotFile (spec of 2026-12-18) through the module's own services, in the
 * order the wizard uses (ReaWizardSave): the item, private, in its site and in the lot's item set; the
 * governance fields (GovernanceService, with their curation event); the declared anchoring and axes
 * (RecatalogService); the media; the REA template when the item meets it; then «Proponer»
 * (WorkflowService). The file never sets status, visibility, owner or site.
 *
 * Nothing is invented: a value the catalogue cannot resolve is dropped and reported. A record whose key
 * is already in the catalogue is skipped. A failure after the item exists deletes what this record
 * created. Media are refused one by one (URL policy, size) without failing the record.
 */
class LotImporter
{
    public const RESULT_FORMAT = 'oermanager-lot-result/1';
    /** Media ingester of the LearningObjectAdapter module, which unpacks a SCORM package and renders it. */
    private const SCORM_INGESTER = 'LearningObject';
    /**
     * A guard against a runaway download, not a rule about resources: the migration loads packages over
     * 100 MB as downloadable files (spec addendum 7). 1 GB is also what the ExeLearning module extracts.
     */
    public const DEFAULT_MAX_MB = 1024;
    /** Roles that may own and propose an imported REA. */
    public const OWNER_ROLES = [ReaAcl::CURATOR, 'global_admin'];
    /** Redirect hops followed, each checked against the URL policy. */
    private const MAX_REDIRECTS = 3;
    /** Service name of the factory `fn (int $ownerId): LotImporter` (module.config.php). */
    public const FACTORY = 'OERManager\\Service\\Import\\LotImporter\\Factory';

    private const LITERAL_TERMS = ['dcterms:title', 'dcterms:description', 'dcterms:abstract', 'dcterms:language',
        'dcterms:created', 'schema:targetPopulation'];
    private const GOVERNANCE_TERMS = ['dcterms:license', 'dcterms:creator', 'dcterms:publisher',
        'dcterms:rightsHolder'];
    private const CURRICULUM = ['lrmi:educationalLevel' => 'cur:Curso', 'schema:about' => 'cur:MateriaCurso'];

    /** Read once per lot (code review of PR #141). */
    private ?int $reaClassId = null;

    /**
     * Called with the item id before its report. One process creates the whole lot, so what a web request
     * caches goes stale: the item's media collection (the media are created by their own API calls) and the
     * REA site's members. Without it the first local run (2026-12-21) reported missing_downloadable and
     * missing_rea_site on REA that had both.
     *
     * @var (\Closure(int): void)|null
     */
    private ?\Closure $freshen;

    public function __construct(
        private readonly ApiManager $api,
        private readonly CurationWriter $writer,
        private readonly GovernanceService $governance,
        private readonly RecatalogService $recatalog,
        private readonly WorkflowService $workflow,
        private readonly IntegrityChecker $checker,
        private readonly LotLookup $lookup,
        private readonly LotFetcher $fetcher,
        private readonly int $ownerId,
        private readonly ?int $templateId,
        ?callable $freshen = null
    ) {
        $this->freshen = null === $freshen ? null : \Closure::fromCallable($freshen);
    }

    /**
     * `probe` makes a dry run ask each file's server for its size, as the import does; it still downloads
     * nothing. `shouldStop` is asked before each resource and `onRow` receives its row, how many are done and
     * the total: the job of the «Importar lote» screen uses the three (TASK-118).
     *
     * @param array<string,mixed> $parsed LotFile::parse() without file-level errors
     * @param array{site:int, contributor:string, policy:LotUrlPolicy, maxBytes:int, dryRun:bool, probe?:bool,
     *   shouldStop?:callable():bool, onRow?:callable(array<string,mixed>, int, int):void} $options
     * @return array<string,mixed> the `oermanager-lot-result/1` object (spec section 5)
     */
    public function import(array $parsed, array $options): array
    {
        $lot = $parsed['lot'];
        $this->reaClassId = $this->lookup->reaClassId();
        $itemSet = $this->lookup->lotItemSetId($lot['key']);
        $rows = [];
        $stopped = false;
        foreach ($parsed['records'] as $record) {
            if (isset($options['shouldStop']) && ($options['shouldStop'])()) {
                $stopped = true;
                break;
            }
            $rows[] = $row = ['key' => $record['key']] + $this->record($record, $lot, $itemSet, $options);
            if (isset($options['onRow'])) {
                ($options['onRow'])($row, count($rows), count($parsed['records']));
            }
        }
        return [
            'format' => self::RESULT_FORMAT,
            'lot' => $lot['key'],
            'item_set' => $itemSet,
            'dry_run' => $options['dryRun'],
            'unknown_keys' => $parsed['unknown'],
            'resources' => $rows,
        ] + ($stopped ? ['stopped' => true] : []);
    }

    /**
     * One record of the lot. Creates the lot's item set with the first resource that needs it.
     *
     * @param array<string,mixed> $record
     * @param array{key:string,title:string,description:string} $lot
     * @param array<string,mixed> $options
     * @return array<string,mixed> its row of the report, without the key
     */
    private function record(array $record, array $lot, ?int &$itemSet, array $options): array
    {
        if ([] !== $record['errors']) {
            return ['outcome' => 'failed', 'reason' => implode(' ', $record['errors'])];
        }
        $existing = $this->lookup->existingItemId($record['key']);
        if (null !== $existing) {
            return ['outcome' => 'skipped', 'item' => $existing];
        }
        $dryRun = $options['dryRun'];
        $dropped = $record['dropped'];
        $resolved = $this->resolve($record, $dropped);
        $media = $this->screenMedia($record['media'], $options, $dryRun && !($options['probe'] ?? false));
        if ($dryRun) {
            $row = ['outcome' => 'would_create', 'dropped' => $dropped,
                'media' => array_map(static fn (array $m): array => $m['row'], $media)];
            // The import goes on without a thumbnail it cannot fetch, so this is the moment to say it.
            $probe = $options['probe'] ?? false;
            $thumbnail = $probe ? $record['thumbnail'] : null;
            if (null !== $thumbnail && isset($this->vet($thumbnail, $options, false)['refusal'])) {
                $row['warnings'] = ['thumbnail_refused'];
            }
            return $row;
        }
        if (null === $itemSet) {
            $itemSet = $this->createItemSet($lot);
        }
        return $this->create($record, $resolved, $media, $itemSet, $options) + ['dropped' => $dropped];
    }

    /**
     * Resolves what the catalogue decides: licence, resource type, curriculum terms, axes.
     *
     * @param array<string,mixed> $record
     * @param list<array{field:string,value:string,reason:string}> $dropped
     * @return array{values:array<string,list<string>>, governance:array<string,list<string>>,
     *   alignment:array<string,list<int>>}
     */
    private function resolve(array $record, array &$dropped): array
    {
        $values = $record['values'];
        $licence = $values['dcterms:license'][0] ?? null;
        if (null !== $licence) {
            $uris = $this->lookup->licenceUris();
            if (null === $uris || !in_array($licence, $uris, true)) {
                $dropped[] = ['field' => 'dcterms:license', 'value' => $licence,
                    'reason' => null === $uris ? 'no licence vocabulary configured' : 'not in the licence vocabulary'];
                unset($values['dcterms:license']);
            }
        }
        $type = $values['lrmi:learningResourceType'][0] ?? null;
        if (null !== $type && !in_array($type, $this->lookup->resourceTypes(), true)) {
            $dropped[] = ['field' => 'lrmi:learningResourceType', 'value' => $type,
                'reason' => 'not a term of the resource type vocabulary'];
            unset($values['lrmi:learningResourceType']);
        }

        $alignment = [];
        foreach (self::CURRICULUM as $term => $class) {
            foreach ($values[$term] ?? [] as $identifier) {
                $id = $this->lookup->curriculumId($class, $identifier);
                if (null === $id) {
                    $dropped[] = ['field' => $term, 'value' => $identifier, 'reason' => 'no current cur: term'];
                    continue;
                }
                $alignment[$term][] = $id;
            }
        }
        foreach ($values['dcterms:relation'] ?? [] as $identifier) {
            $id = $this->lookup->axisId($identifier);
            if (null === $id) {
                $dropped[] = ['field' => 'dcterms:relation', 'value' => $identifier, 'reason' => 'no axis term'];
                continue;
            }
            $alignment['dcterms:relation'][] = $id;
        }

        $governance = [];
        foreach (self::GOVERNANCE_TERMS as $term) {
            if ([] !== ($values[$term] ?? [])) {
                $governance[$term] = $values[$term];
            }
        }
        return ['values' => $values, 'governance' => $governance, 'alignment' => $alignment];
    }

    /**
     * @param list<array{url:string,role:string,kind:string,title:string}> $media
     * @param array<string,mixed> $options
     * @return list<array{entry:array<string,string>, allowed:bool, row:array<string,mixed>}>
     */
    private function screenMedia(array $media, array $options, bool $urlOnly): array
    {
        $out = [];
        foreach ($media as $entry) {
            $row = ['url' => $entry['url'], 'role' => $entry['role']];
            $vetted = $this->vet($entry['url'], $options, $urlOnly);
            if (isset($vetted['refusal'])) {
                $out[] = ['entry' => $entry, 'allowed' => false,
                    'row' => $row + ['outcome' => 'refused', 'reason' => $vetted['refusal']]];
                continue;
            }
            $entry['url'] = $vetted['url'];
            $out[] = ['entry' => $entry, 'allowed' => true, 'row' => $row + ['outcome' => 'would_create']];
        }
        return $out;
    }

    /**
     * Security review of 2026-12-18: the URL policy applies to every redirect hop, not only to the URL in the
     * file, and the size must be announced and within the limit, so a server cannot lead the download to
     * another host or past the cap. The import then downloads the final URL itself, once, without redirects
     * and capped while reading (LotFetcher::download), and ingests the local copy. A dry run without
     * `probe` asks nothing outside, so it checks only the URL in the file.
     *
     * @param array<string,mixed> $options
     * @return array{url:string}|array{refusal:string}
     */
    private function vet(string $url, array $options, bool $urlOnly): array
    {
        $refusal = $options['policy']->refusal($url);
        if (null !== $refusal) {
            return ['refusal' => $refusal];
        }
        if ($urlOnly) {
            return ['url' => $url];
        }
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $probe = $this->fetcher->probe($url);
            $status = $probe['status'];
            if ($status >= 300 && $status < 400 && null !== $probe['location'] && '' !== $probe['location']) {
                $url = self::resolveLocation($url, $probe['location']);
                $refusal = $options['policy']->refusal($url);
                if (null !== $refusal) {
                    return ['refusal' => 'redirect: ' . $refusal];
                }
                continue;
            }
            if ($status < 200 || $status >= 300) {
                return ['refusal' => 'HTTP ' . $status];
            }
            if (null === $probe['size']) {
                return ['refusal' => 'size not announced'];
            }
            if ($probe['size'] > $options['maxBytes']) {
                return ['refusal' => 'larger than the limit'];
            }
            return ['url' => $url];
        }
        return ['refusal' => 'too many redirects'];
    }

    /** RFC 3986 section 5.2 reference resolution of a Location header against the URL it answered. */
    public static function resolveLocation(string $base, string $location): string
    {
        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $location)) {
            return $location;
        }
        $b = parse_url($base) ?: [];
        $scheme = ($b['scheme'] ?? 'https') . ':';
        $authority = '//' . ($b['host'] ?? '') . (isset($b['port']) ? ':' . $b['port'] : '');
        if (str_starts_with($location, '//')) {
            return $scheme . $location;
        }
        $r = parse_url('http://x' . (str_starts_with($location, '/') ? '' : '/') . $location) ?: [];
        $rPath = str_starts_with($location, '/') ? ($r['path'] ?? '') : substr($r['path'] ?? '/', 1);
        $query = isset($r['query']) ? '?' . $r['query'] : null;
        $fragment = isset($r['fragment']) ? '#' . $r['fragment'] : '';
        $basePath = $b['path'] ?? '';
        if ('' === $rPath) {
            $path = '' === $basePath ? '/' : $basePath;
            $query ??= isset($b['query']) ? '?' . $b['query'] : '';
        } elseif (str_starts_with($rPath, '/')) {
            $path = self::removeDotSegments($rPath);
        } else {
            $dir = '' === $basePath ? '/' : substr($basePath, 0, (int) strrpos($basePath, '/') + 1);
            $path = self::removeDotSegments($dir . $rPath);
        }
        return $scheme . $authority . $path . ($query ?? '') . $fragment;
    }

    private static function removeDotSegments(string $path): string
    {
        $out = [];
        foreach (explode('/', $path) as $i => $segment) {
            if ('..' === $segment) {
                if (count($out) > 1) {
                    array_pop($out);
                }
            } elseif ('.' !== $segment) {
                $out[] = $segment;
            }
        }
        $result = implode('/', $out);
        if (preg_match('#/\.\.?$#', $path)) {
            $result .= '/';
        }
        return str_starts_with($result, '/') ? $result : '/' . $result;
    }

    /** @param array{key:string,title:string,description:string} $lot */
    private function createItemSet(array $lot): int
    {
        $data = [
            'o:is_public' => false,
            'dcterms:identifier' => [$this->literal('dcterms:identifier', $lot['key'], false)],
            'dcterms:title' => [$this->literal('dcterms:title', $lot['title'])],
        ];
        if ('' !== $lot['description']) {
            $data['dcterms:description'] = [$this->literal('dcterms:description', $lot['description'])];
        }
        return (int) $this->api->create('item_sets', $data)->getContent()->id();
    }

    /**
     * @param array<string,mixed> $record
     * @param array<string,mixed> $resolved
     * @param list<array<string,mixed>> $media
     * @param array<string,mixed> $options
     * @return array<string,mixed>
     */
    private function create(array $record, array $resolved, array $media, int $itemSet, array $options): array
    {
        $contributor = $options['contributor'];
        $warnings = [];
        $thumbnail = null;
        $id = null;
        try {
            if (null !== $record['thumbnail']) {
                $vetted = $this->vet($record['thumbnail'], $options, false);
                if (isset($vetted['url'])) {
                    // Cosmetic: a thumbnail that cannot be fetched or stored never fails the record.
                    try {
                        $file = $this->fetcher->download($vetted['url'], $options['maxBytes']);
                        try {
                            $title = $resolved['values']['dcterms:title'][0];
                            $thumbnail = $this->fetcher->thumbnail($file, $title, $this->ownerId);
                        } finally {
                            @unlink($file['path']);
                        }
                    } catch (\RuntimeException $e) {
                        $warnings[] = 'thumbnail_failed';
                    }
                } else {
                    $warnings[] = 'thumbnail_refused';
                }
            }
            $data = $this->itemData($record['key'], $resolved['values'], $record['links'], $itemSet, $options['site']);
            if (null !== $thumbnail) {
                $data['o:thumbnail'] = ['o:id' => $thumbnail];
            }
            $id = (int) $this->api->create('items', $data)->getContent()->id();

            if ([] !== $resolved['governance']) {
                $governance = $resolved['governance'];
                $result = $this->governance->apply($id, $governance, $contributor, null, false, null, false);
                if (!empty($result['errors'])) {
                    throw new \RuntimeException('governance: ' . json_encode($result['errors']));
                }
            }
            if ([] !== $resolved['alignment']) {
                $this->recatalog->apply($id, $resolved['alignment'], $contributor);
            }

            $mediaRows = [];
            $created = ['resource' => 0, 'gallery' => 0];
            foreach ($media as $medium) {
                if (!$medium['allowed']) {
                    $mediaRows[] = $medium['row'];
                    continue;
                }
                $mediaRow = $this->createMedium($id, $medium['entry'], $options['maxBytes'], $warnings);
                $mediaRows[] = $mediaRow;
                if ('created' === $mediaRow['outcome']) {
                    $created[$medium['entry']['role']]++;
                }
            }
            // Gallery images arrived but none of the resource's files did (none in the lot, or all refused).
            if ($created['gallery'] > 0 && 0 === $created['resource']) {
                $warnings[] = 'only_gallery_media';
            }

            if (null !== $this->templateId) {
                try {
                    $this->writer->commit($id, [], ['o:resource_template' => ['o:id' => $this->templateId]]);
                } catch (ValidationException $e) {
                    $warnings[] = 'template_not_set';
                }
            }

            $proposed = $this->workflow->propose($this->api->read('items', $id)->getContent(), $contributor);
            if (!($proposed['updated'] ?? false)) {
                throw new \RuntimeException('propose: ' . ($proposed['error'] ?? 'invalid_transition'));
            }
        } catch (\Throwable $e) {
            $row = ['outcome' => 'failed', 'reason' => self::reason($e)];
            try {
                $this->rollback($id, $thumbnail);
            } catch (\Throwable $rollback) {
                // Never stop the lot: name what is left so it can be removed by hand.
                $row['reason'] .= ' — rollback failed: ' . self::reason($rollback);
                if (null !== $id) {
                    $row['item'] = $id;
                }
            }
            return $row;
        }

        // Report only, after every write succeeded: a failure here never deletes the REA.
        try {
            $blocks = $this->publishBlocks($id);
        } catch (\Throwable $e) {
            $blocks = null;
            $warnings[] = 'integrity_check_failed';
        }
        return [
            'outcome' => 'created',
            'item' => $id,
            'media' => $mediaRows,
            'blocks_publishing' => $blocks,
            'warnings' => array_values(array_unique($warnings)),
        ];
    }

    /** @return list<string> the codes of the real publish gate (ADR-0028) on the created item */
    private function publishBlocks(int $id): array
    {
        $blocks = [];
        if (null !== $this->freshen) {
            ($this->freshen)($id);
        }
        $item = $this->api->read('items', $id)->getContent();
        foreach ($this->checker->check($item, true)->getIssues() as $issue) {
            $code = (string) ($issue['code'] ?? '');
            if (IntegrityPolicy::blocksPublish($code) && !in_array($code, $blocks, true)) {
                $blocks[] = $code;
            }
        }
        return $blocks;
    }

    /**
     * @param array<string,string> $entry
     * @param list<string> $warnings
     * @return array<string,mixed>
     */
    private function createMedium(int $itemId, array $entry, int $maxBytes, array &$warnings): array
    {
        $row = ['url' => $entry['url'], 'role' => $entry['role']];
        $isScorm = 'scorm' === $entry['kind'];
        if ($isScorm) {
            try {
                return $row + ['outcome' => 'created', 'medium' => $this->createScorm($itemId, $entry)];
            } catch (\Throwable $e) {
                // Module missing or too old, or package refused: the file is still worth loading as a ZIP.
                $row['scorm_reason'] = self::reason($e);
            }
        }
        $token = null;
        try {
            // Downloaded once by the import and ingested from the local copy (no second request).
            $token = $this->fetcher->stage($this->fetcher->download($entry['url'], $maxBytes));
            $data = ['o:item' => ['o:id' => $itemId], 'o:ingester' => WizardIngester::NAME,
                WizardIngester::TOKEN_KEY => $token, 'o:source' => $entry['url']];
            $medium = $this->createMediaEntity($data, $entry['title']);
            if ($isScorm) {
                $warnings[] = 'scorm_as_zip';
            }
            return $row + ['outcome' => 'created', 'medium' => $medium];
        } catch (ValidationException | \RuntimeException $e) {
            return $row + ['outcome' => 'failed', 'reason' => self::reason($e)];
        } finally {
            if (null !== $token) {
                $this->fetcher->unstage($token);
            }
        }
    }

    /**
     * Deploys a package with the LearningObject ingester, by URL (OmekaS-LearningObject#41). The URL has passed
     * vet(), but the ingester downloads it itself with Omeka's Downloader, which follows redirects and has no
     * size cap. Accepted by the owner on 2026-12-25 (spec addendum 8): the hosts are those of --allow-host.
     *
     * @param array<string,string> $entry
     */
    private function createScorm(int $itemId, array $entry): int
    {
        return $this->createMediaEntity(['o:item' => ['o:id' => $itemId], 'o:ingester' => self::SCORM_INGESTER,
            'ingest_url' => $entry['url'], 'o:source' => $entry['url']], $entry['title']);
    }

    /** @param array<string,mixed> $data */
    private function createMediaEntity(array $data, string $title): int
    {
        if ('' !== $title) {
            $data['dcterms:title'] = [$this->literal('dcterms:title', $title)];
        }
        return (int) $this->api->create('media', $data)->getContent()->id();
    }

    /**
     * @param array<string,list<string>> $values
     * @param list<array{url:string,label:string}> $links
     * @return array<string,mixed>
     */
    private function itemData(string $key, array $values, array $links, int $itemSet, int $siteId): array
    {
        $data = [
            'o:is_public' => false,
            'o:site' => [['o:id' => $siteId]],
            'o:item_set' => [['o:id' => $itemSet]],
            'o:owner' => ['o:id' => $this->ownerId],
        ];
        if (null !== $this->reaClassId) {
            $data['o:resource_class'] = ['o:id' => $this->reaClassId];
        }
        foreach (self::LITERAL_TERMS as $term) {
            foreach ($values[$term] ?? [] as $value) {
                $data[$term][] = $this->literal($term, $value);
            }
        }
        $data['dcterms:identifier'][] = $this->literal('dcterms:identifier', $key, false);
        foreach ($values['dcterms:identifier'] ?? [] as $value) {
            $data['dcterms:identifier'][] = $this->literal('dcterms:identifier', $value);
        }
        foreach ($values['dcterms:provenance'] ?? [] as $value) {
            $data['dcterms:provenance'][] = $this->literal('dcterms:provenance', $value, false);
        }
        foreach ($values['lrmi:learningResourceType'] ?? [] as $value) {
            $data['lrmi:learningResourceType'][] = ['type' => $this->lookup->resourceTypeDataType(),
                'property_id' => $this->propertyId('lrmi:learningResourceType'), '@value' => $value,
                'is_public' => true];
        }
        foreach ($links as $link) {
            $value = ['type' => 'uri', 'property_id' => $this->propertyId('schema:url'), '@id' => $link['url']];
            if ('' !== $link['label']) {
                $value['o:label'] = $link['label'];
            }
            $data['schema:url'][] = $value + ['is_public' => true];
        }
        return $data;
    }

    /** @return array{type:string,property_id:int,'@value':string,is_public:bool} */
    private function literal(string $term, string $value, bool $public = true): array
    {
        return ['type' => 'literal', 'property_id' => $this->propertyId($term), '@value' => $value,
            'is_public' => $public];
    }

    private function propertyId(string $term): int
    {
        $id = $this->writer->propertyId($term);
        if (null === $id) {
            throw new \RuntimeException("The property {$term} does not exist in this installation.");
        }
        return $id;
    }

    private function rollback(?int $itemId, ?int $assetId): void
    {
        try {
            if (null !== $itemId) {
                $this->api->delete('items', $itemId);
            }
        } finally {
            if (null !== $assetId) {
                $this->fetcher->deleteAsset($assetId);
            }
        }
    }

    private static function reason(\Throwable $e): string
    {
        if ($e instanceof ValidationException) {
            $messages = [];
            $errors = (array) $e->getErrorStore()->getErrors();
            array_walk_recursive($errors, static function ($message) use (&$messages): void {
                $messages[] = (string) $message;
            });
            if ([] !== $messages) {
                return implode(' ', $messages);
            }
        }
        return $e->getMessage();
    }
}
