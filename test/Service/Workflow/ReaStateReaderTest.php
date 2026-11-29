<?php

declare(strict_types=1);

namespace OERManager\Test\Service\Workflow;

use OERManager\Service\Workflow\ReaStateReader;
use PHPUnit\Framework\TestCase;

final class ReaStateReaderTest extends TestCase
{
    /** A connection fake: item 10 (owner 3, public, Propuesto, sites 9 and 4) and its media 20. */
    private function connection(array &$calls): object
    {
        return new class ($calls) {
            public function __construct(private array &$calls)
            {
            }

            public function fetchAssociative(string $sql, array $params = []): array|false
            {
                $this->calls[] = 'row';
                if (str_contains($sql, 'FROM media')) {
                    return 20 === $params[0] ? ['item_id' => 10] : false;
                }
                return 10 === $params[0]
                    ? ['id' => 10, 'is_public' => 1, 'owner_id' => 3, 'class' => 'lrmi:LearningResource', 'status' => 'Propuesto']
                    : false;
            }

            public function fetchFirstColumn(string $sql, array $params = []): array
            {
                $this->calls[] = 'sites';
                return 10 === $params[0] ? ['9', '4'] : [];
            }
        };
    }

    public function testReadsTheStoredItem(): void
    {
        $calls = [];
        $state = (new ReaStateReader($this->connection($calls)))->item(10);
        $this->assertSame(10, $state->id);
        $this->assertSame('lrmi:LearningResource', $state->classTerm);
        $this->assertSame([9, 4], $state->siteIds);
        $this->assertSame('Propuesto', $state->status);
        $this->assertTrue($state->isPublic);
        $this->assertSame(3, $state->ownerId);
    }

    public function testMissingItemIsNone(): void
    {
        $calls = [];
        $this->assertNull((new ReaStateReader($this->connection($calls)))->item(11)->id);
    }

    public function testMediaResolvesToItsItem(): void
    {
        $calls = [];
        $this->assertSame(10, (new ReaStateReader($this->connection($calls)))->itemOfMedia(20)->id);
        $this->assertNull((new ReaStateReader($this->connection($calls)))->itemOfMedia(21)->id);
    }

    public function testReadsAreMemoisedUntilForgotten(): void
    {
        $calls = [];
        $reader = new ReaStateReader($this->connection($calls));
        $reader->item(10);
        $reader->item(10);
        $this->assertSame(['row', 'sites'], $calls);
        $reader->forget(10);
        $reader->item(10);
        $this->assertSame(['row', 'sites', 'row', 'sites'], $calls);
    }
}
