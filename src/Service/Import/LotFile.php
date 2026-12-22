<?php

declare(strict_types=1);

namespace OERManager\Service\Import;

use OERManager\Service\RecatalogService;

/**
 * TASK-072: reads a migration lot in the `oermanager-lot/1` format (spec of 2026-12-18) as untrusted data.
 * Pure.
 *
 * A problem with the file itself (not JSON, unknown format, bad lot, no resources, too many) refuses the
 * whole lot. A problem with one record fails only that record. Only the contract's keys are read; any
 * other key, the workflow state and visibility included, is ignored and listed once in `unknown`.
 * Nothing is resolved here: vocabularies and curriculum come later (LotImporter).
 */
final class LotFile
{
    public const FORMAT = 'oermanager-lot/1';
    public const MAX_RESOURCES = 500;
    public const MAX_MEDIA = 50;
    public const MAX_AXES = RecatalogService::MAX_AXES;
    private const MAX_TEXT = 10000;
    private const MAX_LIST = 50;
    private const LOT_KEY = '/^[a-z0-9-]{1,64}\z/';
    private const RECORD_KEY = '/^[a-z0-9-]{1,32}:\S{1,200}\z/';
    private const DATE = '/^\d{4}-\d{2}-\d{2}\z/';

    /** One value per record, written as the RDF term of the same name. */
    public const SINGLE_TERMS = [
        'dcterms:title', 'dcterms:description', 'dcterms:abstract', 'dcterms:publisher', 'dcterms:rightsHolder',
        'dcterms:license', 'dcterms:provenance', 'dcterms:language', 'dcterms:created', 'lrmi:learningResourceType',
    ];

    /** Lists of values, written as the RDF term of the same name. */
    public const LIST_TERMS = [
        'dcterms:creator', 'schema:targetPopulation', 'lrmi:educationalLevel', 'schema:about', 'dcterms:relation',
    ];

    private const STRUCTURE = ['key', 'identifiers', 'links', 'thumbnail', 'media'];
    private const ROLES = ['resource', 'gallery'];
    private const KINDS = ['file', 'scorm'];

    /**
     * @return array{
     *   errors: list<string>,
     *   lot: array{key:string,title:string,description:string},
     *   records: list<array{key:string, values:array<string,list<string>>, links:list<array{url:string,label:string}>,
     *     thumbnail:?string, media:list<array{url:string,role:string,kind:string,title:string}>,
     *     errors:list<string>, dropped:list<array{field:string,value:string,reason:string}>}>,
     *   unknown: list<string>
     * }
     */
    public static function parse(string $json): array
    {
        $empty = ['errors' => [], 'lot' => ['key' => '', 'title' => '', 'description' => ''], 'records' => [],
            'unknown' => []];
        $data = json_decode($json, true);
        if (!is_array($data) || array_is_list($data)) {
            return ['errors' => ['The lot must be a JSON object.']] + $empty;
        }
        $errors = [];
        if (($data['format'] ?? null) !== self::FORMAT) {
            $errors[] = 'Unknown format: expected "' . self::FORMAT . '".';
        }
        $lot = is_array($data['lot'] ?? null) ? $data['lot'] : [];
        $lotKey = is_string($lot['key'] ?? null) ? $lot['key'] : '';
        if (!preg_match(self::LOT_KEY, $lotKey)) {
            $errors[] = 'lot.key must be 1 to 64 lowercase letters, digits or hyphens.';
        }
        $lotTitle = self::text($lot['title'] ?? null);
        if ('' === $lotTitle) {
            $errors[] = 'lot.title is required.';
        }
        $resources = $data['resources'] ?? null;
        if (!is_array($resources) || !array_is_list($resources) || [] === $resources) {
            $errors[] = 'resources must be a non-empty list.';
            $resources = [];
        } elseif (count($resources) > self::MAX_RESOURCES) {
            $errors[] = 'resources holds more than ' . self::MAX_RESOURCES . ' records: split the lot.';
        }
        if ($errors) {
            return ['errors' => $errors] + $empty;
        }

        $records = [];
        $unknown = [];
        $seen = [];
        foreach ($resources as $resource) {
            $record = self::record(is_array($resource) ? $resource : [], $unknown);
            if ('' !== $record['key']) {
                if (isset($seen[$record['key']])) {
                    $record['errors'][] = 'Duplicate key in the lot.';
                }
                $seen[$record['key']] = true;
            }
            $records[] = $record;
        }
        $unknown = array_keys($unknown);
        sort($unknown);
        return [
            'errors' => [],
            'lot' => ['key' => $lotKey, 'title' => $lotTitle, 'description' => self::text($lot['description'] ?? null)],
            'records' => $records,
            'unknown' => $unknown,
        ];
    }

