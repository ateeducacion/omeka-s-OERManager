<?php

declare(strict_types=1);

namespace OERManager\Service\Workflow;

use OERManager\Service\Governance\GovernanceFields;

/**
 * Who may change `curation:status`/`curation:note` on a REA (security reviews
 * of TASK-067). They are plain values, so anyone with item update — a
 * `rea_proponente` inherits it from `site_editor` — could otherwise write
 * «Publicado» by hand, make the values public again, reorder them (the module
 * reads the FIRST status) or forge the annotation that records who published
 * and when (ADR-0023 §2).
 *
 * Accepted changes come only from WorkflowService, inside WorkflowScope for
 * that item, or from `global_admin`, who loads the initial import (TASK-072). Nobody may leave a
 * REA with more than one status. Unchanged values always pass: the native
 * form resubmits the values it shows.
 *
 * «Changed» is decided on a canonical, ORDERED form of every value of both
 * terms — type, text, uri, language, linked resource, visibility and the
 * value annotation's own values — built alike from the database rows
 * (`fromRows()`, ordered by value id like Omeka's `Resource::$values`) and from
 * the hydrated entity (`fromEntityValues()`).
 */
class StatusGuard
{
    public const TERMS = [WorkflowStatus::STATUS_TERM, WorkflowStatus::NOTE_TERM];

    /** Of this term only the records WorkflowService writes are guarded (ADR-0044): the rest is free provenance. */
    public const EVENTS_TERM = 'dcterms:provenance';

    /** The workflow events and the responsible declarations accepted when proposing (ADR-0035). */
    private const RECORD_MARKERS = [WorkflowEvent::MARKER, ResponsibleDeclaration::MARKER];

    /** Every term read for the guard: the two above, the accessibility warning (ADR-0037) and the events. */
    private const GUARDED = [...self::TERMS, GovernanceFields::ACCESSIBILITY, self::EVENTS_TERM];

    /**
     * @param array<string, list<array>> $before term => canonical values in the database
     * @param array<string, list<array>> $after term => canonical values after hydration
     */
    public function rejects(array $before, array $after, bool $isLearningResource, ?string $role, bool $scoped): bool
    {
        if (!$isLearningResource || $scoped) {
            return false;
        }
        $changed = false;
        foreach (self::TERMS as $term) {
            if (($before[$term] ?? []) !== ($after[$term] ?? [])) {
                $changed = true;
            }
        }
        if (!$changed) {
            return false;
        }
        if (count($after[WorkflowStatus::STATUS_TERM] ?? []) > 1) {
            return true;
        }
        return 'global_admin' !== $role;
    }

    /**
     * ADR-0037: the curator's accessibility warning changes only through
     * GovernanceService, which records the event and keeps it private. The
     * property is schema.org's, so the caller asks this only about a REA the
     * module governs.
     *
     * @param array<string, list<array>> $before
     * @param array<string, list<array>> $after
     */
    public function rejectsAccessibility(array $before, array $after, ?string $role, bool $scoped): bool
    {
        $term = GovernanceFields::ACCESSIBILITY;
        return !$scoped && 'global_admin' !== $role && ($before[$term] ?? []) !== ($after[$term] ?? []);
    }

    /**
     * ADR-0044: the record of a transition is written by WorkflowService and by
     * nobody else. Otherwise whoever may edit the item could forge who rejected
     * it and why, or erase it. It does not matter whether the item is a REA:
     * the markers are this module's own, and asking would let someone take the
     * class off, erase the record and put the class back.
     *
     * @param array<string, list<array>> $before
     * @param array<string, list<array>> $after
     */
    public function rejectsEvents(array $before, array $after, ?string $role, bool $scoped): bool
    {
        return !$scoped && 'global_admin' !== $role
            && ($before[self::EVENTS_TERM] ?? []) !== ($after[self::EVENTS_TERM] ?? []);
    }

