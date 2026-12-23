<?php

declare(strict_types=1);

namespace OERManager\Service\Wizard;

/**
 * Which file extensions suggest each resource type in the wizard (TASK-082,
 * ADR-0038). Configured as text, one type per line:
 *
 *     pdf, odt, docx = Documento
 *
 * The type is the exact value of the resource type vocabulary, which is what a
 * REA stores; it is never searched for by words. Only the first `=` separates.
 */
final class ResourceTypeExtensions
{
    /**
     * A line that cannot be read is reported and left out whole: a separator
     * missing, an empty side, an extension with other characters, or one that
     * an earlier line already gives to another type.
     *
     * @return array{map: array<string,string>, invalid: list<string>} extension => type
     */
    public static function parse(mixed $raw): array
    {
        $map = [];
        $invalid = [];
        foreach (is_string($raw) ? (preg_split('/\R/u', $raw) ?: []) : [] as $line) {
            $line = trim($line);
            if ('' === $line) {
                continue;
            }
            [$left, $type] = array_map('trim', explode('=', $line, 2)) + [1 => ''];
            $extensions = preg_split('/[\s,;]+/', strtolower($left), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $extensions = array_map(static fn (string $extension): string => ltrim($extension, '.'), $extensions);
            $valid = '' !== $type && [] !== $extensions;
            foreach ($extensions as $extension) {
                $valid = $valid && 1 === preg_match('/^[a-z0-9]{1,10}$/D', $extension)
                    && ($map[$extension] ?? $type) === $type;
            }
            if (!$valid) {
                $invalid[] = $line;
                continue;
            }
            $map += array_fill_keys($extensions, $type);
        }
        return ['map' => $map, 'invalid' => $invalid];
    }

    /**
     * @param array<string,string> $map
     * @param array<string> $vocabulary the values of the resource type vocabulary
     * @return list<string> the types of the map that the vocabulary does not have
     */
    public static function unknownTypes(array $map, array $vocabulary): array
    {
        return array_values(array_unique(array_diff($map, $vocabulary)));
    }
}
