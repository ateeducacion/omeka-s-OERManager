<?php

declare(strict_types=1);

namespace OERManager\Listener;

use OERManager\Service\Curriculum\CurriculumProtection;
use OERManager\Service\ReaSite;
use OERManager\Service\Workflow\Actor;
use OERManager\Service\Workflow\GovernedRea;
use OERManager\Service\Workflow\ReaState;
use OERManager\Service\Workflow\ReaStateReader;
use OERManager\Service\Workflow\ReaWritePolicy;
use OERManager\Service\Workflow\StatusGuard;
use OERManager\Service\Workflow\WorkflowScope;

/**
 * Layer 3 of the REA write governance (spec §6, §9.2), on api.hydrate.post:
 * what needs the stored state AND the hydrated one. An error here makes
 * Omeka refresh the entity and refuse the write (AbstractEntityAdapter::
 * hydrateEntity); normalisations (born private, media following the item,
 * REA site on create) change the entity in place, like deriveSubject.
 */
final class ReaWriteGuard
{
    /**
     * @param \Closure(): Actor $actor
     * @param \Closure(int): object $siteReference
     */
    public function __construct(
        private readonly ReaStateReader $reader,
        private readonly ReaSite $reaSite,
        private readonly WorkflowScope $scope,
        private readonly \Closure $actor,
        private readonly \Closure $siteReference,
        private readonly CurriculumProtection $curriculum,
        private readonly ?object $logger = null
    ) {
    }

    public function afterHydrateItem(object $event): void
    {
        $entity = $event->getParam('entity');
        $request = $event->getParam('request');
        $errors = $event->getParam('errorStore');
        if (!is_object($entity) || !is_object($request) || !method_exists($entity, 'getSites')) {
            return;
        }
        $isCreate = 'create' === $request->getOperation();
        $id = null === $entity->getId() ? null : (int) $entity->getId();
        $before = null === $id ? ReaState::none() : $this->reader->item($id);
        if (null !== $id) {
            // The stored state changes with this write (or is refused): never
            // leave a memo behind, whichever way this method returns.
            $this->reader->forget($id);
        }
        $reaSiteId = $this->reaSite->governingSiteId();
        $actor = ($this->actor)();
        $class = StatusGuard::term($entity->getResourceClass());

        // 1. REA site on create (spec §9.3).
        if (
            $isCreate && null !== $reaSiteId && GovernedRea::CLASS_TERM === $class
            && in_array($actor->kind, [Actor::PROPOSER, Actor::CURATOR], true)
            && !$entity->getSites()->containsKey($reaSiteId)
        ) {
            $entity->getSites()->set($reaSiteId, ($this->siteReference)($reaSiteId));
        }

        $after = $this->hydrated($entity, $id, $class);
        // A REA role never creates a term or an axis, nor turns an item into one (ADR-0039).
        if ($this->curriculum->deniesResult($entity, $after, $actor, $reaSiteId)) {
            if (null === $errors) {
                throw new \Omeka\Api\Exception\PermissionDeniedException(CurriculumProtection::MESSAGE);
            }
            $errors->addError('o:resource_class', CurriculumProtection::MESSAGE);
            return;
        }

        $governedBefore = $before->governed($reaSiteId);
        $governedAfter = GovernedRea::is($after->classTerm, $after->siteIds, null !== $after->status, $reaSiteId);
        if (!$governedBefore && !$governedAfter) {
            return;
        }
        $scoped = $this->scope->covers($id);

        // 2. Create: permission, then born private (spec §6.1).
        if ($isCreate) {
            if ($this->refuse(ReaWritePolicy::CREATE, $before, $actor, $errors, 'o:resource_class', $id)) {
                return;
            }
            if (Actor::ADMIN !== $actor->kind && $entity->isPublic()) {
                $entity->setIsPublic(false);
            }
        }

        if (!$isCreate && !$scoped) {
            // 3. Boundary. Turning an existing item into a REA is a creation.
            if (
                !$governedBefore && $governedAfter
                && $this->refuse(ReaWritePolicy::CREATE, $before, $actor, $errors, 'o:resource_class', $id)
            ) {
                return;
            }
            if (
                $governedBefore && !$governedAfter
                && $this->refuse(ReaWritePolicy::LEAVE, $before, $actor, $errors, 'o:resource_class', $id)
            ) {
                return;
            }
            if (
                !$governedBefore && $before->isPublic
                && $this->refuse(ReaWritePolicy::ENTER_PUBLIC, $before, $actor, $errors, 'o:resource_class', $id)
            ) {
                return;
            }
            // 4. Visibility.
            if (
                $before->isPublic !== (bool) $entity->isPublic()
                && $this->refuse(ReaWritePolicy::VISIBILITY, $before, $actor, $errors, 'o:is_public', $id)
            ) {
                return;
            }
        }

        // 5. Owner.
        if (
            !$isCreate && $before->ownerId !== $after->ownerId
            && $this->refuse(ReaWritePolicy::OWNER, $before, $actor, $errors, 'o:owner', $id)
        ) {
            return;
        }

        // 6. Media follow the item (spec §6.2, D7).
        foreach ($entity->getMedia() as $media) {
            $media->setIsPublic((bool) $entity->isPublic());
        }
    }

    public function afterHydrateMedia(object $event): void
    {
        $media = $event->getParam('entity');
        if (!is_object($media) || !method_exists($media, 'getItem')) {
            return;
        }
        $item = $media->getItem();
        if (!is_object($item) || null === $item->getId()) {
            return; // a new item: afterHydrateItem derives its media
        }
        $state = $this->reader->item((int) $item->getId());
        if ($state->governed($this->reaSite->governingSiteId())) {
            $media->setIsPublic($state->isPublic);
        }
    }

    private function hydrated(object $entity, ?int $id, ?string $class): ReaState
    {
        $siteIds = [];
        foreach ($entity->getSites() as $site) {
            $siteIds[] = (int) $site->getId();
        }
        $status = StatusGuard::fromEntityValues($entity->getValues())['curation:status'][0]['text'] ?? null;
        $owner = $entity->getOwner();
        return new ReaState(
            $id,
            $class,
            $siteIds,
            $status,
            (bool) $entity->isPublic(),
            $owner ? (int) $owner->getId() : null
        );
    }

    private function refuse(
        string $action,
        ReaState $before,
        Actor $actor,
        ?object $errors,
        string $key,
        ?int $id
    ): bool {
        $code = ReaWritePolicy::denial($action, $before, $actor);
        if (null === $code) {
            return false;
        }
        $this->logger?->warn(sprintf(
            'OERManager: REA write refused (user %s, %s, item %s, %s, %s)',
            $actor->userId ?? '-',
            $actor->kind,
            $id ?? 'new',
            $action,
            $code
        ));
        if (null === $errors) {
            throw new \Omeka\Api\Exception\PermissionDeniedException(ReaWritePolicy::message($code));
        }
        $errors->addError($key, ReaWritePolicy::message($code));
        return true;
    }
}