    /**
     * Whether a canonical value takes part in the comparison. Trimmed, as
     * WorkflowEvent::of() reads it: a marker with spaces is a marker too.
     */
    private static function guards(string $term, array $value): bool
    {
        if (self::EVENTS_TERM !== $term) {
            return true;
        }
        foreach ($value['annotation'] as $annotation) {
            if (
                self::EVENTS_TERM === $annotation['term']
                && in_array(trim($annotation['text']), self::RECORD_MARKERS, true)
            ) {
                return true;
            }
        }
        return false;
    }

    /**
     * One value in canonical form. `$term` is set for annotation values only.
     *
     * @param list<array> $annotation canonical annotation values, in order
     */
    public static function canonical(
        ?string $type,
        ?string $text,
        ?string $uri,
        ?string $lang,
        int|string|null $resourceId,
        bool|int|string|null $isPublic,
        array $annotation = [],
        ?string $term = null
    ): array {
        $value = [
            'type' => (string) $type,
            'text' => (string) $text,
            'uri' => (string) $uri,
            'lang' => (string) $lang,
            'resource' => (int) $resourceId,
            'public' => (bool) $isPublic,
        ];
        if (null !== $term) {
            return ['term' => $term] + $value;
        }
        return $value + ['annotation' => $annotation];
    }

    /**
     * From the `value` rows of the guarded terms (ordered by id, `term` =
     * prefix:local) and the rows of their annotations (`resource_id` = annotation id,
     * `term` = prefix:local, ordered by id).
     *
     * @param list<array<string, mixed>> $rows
     * @param list<array<string, mixed>> $annotationRows
     * @return array<string, list<array>>
     */
    public static function fromRows(array $rows, array $annotationRows): array
    {
        $annotations = [];
        foreach ($annotationRows as $row) {
            $annotations[(int) $row['resource_id']][] = self::canonical(
                $row['type'],
                $row['value'],
                $row['uri'],
                $row['lang'],
                $row['value_resource_id'],
                $row['is_public'],
                [],
                (string) $row['term']
            );
        }
        $out = [];
        foreach ($rows as $row) {
            if (null === ($row['term'] ?? null)) {
                continue;
            }
            $annotationId = (int) ($row['value_annotation_id'] ?? 0);
            $value = self::canonical(
                $row['type'],
                $row['value'],
                $row['uri'],
                $row['lang'],
                $row['value_resource_id'],
                $row['is_public'],
                $annotations[$annotationId] ?? []
            );
            if (self::guards((string) $row['term'], $value)) {
                $out[(string) $row['term']][] = $value;
            }
        }
        return $out;
    }

    /**
     * From the hydrated entity's values (Omeka `Value` entities, duck-typed),
     * in collection order.
     *
     * @param iterable<object> $values
     * @return array<string, list<array>>
     */
    public static function fromEntityValues(iterable $values): array
    {
        $out = [];
        foreach ($values as $value) {
            $term = self::term($value->getProperty());
            if (!in_array($term, self::GUARDED, true)) {
                continue;
            }
            $annotation = [];
            $valueAnnotation = $value->getValueAnnotation();
            foreach ($valueAnnotation ? $valueAnnotation->getValues() : [] as $annotationValue) {
                $annotationTerm = self::term($annotationValue->getProperty());
                $annotation[] = self::canonicalEntity($annotationValue, [], $annotationTerm);
            }
            $canonical = self::canonicalEntity($value, $annotation, null);
            if (self::guards($term, $canonical)) {
                $out[$term][] = $canonical;
            }
        }
        return $out;
    }

    /** `prefix:local` of a property or resource class entity, or null. */
    public static function term(?object $member): ?string
    {
        return $member ? $member->getVocabulary()->getPrefix() . ':' . $member->getLocalName() : null;
    }

    private static function canonicalEntity(object $value, array $annotation, ?string $term): array
    {
        $resource = $value->getValueResource();
        return self::canonical(
            $value->getType(),
            $value->getValue(),
            $value->getUri(),
            $value->getLang(),
            $resource ? $resource->getId() : null,
            $value->isPublic(),
            $annotation,
            $term
        );
    }
}
