<?php

declare(strict_types=1);

namespace OERManager\Service\Import;

/**
 * TASK-118 (ADR-0054): a lot, or the report of a job, as one opaque string in the arguments of its job:
 * JSON, compressed, in base64. Omeka's own job page prints the arguments without escaping them, so text that
 * comes from a file never goes there in the clear. It also keeps the row of the job small. Pure.
 *
 * To read it outside (`o:args` of `GET /api/jobs/:id`): base64, gzip, JSON.
 */
final class PackedJson
{
    /** @param array<mixed> $data */
    public static function pack(array $data): string
    {
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
            | JSON_THROW_ON_ERROR);
        return base64_encode((string) gzencode($json));
    }

    /** @return array<mixed>|null null when $packed is not what pack() writes */
    public static function unpack(mixed $packed): ?array
    {
        $raw = is_string($packed) && '' !== $packed ? base64_decode($packed, true) : false;
        $json = false === $raw ? false : @gzdecode($raw);
        $data = false === $json ? null : json_decode($json, true);
        return is_array($data) ? $data : null;
    }
}
