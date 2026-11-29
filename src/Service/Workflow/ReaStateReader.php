<?php

declare(strict_types=1);

namespace OERManager\Service\Workflow;

/**
 * The stored state of an item, read from the database (spec §5.1): in
 * api.hydrate.post the entity already holds the request's values, so the
 * policy never reads "before" from it. Memoised per request (the ACL
 * assertion runs once per row in the admin browse); the write guard forgets
 * an item after hydrating it. Not final so the listener tests can stub it.
 */
class ReaStateReader
{
    private const ITEM_SQL = <<<'SQL'
        SELECT r.id, r.is_public, r.owner_id, CONCAT(cv.prefix, ':', rc.local_name) AS class,
            (SELECT v.value FROM value v
                JOIN property p ON p.id = v.property_id
                JOIN vocabulary pv ON pv.id = p.vocabulary_id
                WHERE v.resource_id = r.id AND pv.prefix = 'curation' AND p.local_name = 'status'
                ORDER BY v.id LIMIT 1) AS status
        FROM resource r
        JOIN item i ON i.id = r.id
        LEFT JOIN resource_class rc ON rc.id = r.resource_class_id
        LEFT JOIN vocabulary cv ON cv.id = rc.vocabulary_id
        WHERE r.id = ?
        SQL;

    private const SITES_SQL = 'SELECT site_id FROM item_site WHERE item_id = ? ORDER BY site_id';

    private const MEDIA_SQL = 'SELECT item_id FROM media WHERE id = ?';

    /** @var array<int, ReaState> */
    private array $items = [];

    public function __construct(private readonly object $connection)
    {
    }

    public function item(int $itemId): ReaState
    {
        if (isset($this->items[$itemId])) {
            return $this->items[$itemId];
        }
        $row = $this->connection->fetchAssociative(self::ITEM_SQL, [$itemId]);
        if (false === $row) {
            return ReaState::none();
        }
        $sites = array_map('intval', $this->connection->fetchFirstColumn(self::SITES_SQL, [$itemId]));
        return $this->items[$itemId] = new ReaState(
            (int) $row['id'],
            null === $row['class'] ? null : (string) $row['class'],
            $sites,
            null === $row['status'] ? null : (string) $row['status'],
            (bool) $row['is_public'],
            null === $row['owner_id'] ? null : (int) $row['owner_id']
        );
    }

    public function itemOfMedia(int $mediaId): ReaState
    {
        $row = $this->connection->fetchAssociative(self::MEDIA_SQL, [$mediaId]);
        return false === $row || null === $row['item_id'] ? ReaState::none() : $this->item((int) $row['item_id']);
    }

    public function forget(int $itemId): void
    {
        unset($this->items[$itemId]);
    }
}
