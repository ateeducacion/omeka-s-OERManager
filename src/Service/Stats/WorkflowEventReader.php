<?php

declare(strict_types=1);

namespace OERManager\Service\Stats;

use OERManager\Service\Workflow\WorkflowEvent;

/**
 * Every workflow transition of the catalogue in one query (TASK-111): read
 * through the API, each REA would load its annotations one by one. It returns
 * no names: the figures of the service are not about who did what.
 */
final class WorkflowEventReader
{
    private const SQL = <<<'SQL'
        SELECT v.resource_id AS id, stamp.value AS moment, payload.value AS payload
        FROM value marker
        JOIN property mp ON mp.id = marker.property_id AND mp.local_name = 'provenance'
        JOIN value v ON v.value_annotation_id = marker.resource_id
        JOIN value stamp ON stamp.resource_id = marker.resource_id
        JOIN property sp ON sp.id = stamp.property_id AND sp.local_name = 'modified'
        JOIN value payload ON payload.resource_id = marker.resource_id
        JOIN property pp ON pp.id = payload.property_id AND pp.local_name = 'replaces'
        JOIN vocabulary voc ON voc.id = mp.vocabulary_id AND voc.id = sp.vocabulary_id
            AND voc.id = pp.vocabulary_id AND voc.prefix = 'dcterms'
        WHERE marker.value = ?
        ORDER BY v.resource_id, stamp.value, v.id
        SQL;

    /** @param \Closure(string, list<string>):list<array<string,mixed>> $rows runs a query and returns its rows */
    public function __construct(private readonly \Closure $rows)
    {
    }

    /**
     * Oldest first within each REA.
     *
     * @return array<int, list<array{when:\DateTimeImmutable, action:string, to:string, detail:string}>> by item id
     */
    public function all(): array
    {
        $events = [];
        foreach (($this->rows)(self::SQL, [WorkflowEvent::MARKER]) as $row) {
            $payload = WorkflowEvent::decode((string) $row['payload']);
            try {
                $when = new \DateTimeImmutable((string) $row['moment']);
            } catch (\Exception) {
                continue;
            }
            if (null === $payload || '' === trim((string) $row['moment'])) {
                continue;
            }
            $events[(int) $row['id']][] = [
                'when' => $when,
                'action' => $payload['action'],
                'to' => $payload['to'],
                'detail' => $payload['detail'],
            ];
        }
        return $events;
    }
}
