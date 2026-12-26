<?php

declare(strict_types=1);

namespace OERManager\Service\Workflow;

use Omeka\Api\Representation\ItemRepresentation;

/**
 * ADR-0044: one private, append-only `dcterms:provenance` value per workflow
 * transition, so the history says who proposed, rejected (and why), proposed
 * again and published. The annotation of `curation:status` cannot: it goes
 * with the next transition (ADR-0035).
 *
 * The marker is its own: undo and the batch jobs read only curation events
 * (ADR-0015), so they never see a transition as something to revert.
 */
final class WorkflowEvent
{
    /** Stable ASCII, never translated. */
    public const MARKER = 'OERManager/workflow-event/1';

    public const VERSION = 1;

    public const PROPOSE = 'propose';
    public const WITHDRAW = 'withdraw';
    public const REJECT = 'reject';
    public const DISCARD = 'discard';
    public const REOPEN = 'reopen';
    public const PUBLISH = 'publish';
    public const UNPUBLISH = 'unpublish';

    /** Readable summary of each action, also for whoever opens the item in Omeka. */
    public const LABELS = [
        self::PROPOSE => 'Propuesto para revisión', // @translate
        self::WITHDRAW => 'Propuesta retirada', // @translate
        self::REJECT => 'Rechazado', // @translate
        self::DISCARD => 'Descartado', // @translate
        self::REOPEN => 'Reabierto', // @translate
        self::PUBLISH => 'Publicado', // @translate
        self::UNPUBLISH => 'Despublicado', // @translate
    ];

    /** Actions that give the REA back with a reason. */
    private const RETURNS = [self::REJECT, self::UNPUBLISH];

    /**
     * `from` and `to` are the raw status, '' without one (Borrador, or public outside the workflow).
     *
     * @return array{v:int,action:string,from:string,to:string,detail:string}
     */
    public static function build(string $action, ?string $from, ?string $to, string $detail = ''): array
    {
        return [
            'v' => self::VERSION,
            'action' => $action,
            'from' => (string) $from,
            'to' => (string) $to,
            'detail' => trim($detail),
        ];
    }

    /** @param array<string,mixed> $payload */
    public static function encode(array $payload): string
    {
        return (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @return array{v:int,action:string,from:string,to:string,detail:string}|null null for anything it cannot read */
    public static function decode(string $json): ?array
    {
        $data = json_decode($json, true);
        if (
            !is_array($data) || self::VERSION !== ($data['v'] ?? null)
            || !is_string($data['action'] ?? null) || !isset(self::LABELS[$data['action']])
        ) {
            return null;
        }
        return [
            'v' => self::VERSION,
            'action' => $data['action'],
            'from' => is_string($data['from'] ?? null) ? $data['from'] : '',
            'to' => is_string($data['to'] ?? null) ? $data['to'] : '',
            'detail' => is_string($data['detail'] ?? null) ? $data['detail'] : '',
        ];
    }

    /** @param array{action:string,detail:string} $payload */
    public static function summary(array $payload): string
    {
        return self::LABELS[$payload['action']] . ('' === $payload['detail'] ? '' : ': ' . $payload['detail']);
    }

    /**
     * The readable transitions of an item, newest first.
     *
     * @return list<array{when:string,contributor:string,summary:string,payload:array{v:int,action:string,from:string,to:string,detail:string}}>
     */
    public static function of(ItemRepresentation $item): array
    {
        $events = [];
        foreach ((array) $item->value('dcterms:provenance', ['all' => true, 'default' => []]) as $value) {
            $annotation = $value->valueAnnotation();
            if (null === $annotation) {
                continue;
            }
            $text = static fn (string $term): string => trim((string) $annotation->value($term)?->value());
            $payload = self::MARKER === $text('dcterms:provenance') ? self::decode($text('dcterms:replaces')) : null;
            if (null === $payload) {
                continue;
            }
            $events[] = [
                'when' => $text('dcterms:modified'),
                'contributor' => $text('dcterms:contributor'),
                'summary' => self::summary($payload),
                'payload' => $payload,
            ];
        }
        // Same stamp format as the curation events: lexical order is chronological.
        usort($events, static fn (array $a, array $b): int => $b['when'] <=> $a['when']);
        return $events;
    }

    /**
     * Who proposed a REA and when, from the annotation of its status, so it
     * also holds for proposals older than these events. Null when the REA is
     * not a proposal or carries no readable date.
     *
     * @return array{contributor:string,when:\DateTimeImmutable,days:int}|null
     */
    public static function waiting(ItemRepresentation $item, \DateTimeImmutable $now): ?array
    {
        $status = $item->value(WorkflowStatus::STATUS_TERM);
        $annotation = $status?->valueAnnotation();
        if (null === $annotation || WorkflowStatus::PROPOSED !== WorkflowStatus::normalize((string) $status->value())) {
            return null;
        }
        try {
            $stamp = trim((string) $annotation->value('dcterms:modified')?->value());
            $when = '' === $stamp ? null : new \DateTimeImmutable($stamp);
        } catch (\Exception) {
            $when = null;
        }
        return null === $when ? null : [
            'contributor' => trim((string) $annotation->value('dcterms:contributor')?->value()),
            'when' => $when,
            'days' => $when > $now ? 0 : (int) $when->diff($now)->days,
        ];
    }

    /**
     * What a curator needs before reviewing a proposal again: when it was last
     * given back and why, and what the proposer answered. Null when it never was.
     *
     * @param list<array{when:string,contributor:string,payload:array<string,string|int>}> $events newest first
     * @return array{when:string,reason:string,reply:string}|null
     */
    public static function lastReturn(array $events): ?array
    {
        $reply = '';
        foreach ($events as $event) {
            $action = $event['payload']['action'];
            if (in_array($action, self::RETURNS, true)) {
                return [
                    'when' => $event['when'],
                    'reason' => (string) $event['payload']['detail'],
                    'reply' => $reply,
                ];
            }
            if (self::PROPOSE === $action && '' === $reply) {
                $reply = (string) $event['payload']['detail'];
            }
        }
        return null;
    }
}