    /**
     * @param array<mixed> $resource
     * @param array<string,true> $unknown
     * @return array<string,mixed>
     */
    private static function record(array $resource, array &$unknown): array
    {
        $errors = [];
        $dropped = [];
        $values = [];
        foreach (array_keys($resource) as $name) {
            $name = (string) $name;
            $known = in_array($name, self::STRUCTURE, true) || in_array($name, self::SINGLE_TERMS, true)
                || in_array($name, self::LIST_TERMS, true);
            if (!$known) {
                $unknown['resources[].' . $name] = true;
            }
        }

        $key = is_string($resource['key'] ?? null) ? $resource['key'] : '';
        if (!preg_match(self::RECORD_KEY, $key)) {
            $errors[] = 'key must be "source:id" (for example formidable:1234).';
        }

        foreach (self::SINGLE_TERMS as $term) {
            if (!array_key_exists($term, $resource) || null === $resource[$term]) {
                continue;
            }
            if (!is_string($resource[$term])) {
                $errors[] = "{$term} must be a string.";
                continue;
            }
            $text = self::text($resource[$term]);
            if (mb_strlen(trim($resource[$term])) > self::MAX_TEXT) {
                $dropped[] = ['field' => $term, 'value' => mb_substr($text, 0, 80) . '…',
                    'reason' => 'cut to ' . self::MAX_TEXT . ' characters'];
            }
            if ('' !== $text) {
                $values[$term] = [$text];
            }
        }
        if ([] === ($values['dcterms:title'] ?? [])) {
            $errors[] = 'dcterms:title is required.';
        }
        if (isset($values['dcterms:created']) && !self::isDate($values['dcterms:created'][0])) {
            $errors[] = 'dcterms:created must be a date YYYY-MM-DD.';
        }

        foreach (array_merge(self::LIST_TERMS, ['identifiers']) as $term) {
            if (!array_key_exists($term, $resource) || null === $resource[$term]) {
                continue;
            }
            $list = self::strings($resource[$term]);
            if (null === $list) {
                $errors[] = "{$term} must be a list of strings.";
                continue;
            }
            if (count($list) > self::MAX_LIST) {
                foreach (array_slice($list, self::MAX_LIST) as $value) {
                    $reason = 'more than ' . self::MAX_LIST . ' values';
                    $dropped[] = ['field' => $term, 'value' => $value, 'reason' => $reason];
                }
                $list = array_slice($list, 0, self::MAX_LIST);
            }
            if ('dcterms:relation' === $term && count($list) > self::MAX_AXES) {
                foreach (array_slice($list, self::MAX_AXES) as $value) {
                    $dropped[] = ['field' => $term, 'value' => $value, 'reason' => 'more than three axes'];
                }
                $list = array_slice($list, 0, self::MAX_AXES);
            }
            if ([] !== $list) {
                $values['identifiers' === $term ? 'dcterms:identifier' : $term] = $list;
            }
        }

        $links = [];
        foreach (self::objects($resource['links'] ?? [], 'links', $errors) as $link) {
            $url = self::text($link['url'] ?? null);
            if ('' === $url) {
                $errors[] = 'Every link needs a url.';
                continue;
            }
            // Written as a link the views render as href: only http(s), never javascript: or data: (XSS).
            if (!self::isHttpUrl($url)) {
                $dropped[] = ['field' => 'links', 'value' => $url, 'reason' => 'not an http(s) URL'];
                continue;
            }
            $links[] = ['url' => $url, 'label' => self::text($link['label'] ?? null)];
        }

        $media = [];
        $entries = self::objects($resource['media'] ?? [], 'media', $errors);
        if (count($entries) > self::MAX_MEDIA) {
            $errors[] = 'media holds more than ' . self::MAX_MEDIA . ' entries.';
            $entries = [];
        }
        foreach ($entries as $entry) {
            $url = self::text($entry['url'] ?? null);
            $role = $entry['role'] ?? null;
            $kind = $entry['kind'] ?? 'file';
            if ('' === $url || !in_array($role, self::ROLES, true) || !in_array($kind, self::KINDS, true)) {
                $errors[] = 'Every medium needs a url, a role (resource or gallery) and a kind (file or scorm).';
                continue;
            }
            $title = self::text($entry['title'] ?? null);
            $media[] = ['url' => $url, 'role' => $role, 'kind' => $kind, 'title' => $title];
        }

        $thumbnail = null;
        if (isset($resource['thumbnail'])) {
            if (!is_string($resource['thumbnail'])) {
                $errors[] = 'thumbnail must be a URL.';
            } elseif ('' !== self::text($resource['thumbnail'])) {
                $thumbnail = self::text($resource['thumbnail']);
            }
        }

        return ['key' => $key, 'values' => $values, 'links' => $links, 'thumbnail' => $thumbnail, 'media' => $media,
            'errors' => $errors, 'dropped' => $dropped];
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? trim(mb_substr($value, 0, self::MAX_TEXT)) : '';
    }

    /** @return list<string>|null trimmed, non-empty, unique (the caller caps and reports); null when not a list of strings */
    private static function strings(mixed $value): ?array
    {
        if (!is_array($value) || !array_is_list($value)) {
            return null;
        }
        $out = [];
        foreach ($value as $item) {
            if (!is_string($item)) {
                return null;
            }
            $text = self::text($item);
            if ('' !== $text && !in_array($text, $out, true)) {
                $out[] = $text;
            }
        }
        return $out;
    }

    /**
     * @param list<string> $errors
     * @return list<array<mixed>>
     */
    private static function objects(mixed $value, string $name, array &$errors): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            $errors[] = "{$name} must be a list.";
            return [];
        }
        $out = [];
        foreach ($value as $entry) {
            if (!is_array($entry)) {
                $errors[] = "Every entry of {$name} must be an object.";
                continue;
            }
            $out[] = $entry;
        }
        return $out;
    }

    private static function isHttpUrl(string $url): bool
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        return in_array($scheme, ['http', 'https'], true) && '' !== (string) parse_url($url, PHP_URL_HOST);
    }

    private static function isDate(string $value): bool
    {
        if (!preg_match(self::DATE, $value)) {
            return false;
        }
        [$y, $m, $d] = array_map('intval', explode('-', $value));
        return checkdate($m, $d, $y);
    }
}
