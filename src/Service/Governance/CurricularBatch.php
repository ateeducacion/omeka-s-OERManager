<?php

declare(strict_types=1);

namespace OERManager\Service\Governance;

use OERManager\Service\RecatalogService;

/**
 * The curricular fields of a batch (TASK-108, ADR-0048): the themes, and the
 * course with its subjects as ONE field. Pure.
 *
 * Course and subject go together because a subject belongs to a course: filling
 * only the empty one of the two could leave «Matemáticas · 1º ESO» under 3º ESO.
 * For the same reason a batch never touches a REA whose anchoring goes deeper
 * than what it assigns: with knowledge or criteria, or with a subject when the
 * batch only brings the course. Nothing is ever emptied.
 */
final class CurricularBatch
{
    public const THEME = 'dcterms:relation';
    public const COURSE = 'lrmi:educationalLevel';
    public const SUBJECT = 'schema:about';
    public const TERMS = [self::THEME, self::COURSE, self::SUBJECT];

    private const LEAVES = ['lrmi:teaches', 'lrmi:assesses'];

    /** Courses, or subjects, of one batch: a REA rarely has more, and each is read to check it. */
    private const MAX_ANCHORS = 20;

    /** @param array<string,mixed> $raw */
    public static function isCurricular(array $raw): bool
    {
        return [] !== array_intersect(self::TERMS, array_keys($raw));
    }

    /**
     * @param array<string,list<string>> $raw term => ids
     * @return array<string,string> term => error code
     */
    public static function errors(array $raw): array
    {
        $errors = [];
        foreach (self::TERMS as $term) {
            foreach ($raw[$term] ?? [] as $id) {
                if (!ctype_digit($id) || (int) $id <= 0) {
                    $errors[$term] = 'invalid';
                }
            }
            $max = self::THEME === $term ? RecatalogService::MAX_AXES : self::MAX_ANCHORS;
            if (count(array_unique($raw[$term] ?? [])) > $max) {
                $errors[$term] ??= 'too-many-' . (self::THEME === $term ? 'themes' : 'anchors');
            }
        }
        if (isset($raw[self::SUBJECT]) && !isset($raw[self::COURSE])) {
            $errors[self::SUBJECT] ??= 'course-required';
        }
        return $errors;
    }

    /**
     * What makes a batch leave a REA's field alone.
     *
     * `occupied`: with any of these a REA is not empty, so «fill» skips it.
     * `locked`: with any of these not even «replace» writes.
     *
     * @param array<string,mixed> $raw
     * @return array<string,array{occupied:list<string>, locked:list<string>}> by term of the batch
     */
    public static function guards(array $raw): array
    {
        $guards = [];
        if (isset($raw[self::THEME])) {
            $guards[self::THEME] = ['occupied' => [self::THEME], 'locked' => []];
        }
        foreach ([self::COURSE, self::SUBJECT] as $term) {
            if (isset($raw[$term])) {
                $guards[$term] = [
                    'occupied' => [self::COURSE, self::SUBJECT, ...self::LEAVES],
                    'locked' => isset($raw[self::SUBJECT]) ? self::LEAVES : [self::SUBJECT, ...self::LEAVES],
                ];
            }
        }
        return $guards;
    }

    /**
     * The part of the batch one REA takes.
     *
     * @param array<string,list<string>> $raw
     * @param callable(string):bool $has whether the REA has any value of a term
     * @return array{write:array<string,list<string>>, skipped:list<string>}
     */
    public static function forRea(array $raw, bool $onlyEmpty, callable $has): array
    {
        $write = [];
        $skipped = [];
        foreach (self::guards($raw) as $term => $guard) {
            if ([] === array_filter($guard[$onlyEmpty ? 'occupied' : 'locked'], $has)) {
                $write[$term] = $raw[$term];
            } else {
                $skipped[] = $term;
            }
        }
        return ['write' => $write, 'skipped' => $skipped];
    }
}
