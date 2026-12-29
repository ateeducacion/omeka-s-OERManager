<?php

declare(strict_types=1);

namespace OERManager\Service\Stats;

/**
 * REA added to the catalogue each month (TASK-116), empty months included: the
 * months of the chosen year, or the last twelve. Never a month still to come.
 */
final class MonthlyAdditions
{
    private const MONTHS = 12;

    /**
     * @param array<int, array<string, mixed>> $facts
     * @return list<array{month:string, count:int}> oldest first, month as «2026-03»
     */
    public function build(array $facts, ?int $year, \DateTimeImmutable $now): array
    {
        $current = $now->modify('first day of this month');
        $first = null === $year
            ? $current->modify(sprintf('-%d months', self::MONTHS - 1))
            : $current->setDate($year, 1, 1);
        $counts = array_count_values(array_filter(array_column($facts, 'month')));
        $rows = [];
        for ($i = 0; $i < self::MONTHS; $i++) {
            $month = $first->modify("+$i months");
            if ($month > $current) {
                break;
            }
            $key = $month->format('Y-m');
            $rows[] = ['month' => $key, 'count' => $counts[$key] ?? 0];
        }
        return $rows;
    }
}
