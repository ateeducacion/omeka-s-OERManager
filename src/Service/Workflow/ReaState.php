<?php

declare(strict_types=1);

namespace OERManager\Service\Workflow;

/** The stored state of one item, as the write policy reads it (spec §5.1). */
final class ReaState
{
    public const DRAFT = 'draft';
    public const PROPOSED = 'proposed';
    public const REJECTED = 'rejected';
    public const PUBLISHED = 'published';
    public const OUT_OF_FLOW = 'out_of_flow';
    public const DISCARDED = 'discarded';

    public readonly ?string $status;

    /** @var list<int> */
    public readonly array $siteIds;

    /** @param list<int> $siteIds */
    public function __construct(
        public readonly ?int $id,
        public readonly ?string $classTerm,
        array $siteIds,
        ?string $status,
        public readonly bool $isPublic,
        public readonly ?int $ownerId
    ) {
        $this->siteIds = array_values(array_map('intval', $siteIds));
        $this->status = WorkflowStatus::normalize($status);
    }

    public static function none(): self
    {
        return new self(null, null, [], null, false, null);
    }

    public function governed(?int $reaSiteId): bool
    {
        return null !== $this->id
            && GovernedRea::is($this->classTerm, $this->siteIds, null !== $this->status, $reaSiteId);
    }

    public function state(): string
    {
        return match (true) {
            WorkflowStatus::DISCARDED === $this->status => self::DISCARDED,
            WorkflowStatus::PUBLISHED === $this->status => self::PUBLISHED,
            $this->isPublic => self::OUT_OF_FLOW,
            WorkflowStatus::PROPOSED === $this->status => self::PROPOSED,
            WorkflowStatus::REJECTED === $this->status => self::REJECTED,
            default => self::DRAFT,
        };
    }
}
