<?php

declare(strict_types=1);

namespace OERManager\Service\Stats;

use OERManager\Service\Workflow\WorkflowEvent;
use OERManager\Service\Workflow\WorkflowStatus;

/**
 * How the review service works (TASK-111): how long a proposal waits, what is
 * decided, and why it is given back. Pure: it reads the workflow events
 * (ADR-0044), so what happened before they existed is not counted.
 */
final class ServiceFigures
{
    private const DECISIONS = [WorkflowEvent::PUBLISH, WorkflowEvent::REJECT, WorkflowEvent::DISCARD];

    /** Reasons listed one by one; the rest are added up. */
    private const TOP_REASONS = 10;

    /** A free text used as a reason is cut here: the detail belongs in the REA. */
    private const REASON_LEN = 120;

    /**
     * `year` is the year of the decision. `waiting` is always today's.
     *
     * @param array<int, list<array{when:\DateTimeImmutable, action:string, to:string, detail:string}>> $events
     *        oldest first within each REA
     * @return array{
     *     waiting: array{count:int, oldest:?int},
     *     decisions: array{publish:int, reject:int, discard:int, total:int},
     *     days: array{median:?int, p90:?int, measured:int},
     *     firstTime: array{published:int, straight:int},
     *     reasons: list<array{action:string, reason:string, count:int}>
     * }
     */
    public function build(array $events, ?int $year, \DateTimeImmutable $now): array
    {
        $open = [];
        $waits = [];
        $counts = array_fill_keys(self::DECISIONS, 0);
        $published = $straight = 0;
        $reasons = [];
        foreach ($events as $list) {
            $since = null;
            $returned = $wasPublished = false;
            foreach ($list as $event) {
                $action = $event['action'];
                if (in_array($action, self::DECISIONS, true)) {
                    if (null === $year || (int) $event['when']->format('Y') === $year) {
                        $counts[$action]++;
                        if (null !== $since) {
                            $waits[] = self::days($since, $event['when']);
                        }
                        if (WorkflowEvent::PUBLISH === $action && !$wasPublished) {
                            $published++;
                            $straight += $returned ? 0 : 1;
                        }
                        if (WorkflowEvent::PUBLISH !== $action) {
                            $reason = self::reason($event['detail']);
                            $reasons[$action][$reason] = ($reasons[$action][$reason] ?? 0) + 1;
                        }
                    }
                    $returned = $returned || WorkflowEvent::REJECT === $action;
                    $wasPublished = $wasPublished || WorkflowEvent::PUBLISH === $action;
                }
                // Proposed, reopened or unpublished: it waits from now on. Anything else ends the wait.
                $since = WorkflowStatus::PROPOSED === $event['to'] ? $event['when'] : null;
            }
            if (null !== $since) {
                $open[] = self::days($since, $now);
            }
        }
        sort($waits);
        return [
            'waiting' => ['count' => count($open), 'oldest' => [] === $open ? null : max($open)],
            'decisions' => $counts + ['total' => array_sum($counts)],
            'days' => [
                'median' => self::percentile($waits, 0.5),
                'p90' => self::percentile($waits, 0.9),
                'measured' => count($waits),
            ],
            'firstTime' => ['published' => $published, 'straight' => $straight],
            'reasons' => self::top($reasons),
        ];
    }

    /**
     * The same figures as rows of a CSV, with stable names.
     *
     * @param array<string,mixed> $figures what build() returned
     * @return list<array{string, string, int|string}>
     */
    public function toRows(array $figures): array
    {
        $rows = [
            ['en espera ahora', '', $figures['waiting']['count']],
            ['días de la espera más larga', '', $figures['waiting']['oldest'] ?? ''],
            ['publicados', '', $figures['decisions']['publish']],
            ['rechazados', '', $figures['decisions']['reject']],
            ['descartados', '', $figures['decisions']['discard']],
            ['días hasta la decisión (mediana)', '', $figures['days']['median'] ?? ''],
            ['días hasta la decisión (nueve de cada diez)', '', $figures['days']['p90'] ?? ''],
            ['publicados por primera vez', '', $figures['firstTime']['published']],
            ['publicados por primera vez sin rechazo previo', '', $figures['firstTime']['straight']],
        ];
        foreach ($figures['reasons'] as $row) {
            $label = WorkflowEvent::REJECT === $row['action'] ? 'motivo de rechazo' : 'motivo de descarte';
            $rows[] = [$label, '' === $row['reason'] ? 'otros o sin motivo' : $row['reason'], $row['count']];
        }
        return $rows;
    }

    private static function days(\DateTimeImmutable $from, \DateTimeImmutable $to): int
    {
        return $to < $from ? 0 : (int) $from->diff($to)->days;
    }

    /** The reason chosen from the list, without the detail typed after it (WorkflowService). */
    private static function reason(string $detail): string
    {
        return mb_strimwidth(trim(explode(' — ', $detail, 2)[0]), 0, self::REASON_LEN, '…');
    }

    /**
     * Nearest rank: always a wait that really happened.
     *
     * @param list<int> $sorted
     */
    private static function percentile(array $sorted, float $share): ?int
    {
        return [] === $sorted ? null : $sorted[max(0, (int) ceil($share * count($sorted)) - 1)];
    }

    /**
     * Rejections first, the most frequent first; '' adds up the rest.
     *
     * @param array<string, array<string,int>> $reasons
     * @return list<array{action:string, reason:string, count:int}>
     */
    private static function top(array $reasons): array
    {
        $out = [];
        foreach ([WorkflowEvent::REJECT, WorkflowEvent::DISCARD] as $action) {
            $counts = $reasons[$action] ?? [];
            $rest = $counts[''] ?? 0;
            unset($counts['']);
            uksort($counts, static fn ($a, $b): int => $counts[$b] <=> $counts[$a]
                ?: strnatcasecmp((string) $a, (string) $b));
            $rest += array_sum(array_slice($counts, self::TOP_REASONS));
            foreach (array_slice($counts, 0, self::TOP_REASONS, true) as $reason => $count) {
                $out[] = ['action' => $action, 'reason' => (string) $reason, 'count' => $count];
            }
            if ($rest > 0) {
                $out[] = ['action' => $action, 'reason' => '', 'count' => $rest];
            }
        }
        return $out;
    }
}
