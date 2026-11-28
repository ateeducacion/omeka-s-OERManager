<?php

namespace Omeka\Permissions;

/**
 * Host contract of Omeka's ACL (a Laminas ACL). Small but functional: roles
 * with parents, allow/deny rules per role, resource and privilege, and a
 * depth-first lookup through the parents like Laminas, so the REA matrix
 * (TASK-067) can be pinned on the host. It follows Laminas on assertions (a
 * matched rule whose assertion is false is skipped, and the lookup goes on to
 * the parents) and on rule replacement (one rule per role, resource and
 * privilege triple: a later one replaces the earlier, spec F12). The real behaviour is checked again
 * in the container (test/container/rea-roles-check.php).
 *
 * Laminas' isAllowed() is not re-entrant: it keeps the role, resource and
 * privilege being evaluated as instance state, so an ACL check made from
 * inside an assertion (an API call, for example) corrupts the outer answer.
 * The stub records such a nested call in $reentrantChecks and throws an
 * \Error (which a `catch (\Exception)` on the way does not swallow).
 */
class Acl
{
    public const ROLE_GLOBAL_ADMIN = 'global_admin';
    public const ROLE_SITE_ADMIN = 'site_admin';
    public const ROLE_EDITOR = 'editor';
    public const ROLE_REVIEWER = 'reviewer';
    public const ROLE_AUTHOR = 'author';
    public const ROLE_RESEARCHER = 'researcher';

    /** @var array<string, list<string>> role => parents */
    private array $roles = [];

    /** @var list<array{0:string, 1:list<string>|null, 2:list<string>|null, 3:list<string>|null, 4:?object}> */
    private array $rules = [];

    /** @var array<string, string> */
    private array $roleLabels = [];

    private bool $evaluating = false;

    /** Nested isAllowed() calls seen while another was being evaluated. */
    public int $reentrantChecks = 0;

    /** Role of the current identity for userIsAllowed(); null = no identity, allowed (legacy stub). */
    public ?string $identityRole = null;

    /**
     * The core roles (flat, no parents) and the two allow-all rules of Omeka's
     * AclFactory: `global_admin` and `site_admin` («Supervisor», allowed
     * everything except module/setting/user administration).
     */
    public static function core(): self
    {
        $acl = new self();
        foreach (['researcher', 'author', 'reviewer', 'editor', 'site_admin', 'global_admin'] as $role) {
            $acl->addRole($role);
        }
        $acl->allow('global_admin');
        $acl->allow('site_admin');
        return $acl;
    }

    public function addRole($role, $parents = null)
    {
        if (isset($this->roles[$role])) {
            throw new \InvalidArgumentException("Role '$role' already exists");
        }
        $parents = null === $parents ? [] : (array) $parents;
        foreach ($parents as $parent) {
            $this->assertRole($parent);
        }
        $this->roles[$role] = $parents;
        return $this;
    }

    public function hasRole($role)
    {
        return isset($this->roles[$role]);
    }

    public function inheritsRole($role, $inherit, $onlyParents = false)
    {
        $this->assertRole($role);
        foreach ($this->roles[$role] as $parent) {
            if ($parent === $inherit || (!$onlyParents && $this->inheritsRole($parent, $inherit))) {
                return true;
            }
        }
        return false;
    }

    public function addRoleLabel($roleId, $roleLabel)
    {
        $this->roleLabels[$roleId] = $roleLabel;
    }

    public function getRoleLabels($excludeAdminRoles = false)
    {
        return $this->roleLabels;
    }

    public function allow($roles = null, $resources = null, $privileges = null, $assert = null)
    {
        return $this->rule('allow', $roles, $resources, $privileges, $assert);
    }

    public function deny($roles = null, $resources = null, $privileges = null, $assert = null)
    {
        return $this->rule('deny', $roles, $resources, $privileges, $assert);
    }

    public function isAllowed($role = null, $resource = null, $privilege = null)
    {
        if ($this->evaluating) {
            $this->reentrantChecks++;
            throw new \AssertionError('Re-entrant Acl::isAllowed(): an assertion made an ACL check');
        }
        $this->assertRole($role);
        $this->evaluating = true;
        try {
            return 'allow' === $this->lookup($role, $resource, $privilege);
        } finally {
            $this->evaluating = false;
        }
    }

    public function userIsAllowed($resource = null, $privilege = null)
    {
        return null === $this->identityRole ? true : $this->isAllowed($this->identityRole, $resource, $privilege);
    }

    private function rule(string $type, $roles, $resources, $privileges, $assert = null)
    {
        $roles = null === $roles ? null : (array) $roles;
        foreach ($roles ?? [] as $role) {
            $this->assertRole($role);
        }
        $resources = null === $resources ? null : (array) $resources;
        $privileges = null === $privileges ? null : (array) $privileges;
        $this->rules = array_values(array_filter(
            $this->rules,
            fn (array $r) => !($r[1] === $roles && $r[2] === $resources && $r[3] === $privileges)
        ));
        $this->rules[] = [$type, $roles, $resources, $privileges, $assert];
        return $this;
    }

    private function lookup(string $role, $resource, $privilege): ?string
    {
        $resourceId = is_object($resource)
            ? (method_exists($resource, 'getResourceId') ? $resource->getResourceId() : get_class($resource))
            : $resource;
        $found = null;
        foreach ($this->rules as [$type, $roles, $resources, $privileges, $assert]) {
            if (
                (null === $roles || in_array($role, $roles, true))
                && (null === $resources || in_array($resourceId, $resources, true))
                && (null === $privileges || in_array($privilege, $privileges, true))
                && (null === $assert || $assert->assert($this, $role, $resource, $privilege))
            ) {
                $found = $type;
            }
        }
        if (null !== $found) {
            return $found;
        }
        foreach ($this->roles[$role] as $parent) {
            $result = $this->lookup($parent, $resource, $privilege);
            if (null !== $result) {
                return $result;
            }
        }
        return null;
    }

    /** @return list<array{0:string, 1:list<string>|null, 2:list<string>|null, 3:list<string>|null}> rules naming $role */
    public function rulesNaming(string $role): array
    {
        return array_values(array_map(
            fn (array $r) => array_slice($r, 0, 4),
            array_filter($this->rules, fn (array $r) => null !== $r[1] && in_array($role, $r[1], true))
        ));
    }

    private function assertRole($role): void
    {
        if (!is_string($role) || !isset($this->roles[$role])) {
            throw new \InvalidArgumentException(sprintf("Role '%s' not found", (string) $role));
        }
    }
}
