<?php

declare(strict_types=1);

namespace OERManager\Test\Service\Axis;

use OERManager\Service\Axis\AxisMigration;
use OERManager\Service\RecatalogService;
use PHPUnit\Framework\TestCase;

/** TASK-086: moving the REA from one axes vocabulary to another. */
final class AxisMigrationTest extends TestCase
{
    private const DATA = [
        'themes' => [
            ['id' => 'tematica:a', 'replaces' => ['Uno', 'Dos']],
            ['id' => 'tematica:b', 'replaces' => []],
        ],
        'retired' => ['Fuera'],
    ];
    private const MAP = [1 => 101, 2 => 101, 3 => null];

    /** @var array<int,list<int>> the axes each REA holds */
    private array $stored = [];
    /** @var list<array<int,mixed>> */
    private array $applied = [];

    private function migration(): AxisMigration
    {
        $recatalog = $this->createMock(RecatalogService::class);
        $recatalog->method('preview')->willReturnCallback(
            fn (int $id): array => ['dcterms:relation' => ['current' => $this->stored[$id]]]
        );
        $recatalog->method('apply')->willReturnCallback(function (int $id, array $terms, ...$rest): array {
            if (13 === $id) {
                throw new \RuntimeException('Destinos inválidos');
            }
            $this->stored[$id] = $terms['dcterms:relation'];
            $this->applied[] = [$id, $terms, ...$rest];
            return ['updated' => true, 'event' => ['when' => 'T' . $id]];
        });
        $recatalog->method('lastEvent')->willReturnCallback(static fn (int $id): array => ['when' => 'L' . $id]);
        return new AxisMigration($recatalog);
    }

    public function testEveryPreviousAxisIsMappedByItsTitleOnce(): void
    {
        $plan = AxisMigration::map([1 => 'Uno', 2 => 'Dos', 3 => 'Fuera'], ['tematica:a' => 101, 'tematica:b' => 102], self::DATA);
        $this->assertSame([], $plan['errors']);
        $this->assertSame(self::MAP, $plan['map']);
    }

    /** A gap in the map would drop or leave links silently, so it stops the run. */
    public function testAnIncompleteOrAmbiguousMapIsRefused(): void
    {
        $plan = AxisMigration::map([1 => 'Uno', 4 => 'Nuevo', 5 => 'Uno'], ['tematica:b' => 102], [
            'themes' => [['id' => 'tematica:a', 'replaces' => ['Uno', 'Fuera']]], 'retired' => ['Fuera'],
        ]);
        $errors = implode(' ', $plan['errors']);
        $this->assertStringContainsString('tematica:a', $errors);
        $this->assertStringContainsString('Nuevo', $errors);
        $this->assertStringContainsString('Uno', $errors);
        $this->assertStringContainsString('Fuera', $errors);
    }

    public function testADryRunReportsAndWritesNothing(): void
    {
        $this->stored = [10 => [1, 2], 11 => [3], 12 => [], 14 => [101, 102, 103, 1, 104]];
        $rows = $this->migration()->run(array_keys($this->stored), self::MAP, 'Ana', false);
        $this->assertSame([], $this->applied);
        $this->assertSame(['item' => 10, 'before' => [1, 2], 'after' => [101], 'outcome' => 'planned', 'notes' => []], $rows[0]);
        $this->assertSame([[], ['no_axis']], [$rows[1]['after'], $rows[1]['notes']]);
        $this->assertSame('unchanged', $rows[2]['outcome']);
        $this->assertSame([[101, 102, 103, 104], ['over_limit']], [$rows[3]['after'], $rows[3]['notes']]);
    }

    public function testAWriteGoesThroughTheRecataloguerAndOneFailureDoesNotStopTheRest(): void
    {
        $this->stored = [13 => [1], 10 => [2]];
        $rows = $this->migration()->run([13, 10], self::MAP, 'Ana', true);
        $this->assertSame(['failed', 'migrated'], array_column($rows, 'outcome'));
        $this->assertSame('Destinos inválidos', $rows[0]['error']);
        $this->assertSame('T10', $rows[1]['event']);
        $this->assertSame([[10, ['dcterms:relation' => [101]], 'Ana', [], null, true, null]], $this->applied);
        // Running it again changes nothing.
        $this->assertSame('unchanged', $this->migration()->run([10], self::MAP, 'Ana', true)[0]['outcome']);
    }

    public function testRevertRestoresOnlyTheReaNobodyHasTouchedSince(): void
    {
        $this->stored = [10 => [101], 11 => [102], 12 => [101], 15 => [101]];
        $rows = $this->migration()->revert([
            ['item' => 10, 'before' => [1, 2], 'after' => [101], 'outcome' => 'migrated', 'event' => 'T10'],
            ['item' => 11, 'before' => [1], 'after' => [101], 'outcome' => 'migrated', 'event' => 'T11'],
            // The run stopped before saying how this one ended.
            ['item' => 12, 'before' => [2], 'after' => [101], 'outcome' => 'planned'],
            ['item' => 15, 'before' => [101], 'after' => [101], 'outcome' => 'unchanged'],
        ], 'Ana', true);
        $this->assertSame(['reverted', 'changed_since', 'reverted'], array_column($rows, 'outcome'));
        $this->assertSame([
            [10, ['dcterms:relation' => [1, 2]], 'Ana', [], 'T10', true, null],
            [12, ['dcterms:relation' => [2]], 'Ana', [], 'L12', true, null],
        ], $this->applied);
    }
}
