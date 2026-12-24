<?php

declare(strict_types=1);

namespace OERManager\Permissions;

use Laminas\Permissions\Acl\Assertion\AssertionInterface;
use OERManager\Service\Curriculum\CurriculumProtection;
use OERManager\Service\ReaSite;
use OERManager\Service\Workflow\Actor;
use OERManager\Service\Workflow\ReaState;
use OERManager\Service\Workflow\ReaStateReader;
use OERManager\Service\Workflow\ReaWritePolicy;
use OERManager\Service\Workflow\WorkflowScope;

/**
 * Layer 1 of the REA write governance (spec §9.2): a DENY rule on the two REA
 * roles for update/delete on Item and Media, whose assertion is true when the
 * write policy refuses. When it allows, the rule does not apply and Laminas
 * continues with the role's parents (site_editor → IsolatedSites → editor),
 * so nothing granted today is widened. Omeka asks the ACL with the entity in
 * its original state (AbstractEntityAdapter::authorize), so the stored state
 * is the right input; views asking userIsAllowed($item, 'update') hide their
 * buttons with the same answer.
 */
final class ReaWriteAssertion implements AssertionInterface
{
    /** @param \Closure(): Actor $actor */
    public function __construct(
        private readonly ReaStateReader $reader,
        private readonly ReaSite $reaSite,
        private readonly WorkflowScope $scope,
        private readonly \Closure $actor,
        private readonly CurriculumProtection $curriculum
    ) {
    }

    public function assert($acl, $role = null, $resource = null, $privilege = null)
    {
        if (!is_object($resource) || !in_array($privilege, ['update', 'delete'], true)) {
            return false;
        }
        $id = method_exists($resource, 'getId') ? $resource->getId() : null;
        if (null === $id) {
            return false;
        }
        $resourceId = method_exists($resource, 'getResourceId') ? $resource->getResourceId() : get_class($resource);
        [$action, $state] = match ($resourceId) {
            'Omeka\Entity\Item' => [
                'delete' === $privilege ? ReaWritePolicy::DELETE : ReaWritePolicy::EDIT,
                $this->reader->item((int) $id),
            ],
            'Omeka\Entity\Media' => [ReaWritePolicy::MEDIA, $this->reader->itemOfMedia((int) $id)],
            default => [null, ReaState::none()],
        };
        if (null === $action || $this->scope->covers($state->id)) {
            return false;
        }
        $reaSiteId = $this->reaSite->governingSiteId();
        $actor = $this->actorFor($role);
        return $state->governed($reaSiteId)
            ? null !== ReaWritePolicy::denial($action, $state, $actor)
            : $this->curriculum->denies($state, $actor, $reaSiteId);
    }

    /**
     * The user Laminas asks about (Omeka passes its User entity, also for a
     * userIsAllowed() made for someone other than the identity); the
     * identity only when the role is a bare role id or a GenericRole.
     */
    private function actorFor(mixed $role): Actor
    {
        if (is_object($role) && method_exists($role, 'getRole') && method_exists($role, 'getId')) {
            return Actor::fromRole((string) $role->getRole(), (int) $role->getId());
        }
        return ($this->actor)();
    }
}
