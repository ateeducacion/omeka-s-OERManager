<?php

declare(strict_types=1);

namespace OERManager\Service\Axis;

use OERManager\Service\RecatalogService;

/**
 * TASK-086: moves the axes of the REA (`dcterms:relation`) from one vocabulary
 * to another. Every write goes through RecatalogService, so each REA keeps its
 * curation event (ADR-0015).
 *
 * Text values of the property are not axes and stay as they were.
 *
 * The panel's undo cannot bring the previous axes back by itself: once the
 * setting points to the new set they are no longer valid targets, and undo
 * drops those. `revert()` restores them from the report of the run, after the
 * caller has pointed the setting back.
 */
class AxisMigration
{
    private const TERM = 'dcterms:relation';

    public function __construct(private readonly RecatalogService $recatalog)
    {
    }

    /**
     * Previous axis id => new axis id, or null for a retired one. The previous
     * axes have no identifier, so their exact title finds them, and every one
     * must have exactly one destination.
     *
     * @param array<int,string> $previous id => title of every axis of the previous set
     * @param array<string,int> $new dcterms:identifier => id of the new set's axes
     * @param array<string,mixed> $data `themes` ({id, replaces}) and `retired` titles
     * @return array{map:array<int,int|null>,errors:list<string>}
     */
    public static function map(array $previous, array $new, array $data): array
    {
        $errors = [];
        $targets = [];
        $assign = static function (string $title, ?int $id) use (&$targets, &$errors): void {
            if (array_key_exists($title, $targets)) {
                $errors[] = "«{$title}» has more than one destination.";
            }
            $targets[$title] = $id;
        };
        foreach ((array) ($data['themes'] ?? []) as $theme) {
            $identifier = (string) ($theme['id'] ?? '');
            if (!isset($new[$identifier])) {
                $errors[] = "«{$identifier}» is not in the new set.";
            }
            foreach ((array) ($theme['replaces'] ?? []) as $title) {
                $assign((string) $title, $new[$identifier] ?? null);
            }
        }
        foreach ((array) ($data['retired'] ?? []) as $title) {
            $assign((string) $title, null);
        }
        $map = [];
        foreach (array_count_values($previous) as $title => $count) {
            if ($count > 1) {
                $errors[] = "«{$title}» names more than one axis of the previous set.";
            }
        }
        foreach ($previous as $id => $title) {
            if (!array_key_exists($title, $targets)) {
                $errors[] = "«{$title}» (#{$id}) has no destination.";
                continue;
            }
            $map[$id] = $targets[$title];
        }
        return ['map' => $map, 'errors' => $errors];
    }

    /**
     * An axis outside the map (already of the new set) stays. Nothing is
     * trimmed: a REA left with more than three axes, or with none, is noted
     * for a curator to decide.
     *
     * @param list<int> $ids
     * @param array<int,int|null> $map
     * @return list<array<string,mixed>> `outcome`: unchanged, planned, migrated or failed
     */
    public function run(array $ids, array $map, string $contributor, bool $write): array
    {
        $rows = [];
        foreach ($ids as $id) {
            $row = ['item' => $id, 'before' => [], 'after' => [], 'outcome' => 'failed', 'notes' => []];
            try {
                $row['before'] = $this->current($id);
                $row['after'] = self::next($row['before'], $map);
                if ($row['before'] === $row['after']) {
                    $row['outcome'] = 'unchanged';
                } else {
                    if ([] === $row['after']) {
                        $row['notes'][] = 'no_axis';
                    } elseif (count($row['after']) > RecatalogService::MAX_AXES) {
                        $row['notes'][] = 'over_limit';
                    }
                    $row['outcome'] = 'planned';
                    if ($write) {
                        $terms = [self::TERM => $row['after']];
                        $result = $this->recatalog->apply($id, $terms, $contributor, [], null, true);
                        $row['outcome'] = 'migrated';
                        $row['event'] = (string) ($result['event']['when'] ?? '');
                    }
                }
            } catch (\Exception $e) {
                $row['outcome'] = 'failed';
                $row['error'] = $e->getMessage();
            }
            $rows[] = $row;
        }
        return $rows;
    }

    /**
     * Restores the axes each REA had, only where they are still as the
     * migration left them. A `planned` row belongs to a run that was cut
     * short: the REA itself tells whether it was written.
     *
     * @param list<array<string,mixed>> $rows rows of run()
     * @return list<array<string,mixed>> `outcome`: planned, reverted, changed_since or failed
     */
    public function revert(array $rows, string $contributor, bool $write): array
    {
        $out = [];
        foreach ($rows as $row) {
            if (!in_array($row['outcome'] ?? '', ['migrated', 'planned'], true)) {
                continue;
            }
            $id = (int) $row['item'];
            $before = self::ids((array) $row['before']);
            $result = ['item' => $id, 'before' => self::ids((array) $row['after']), 'after' => $before,
                'outcome' => 'planned', 'notes' => []];
            try {
                if ($this->current($id) !== $result['before']) {
                    $result['outcome'] = 'changed_since';
                } elseif ($write) {
                    $event = (string) ($row['event'] ?? '');
                    $event = '' !== $event ? $event : (string) ($this->recatalog->lastEvent($id)['when'] ?? '');
                    $this->recatalog->apply($id, [self::TERM => $before], $contributor, [], $event, true);
                    $result['outcome'] = 'reverted';
                }
            } catch (\Exception $e) {
                $result['outcome'] = 'failed';
                $result['error'] = $e->getMessage();
            }
            $out[] = $result;
        }
        return $out;
    }

    /** @return list<int> */
    private function current(int $id): array
    {
        return self::ids($this->recatalog->preview($id, [self::TERM => []])[self::TERM]['current']);
    }

    /**
     * @param list<int> $current
     * @param array<int,int|null> $map
     * @return list<int>
     */
    private static function next(array $current, array $map): array
    {
        return self::ids(array_filter(array_map(
            static fn (int $id): ?int => array_key_exists($id, $map) ? $map[$id] : $id,
            $current
        )));
    }

    /**
     * @param array<int|string> $ids
     * @return list<int> unique and sorted, as RecatalogService compares them
     */
    private static function ids(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids);
        return $ids;
    }
}
