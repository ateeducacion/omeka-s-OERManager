<?php

declare(strict_types=1);

namespace OERManager\Service\Workflow;

use Omeka\Api\Representation\ItemRepresentation;

/**
 * What the record of publication of a REA says (TASK-113, ADR-0052): only
 * facts the catalogue holds. Null when the item is not a REA (nothing guards
 * the status of another one), when it is not published through the workflow or
 * when nobody knows since when.
 */
final class PublicationRecord
{
    /** @return array{title:string, creators:list<string>, licence:string, when:\DateTimeImmutable}|null */
    public static function of(ItemRepresentation $item): ?array
    {
        $status = $item->value(WorkflowStatus::STATUS_TERM);
        $isPublished = null !== $status
            && WorkflowStatus::PUBLISHED === WorkflowStatus::normalize((string) $status->value());
        if (!$isPublished || !$item->isPublic() || GovernedRea::CLASS_TERM !== $item->resourceClass()?->term()) {
            return null;
        }
        // The first publication; without events (before ADR-0044), the date of the status.
        $stamp = trim((string) $status->valueAnnotation()?->value('dcterms:modified')?->value());
        foreach (WorkflowEvent::of($item) as $event) {
            if (WorkflowEvent::PUBLISH === $event['payload']['action']) {
                $stamp = $event['when'];
            }
        }
        try {
            $when = '' === $stamp ? null : new \DateTimeImmutable($stamp);
        } catch (\Exception) {
            $when = null;
        }
        if (null === $when) {
            return null;
        }
        $texts = static fn (string $term): array => array_values(array_filter(array_map(
            static fn ($value): string => trim((string) $value->value()) ?: (string) $value->uri(),
            // Public values only: it is a paper to hand over.
            array_filter(
                (array) $item->value($term, ['all' => true, 'default' => []]),
                static fn ($value): bool => (bool) $value->isPublic()
            )
        )));
        return [
            'title' => (string) $item->displayTitle(),
            'creators' => $texts('dcterms:creator'),
            'licence' => implode(', ', $texts('dcterms:license')),
            'when' => $when,
        ];
    }
}
