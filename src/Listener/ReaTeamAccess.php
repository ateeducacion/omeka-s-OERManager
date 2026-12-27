<?php

declare(strict_types=1);

namespace OERManager\Listener;

use OERManager\Permissions\ReaAcl;

/**
 * Giving somebody a REA role is enough to let them work (TASK-107, ADR-0047):
 * with it come the permissions they need on the REA site and on the
 * «Currículo» site. Without them IsolatedSites hides the curriculum and refuses
 * the resource, and nothing on the user's page says so.
 *
 * It only adds what is missing, as «viewer», the least a site offers, and only
 * at the moment somebody joins the team: a permission that an administrator
 * removes later stays removed, also when they go from one REA role to the other.
 *
 * Taking the role away also takes the «viewer» permission on the «Currículo»
 * site: IsolatedSites ignores the role of a permission, so whoever keeps it
 * could edit and delete the curriculum once CurriculumProtection, which looks at
 * the two REA roles, no longer applies (ADR-0039). Any other permission stays.
 *
 * SQL on Omeka's own `site_permission`, as ReaSite does: the API would replace
 * the whole list of permissions of the site to add one.
 */
final class ReaTeamAccess
{
    private const ROLES = [ReaAcl::PROPOSER, ReaAcl::CURATOR];

    /** @var array<int, bool> user id => the user joins the REA team (true) or leaves it (false) in the write under way */
    private array $changed = [];

    /**
     * @param \Closure(): ?int $reaSite the configured id, whether or not the site exists
     * @param \Closure(): ?int $curriculumSite likewise
     * @param \Closure(list<string>, bool): void $notify titles of the sites, and whether they were opened or closed
     */
    public function __construct(
        private readonly object $connection,
        private readonly \Closure $reaSite,
        private readonly \Closure $curriculumSite,
        private readonly \Closure $notify
    ) {
    }

    /** api.hydrate.post: the database still holds the previous role. */
    public function afterHydrate(object $event): void
    {
        $user = $event->getParam('entity');
        $id = (int) $user->getId();
        if (0 === $id) {
            return;
        }
        unset($this->changed[$id]);
        $before = $this->connection->fetchOne('SELECT role FROM user WHERE id = ?', [$id]);
        $now = in_array($user->getRole(), self::ROLES, true);
        // Only joining or leaving the team counts, not going from one REA role to the other.
        if ($now !== in_array($before, self::ROLES, true)) {
            $this->changed[$id] = $now;
        }
    }

    /** api.create.post and api.update.post: the user is already stored. */
    public function afterSave(object $event): void
    {
        $user = $event->getParam('response')?->getContent();
        if (!is_object($user) || !method_exists($user, 'getRole')) {
            return;
        }
        $id = (int) $user->getId();
        $given = 'create' === $event->getParam('request')->getOperation()
            ? in_array($user->getRole(), self::ROLES, true)
            : ($this->changed[$id] ?? null);
        unset($this->changed[$id]);
        if (true === $given) {
            $this->open($id);
        } elseif (false === $given) {
            $this->closeCurriculum($id);
        }
    }

    /**
     * On uninstall every REA role is taken away at once, without the events
     * above: the same rule in one statement. Before the roles change.
     */
    public static function closeCurriculumForTeam(object $connection, ?int $curriculumSite, ?int $reaSite): void
    {
        if (null === $curriculumSite || $curriculumSite === $reaSite) {
            return;
        }
        $connection->executeStatement(
            'DELETE FROM site_permission WHERE site_id = ? AND role = ?'
                . ' AND user_id IN (SELECT id FROM user WHERE role IN (?, ?))',
            [$curriculumSite, 'viewer', ...self::ROLES]
        );
    }

    private function open(int $id): void
    {
        $opened = [];
        foreach (array_unique(array_filter([($this->reaSite)(), ($this->curriculumSite)()])) as $siteId) {
            $title = $this->connection->fetchOne('SELECT title FROM site WHERE id = ?', [$siteId]);
            // One statement, so that the role is read when the permission is written: if somebody
            // else takes the role away meanwhile, this adds nothing or closeCurriculum() removes it.
            $added = false === $title ? 0 : $this->connection->executeStatement(
                'INSERT INTO site_permission (site_id, user_id, role)'
                    . ' SELECT ?, u.id, ? FROM user u WHERE u.id = ? AND u.role IN (?, ?) AND NOT EXISTS'
                    . ' (SELECT 1 FROM site_permission p WHERE p.site_id = ? AND p.user_id = u.id)',
                [$siteId, 'viewer', $id, ...self::ROLES, $siteId]
            );
            if ($added) {
                $opened[] = (string) $title;
            }
        }
        if ([] !== $opened) {
            ($this->notify)($opened, true);
        }
    }

    private function closeCurriculum(int $id): void
    {
        $siteId = ($this->curriculumSite)();
        if (null === $siteId || $siteId === ($this->reaSite)()) {
            return;
        }
        $closed = $this->connection->delete('site_permission', [
            'site_id' => $siteId,
            'user_id' => $id,
            'role' => 'viewer',
        ]);
        if ($closed) {
            $title = $this->connection->fetchOne('SELECT title FROM site WHERE id = ?', [$siteId]);
            ($this->notify)([(string) $title], false);
        }
    }
}
