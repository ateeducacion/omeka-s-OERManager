<?php

declare(strict_types=1);

namespace OERManager\Listener;

use OERManager\Service\Curriculum\CurriculumProtection;
use OERManager\Service\ReaSite;
use OERManager\Service\Workflow\Actor;
use OERManager\Service\Workflow\ReaState;
use OERManager\Service\Workflow\ReaStateReader;
use OERManager\Service\Workflow\ReaWritePolicy;
use OERManager\Service\Workflow\WorkflowScope;
use Omeka\Api\Exception\PermissionDeniedException;

/**
 * Layer 2 of the REA write governance (spec §9.2): the authoritative check,
 * for EVERY role, on api.hydrate.pre (create and update of items and media)
 * and api.delete.pre. Layer 1 mirrors it for the REA roles so Omeka's UI
 * hides what this refuses; other roles keep their ACL rules untouched (spec
 * F12) and are refused here. Creates of governed items are decided after
 * hydration (ReaWriteGuard), since nothing is governed before.
 */
final class ReaWriteGate
{
    /** @param \Closure(): Actor $actor */
    public function __construct(
        private readonly ReaStateReader $reader,
        private readonly ReaSite $reaSite,
        private readonly WorkflowScope $scope,
        private readonly \Closure $actor,
        private readonly CurriculumProtection $curriculum,
        private readonly ?object $logger = null
    ) {
    }

    public function beforeHydrate(object $event): void
    {
        $entity = $event->getParam('entity');
        $request = $event->getParam('request');
        if (!is_object($entity) || !is_object($request)) {
            return;
        }
        $resourceId = method_exists($entity, 'getResourceId') ? $entity->getResourceId() : get_class($entity);
        if ('Omeka\Entity\Item' === $resourceId && null !== $entity->getId()) {
            $this->check(ReaWritePolicy::EDIT, $this->reader->item((int) $entity->getId()));
            return;
        }
        if ('Omeka\Entity\Media' === $resourceId) {
            $state = $this->mediaItem($entity, $request);
            if (null !== $state) {
                $this->check(ReaWritePolicy::MEDIA, $state);
            }
        }
    }

    public function beforeDelete(object $event): void
    {
        $request = $event->getParam('request');
        if (!is_object($request) || null === $request->getId()) {
            return;
        }
        $id = $this->deleteId($request->getId());
        if (null === $id) {
            // Criteria Omeka may resolve to any entity: only administrators pass.
            if (Actor::ADMIN !== ($this->actor)()->kind) {
                throw new PermissionDeniedException(ReaWritePolicy::message(ReaWritePolicy::ROLE));
            }
            return;
        }
        match ($request->getResource()) {
            'items' => $this->check(ReaWritePolicy::DELETE, $this->reader->item($id)),
            'media' => $this->check(ReaWritePolicy::MEDIA, $this->reader->itemOfMedia($id)),
            default => null,
        };
    }

    /** Scalar numeric id, or criteria whose only key is 'id'; null for any other shape. */
    private function deleteId(mixed $id): ?int
    {
        if (is_array($id)) {
            $id = array_keys($id) === ['id'] ? $id['id'] : null;
        }
        return is_int($id) || (is_string($id) && ctype_digit($id)) ? (int) $id : null;
    }

    private function mediaItem(object $media, object $request): ?ReaState
    {
        if (null !== $media->getId()) {
            return $this->reader->itemOfMedia((int) $media->getId());
        }
        $item = method_exists($media, 'getItem') ? $media->getItem() : null;
        $itemId = $item?->getId() ?? ($request->getValue('o:item')['o:id'] ?? null);
        return null === $itemId ? null : $this->reader->item((int) $itemId);
    }

    private function check(string $action, ReaState $state): void
    {
        if ($this->scope->covers($state->id)) {
            return;
        }
        $reaSiteId = $this->reaSite->governingSiteId();
        $actor = ($this->actor)();
        if (!$state->governed($reaSiteId)) {
            if ($this->curriculum->denies($state, $actor, $reaSiteId)) {
                $this->refuse($action, $state, $actor, 'curriculum', CurriculumProtection::MESSAGE);
            }
            return;
        }
        $code = ReaWritePolicy::denial($action, $state, $actor);
        if (null !== $code) {
            $this->refuse($action, $state, $actor, $code, ReaWritePolicy::message($code));
        }
    }

    private function refuse(string $action, ReaState $state, Actor $actor, string $code, string $message): never
    {
        $this->logger?->warn(sprintf(
            'OERManager: REA write refused (user %s, %s, item %d, %s, %s)',
            $actor->userId ?? '-',
            $actor->kind,
            (int) $state->id,
            $action,
            $code
        ));
        throw new PermissionDeniedException($message);
    }
}
