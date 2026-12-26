<?php

declare(strict_types=1);

namespace OERManager\Listener;

use OERManager\Permissions\ReaAcl;

/**
 * Where a proposer lands (TASK-107, ADR-0047). Pure decisions; Module wires them.
 */
final class ProposerEntry
{
    /**
     * After signing in, a proposer goes to «Mis recursos educativos» and not to
     * the dashboard, which counts vocabularies and templates. Only instead of
     * the plain dashboard: a link that brought them to the login keeps its target,
     * also when it is the dashboard with a query.
     */
    public static function replacesTarget(?string $role, ?string $target, string $dashboard): bool
    {
        if (ReaAcl::PROPOSER !== $role) {
            return false;
        }
        $path = static fn (string $url): string => rtrim((string) parse_url($url, PHP_URL_PATH), '/');
        return null === $target || '' === $target
            || (null === parse_url($target, PHP_URL_QUERY) && $path($target) === $path($dashboard));
    }

    /**
     * The master view asked for by someone who only has their own list: Omeka
     * would answer with an error page.
     *
     * @param callable(string):bool $isAllowed privilege of the module's main controller
     */
    public static function isMistakenMasterView(?string $route, ?string $action, callable $isAllowed): bool
    {
        return 'admin/oer-manager' === $route && 'index' === $action
            && !$isAllowed('index') && $isAllowed('my-proposals');
    }
}
