<?php

declare(strict_types=1);

namespace OERManager\Test\Service\Usage;

use OERManager\Service\Usage\UsageStore;
use PHPUnit\Framework\TestCase;

/** TASK-112, ADR-0051: counts by month, without anything about who did it. */
final class UsageStoreTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/oer-usage-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/{,.}[!.]*', GLOB_BRACE) ?: []);
        if (is_dir($this->dir)) {
            rmdir($this->dir);
        }
    }

    private function store(string $day, int $max = UsageStore::MAX_BYTES): UsageStore
    {
        return new UsageStore($this->dir, new \DateTimeImmutable($day), $max);
    }

    public function testALineSaysOnlyTheKindAndTheItem(): void
    {
        $store = $this->store('2026-12-26');
        $this->assertTrue($store->add('o', 7));
        $this->assertTrue($store->add('d', 7));
        $this->assertTrue($store->add('o', 8));
        $this->assertSame("o7\nd7\no8\n", file_get_contents($this->dir . '/2026-12.log'));
        $this->assertSame(
            [7 => ['open' => 1, 'download' => 1], 8 => ['open' => 1, 'download' => 0]],
            $store->totals()
        );
    }

    public function testAnUnknownKindOrItemIsNotWritten(): void
    {
        $store = $this->store('2026-12-26');
        $this->assertFalse($store->add('x', 7));
        $this->assertFalse($store->add('o', 0));
        $this->assertSame([], $store->totals());
    }

    public function testAMonthThatEndedIsAddedUpOnceAndTheYearsAreApart(): void
    {
        $this->store('2025-12-31')->add('o', 7);
        $this->store('2026-11-30')->add('o', 7);
        $this->store('2026-12-01')->add('d', 7);

        $this->assertSame([7 => ['open' => 2, 'download' => 1]], $this->store('2026-12-02')->totals());
        $this->assertFileDoesNotExist($this->dir . '/2026-11.log');
        $this->assertSame('{"7":[1,0]}', file_get_contents($this->dir . '/2026-11.json'));

        // A request that was late to write in November is added to what was closed.
        $this->store('2026-11-30')->add('o', 7);
        $this->assertSame([7 => ['open' => 2, 'download' => 1]], $this->store('2026-12-02')->totals(2026));
        $this->assertSame([7 => ['open' => 1, 'download' => 0]], $this->store('2026-12-02')->totals(2025));
    }

    public function testAMonthStopsGrowingAtTheLimit(): void
    {
        $store = $this->store('2026-12-26', 5);
        $this->assertTrue($store->add('o', 7));
        $this->assertTrue($store->add('o', 7));
        $this->assertFalse($store->add('o', 7));
    }

    public function testAFolderThatCannotBeMadeLosesTheCountAndNothingElse(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'oer');
        $this->assertFalse((new UsageStore($file . '/inside'))->add('o', 7));
        unlink($file);
    }
}
