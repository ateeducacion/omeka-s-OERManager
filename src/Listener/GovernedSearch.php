<?php

declare(strict_types=1);

namespace OERManager\Listener;

use OERManager\Service\ReaSite;

/**
 * `oermanager_governed=1` on an item search (ADR-0026, spec §10): the REA the
 * workflow governs — the caller keeps the class filter — restricted to the
 * REA site OR to items that carry curation:status. Omeka's filters cannot
 * express the OR, so it is one DQL condition on api.search.query. Without a
 * REA site the class alone decides and nothing is added.
 */
final class GovernedSearch
{
    /** @param \Closure(): ?int $statusPropertyId */
    public function __construct(private readonly ReaSite $reaSite, private readonly \Closure $statusPropertyId)
    {
    }

    public function onSearchQuery(object $event): void
    {
        $request = $event->getParam('request');
        $query = is_object($request) ? (array) $request->getContent() : [];
        if (empty($query['oermanager_governed'])) {
            return;
        }
        $siteId = $this->reaSite->governingSiteId();
        if (null === $siteId) {
            return;
        }
        $adapter = $event->getTarget();
        $qb = $event->getParam('queryBuilder');
        $item = $adapter->createAlias();
        $site = $adapter->createAlias();
        $parts = [sprintf(
            'omeka_root.id IN (SELECT %1$s.id FROM Omeka\Entity\Item %1$s JOIN %1$s.sites %2$s WHERE %2$s.id = %3$s)',
            $item,
            $site,
            $adapter->createNamedParameter($qb, $siteId)
        )];
        $propertyId = ($this->statusPropertyId)();
        if (null !== $propertyId) {
            $value = $adapter->createAlias();
            $parts[] = sprintf(
                'omeka_root.id IN (SELECT IDENTITY(%1$s.resource) FROM Omeka\Entity\Value %1$s '
                . 'WHERE %1$s.property = %2$s)',
                $value,
                $adapter->createNamedParameter($qb, $propertyId)
            );
        }
        $qb->andWhere('(' . implode(' OR ', $parts) . ')');
    }
}
