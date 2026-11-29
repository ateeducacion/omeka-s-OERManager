<?php

declare(strict_types=1);

namespace OERManager\Test\Listener;

use Laminas\EventManager\Event;
use OERManager\Listener\GovernedSearch;
use OERManager\Service\ReaSite;
use Omeka\Api\Request;
use PHPUnit\Framework\TestCase;

final class GovernedSearchTest extends TestCase
{
    private function search(?int $siteId, ?int $propertyId, array $query): object
    {
        $qb = new class {
            public array $wheres = [];

            public function andWhere(string $where): self
            {
                $this->wheres[] = $where;
                return $this;
            }
        };
        $adapter = new class {
            public array $parameters = [];

            private int $alias = 0;

            public function createAlias(): string
            {
                return 'oer_' . ++$this->alias;
            }

            public function createNamedParameter($qb, $value): string
            {
                $this->parameters[] = $value;
                return ':p' . count($this->parameters);
            }
        };
        $site = $this->createStub(ReaSite::class);
        $site->method('governingSiteId')->willReturn($siteId);
        (new GovernedSearch($site, fn () => $propertyId))->onSearchQuery((new Event())
            ->setTarget($adapter)
            ->setParam('queryBuilder', $qb)
            ->setParam('request', new Request('search', 'items', $query)));
        return (object) ['wheres' => $qb->wheres, 'parameters' => $adapter->parameters];
    }

    public function testGovernedKeyAddsSiteOrStatus(): void
    {
        $out = $this->search(9, 77, ['oermanager_governed' => '1']);
        $this->assertCount(1, $out->wheres);
        $this->assertStringContainsString(' OR ', $out->wheres[0]);
        $this->assertSame([9, 77], $out->parameters);
    }

    public function testWithoutTheKeyNothingIsAdded(): void
    {
        $this->assertSame([], $this->search(9, 77, [])->wheres);
    }

    public function testWithoutReaSiteTheClassFilterAloneStays(): void
    {
        $this->assertSame([], $this->search(null, 77, ['oermanager_governed' => '1'])->wheres);
    }

    public function testWithoutStatusPropertyOnlyTheSiteCounts(): void
    {
        $out = $this->search(9, null, ['oermanager_governed' => '1']);
        $this->assertStringNotContainsString(' OR ', $out->wheres[0]);
        $this->assertSame([9], $out->parameters);
    }
}
