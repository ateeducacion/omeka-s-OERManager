<?php

declare(strict_types=1);

namespace OERManager\Service\Import;

use OERManager\Media\Ingester\WizardIngester;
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
    /** Service name of the factory `fn (int $ownerId): LotImporter` (module.config.php). */
    /** Redirect hops followed, each checked against the URL policy. */
    private const MAX_REDIRECTS = 3;
    public const FACTORY = 'OERManager\\Service\\Import\\LotImporter\\Factory';

    private const LITERAL_TERMS = ['dcterms:title', 'dcterms:description', 'dcterms:abstract', 'dcterms:language',
        'dcterms:created', 'schema:targetPopulation'];
    private const GOVERNANCE_TERMS = ['dcterms:license', 'dcterms:creator', 'dcterms:publisher',
        'dcterms:rightsHolder'];
    private const CURRICULUM = ['lrmi:educationalLevel' => 'cur:Curso', 'schema:about' => 'cur:MateriaCurso'];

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
        private readonly ?int $templateId
    ) {
    }

    /**
     * @param array<string,mixed> $parsed LotFile::parse() without file-level errors
     * @param array{site:int, contributor:string, policy:LotUrlPolicy, maxBytes:int, dryRun:bool} $options
     * @return array<string,mixed> the `oermanager-lot-result/1` object (spec section 5)
     */
    public function import(array $parsed, array $options): array
    {
        $dryRun = $options['dryRun'];
        $lot = $parsed['lot'];
        $itemSet = $this->lookup->lotItemSetId($lot['key']);
        $rows = [];
        foreach ($parsed['records'] as $record) {
            $row = ['key' => $record['key']];
            if ([] !== $record['errors']) {
                $rows[] = $row + ['outcome' => 'failed', 'reason' => implode(' ', $record['errors'])];
                continue;
            }
            $existing = $this->lookup->existingItemId($record['key']);
            if (null !== $existing) {
                $rows[] = $row + ['outcome' => 'skipped', 'item' => $existing];
                continue;
            }
            $dropped = $record['dropped'];
            $resolved = $this->resolve($record, $dropped);
            $media = $this->screenMedia($record['media'], $options, $dryRun);
            if ($dryRun) {
                $rows[] = $row + ['outcome' => 'would_create', 'dropped' => $dropped,
                    'media' => array_map(static fn (array $m): array => $m['row'], $media)];
                continue;
            }
            if (null === $itemSet) {
                $itemSet = $this->createItemSet($lot);
            }
            $rows[] = $row + $this->create($record, $resolved, $media, $itemSet, $options) + ['dropped' => $dropped];
        }
        return [
            'format' => self::RESULT_FORMAT,
            'lot' => $lot['key'],
            'item_set' => $itemSet,
            'dry_run' => $dryRun,
            'unknown_keys' => $parsed['unknown'],
            'resources' => $rows,
        ];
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
    private function screenMedia(array $media, array $options, bool $dryRun): array
    {
        $out = [];
        foreach ($media as $entry) {
            $row = ['url' => $entry['url'], 'role' => $entry['role']];
            $vetted = $this->vet($entry['url'], $options, $dryRun);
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
     * and capped while reading (LotFetcher::download), and ingests the local copy. A dry run fetches nothing,
     * so it checks only the URL in the file.
     *
     * @param array<string,mixed> $options
     * @return array{url:string}|array{refusal:string}
     */
    private function vet(string $url, array $options, bool $dryRun): array
    {
        $refusal = $options['policy']->refusal($url);
        if (null !== $refusal) {
            return ['refusal' => $refusal];
        }
        if ($dryRun) {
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

    private static function resolveLocation(string $base, string $location): string
    {
        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $location)) {
            return $location;
        }
        $parts = parse_url($base);
        $origin = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '');
        if (str_starts_with($location, '//')) {
            return ($parts['scheme'] ?? 'https') . ':' . $location;
        }
        if (str_starts_with($location, '/')) {
            return $origin . $location;
        }
        $dir = rtrim(str_replace('\\', '/', dirname($parts['path'] ?? '/')), '/');
        return $origin . $dir . '/' . $location;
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
                    $title = $resolved['values']['dcterms:title'][0];
                    $file = $this->fetcher->download($vetted['url'], $options['maxBytes']);
                    try {
                        $thumbnail = $this->fetcher->thumbnail($file, $title, $this->ownerId);
                    } finally {
                        @unlink($file['path']);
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
            $resourceMedia = 0;
            foreach ($media as $medium) {
                if (!$medium['allowed']) {
                    $mediaRows[] = $medium['row'];
                    continue;
                }
                $mediaRow = $this->createMedium($id, $medium['entry'], $options['maxBytes'], $warnings);
                $mediaRows[] = $mediaRow;
                if ('created' === $mediaRow['outcome'] && 'resource' === $medium['entry']['role']) {
                    $resourceMedia++;
                }
            }
            if ([] !== $media && 0 === $resourceMedia) {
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

            return [
                'outcome' => 'created',
                'item' => $id,
                'media' => $mediaRows,
                'blocks_publishing' => $this->publishBlocks($id),
                'warnings' => array_values(array_unique($warnings)),
            ];
        } catch (\Throwable $e) {
            $this->rollback($id, $thumbnail);
            return ['outcome' => 'failed', 'reason' => self::reason($e)];
        }
    }

    /** @return list<string> the codes of the real publish gate (ADR-0028) on the created item */
    private function publishBlocks(int $id): array
    {
        $blocks = [];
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
        if ('scorm' === $entry['kind']) {
            // LearningObjectAdapter only ingests a real HTTP upload (owner decision of 2026-12-18): until it
            // offers a path the command line can use, the package is loaded as a downloadable ZIP.
            $warnings[] = 'scorm_as_zip';
        }
        $token = null;
        try {
            // Downloaded once by the import and ingested from the local copy (no second request).
            $token = $this->fetcher->stage($this->fetcher->download($entry['url'], $maxBytes));
            $data = ['o:item' => ['o:id' => $itemId], 'o:ingester' => WizardIngester::NAME,
                WizardIngester::TOKEN_KEY => $token, 'o:source' => $entry['url']];
            if ('' !== $entry['title']) {
                $data['dcterms:title'] = [$this->literal('dcterms:title', $entry['title'])];
            }
            $medium = (int) $this->api->create('media', $data)->getContent()->id();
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
        $classId = $this->lookup->reaClassId();
        if (null !== $classId) {
            $data['o:resource_class'] = ['o:id' => $classId];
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
