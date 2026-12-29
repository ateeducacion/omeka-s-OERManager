<?php

declare(strict_types=1);

namespace OERManager\Test\Service\Stats;

use OERManager\Service\Stats\MonthlyAdditions;
use PHPUnit\Framework\TestCase;

/** TASK-116: REA added to the catalogue each month, with the empty months in between. */
final class MonthlyAdditionsTest extends TestCase
{
    private static function build(?int $year, string $now = '2026-03-31'): array
    {
        $facts = array_map(static fn (?string $month): array => ['month' => $month], [
            '2024-01', '2025-04', '2025-12', '2026-03', '2026-03', null,
        ]);
        return (new MonthlyAdditions())->build($facts, $year, new \DateTimeImmutable($now));
    }

    public function testWithoutAYearTheLastTwelveMonths(): void
    {
        $rows = self::build(null);
        $this->assertCount(12, $rows);
        $this->assertSame(['month' => '2025-04', 'count' => 1], $rows[0]);
        $this->assertSame(['month' => '2025-05', 'count' => 0], $rows[1]);
        $this->assertSame(['month' => '2026-03', 'count' => 2], $rows[11]);
    }

    public function testAYearHasItsMonthsButNoFutureOnes(): void
    {
        $this->assertCount(12, self::build(2025));
        $this->assertSame(['2026-01', '2026-02', '2026-03'], array_column(self::build(2026), 'month'));
    }
}
