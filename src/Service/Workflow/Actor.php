<?php

declare(strict_types=1);

namespace OERManager\Service\Workflow;

use OERManager\Permissions\ReaAcl;

/** Who writes, as the write policy sees it (spec §5.1). No identity is `other` (fail closed). */
final class Actor
{
    public const ADMIN = 'admin';
    public const CURATOR = 'curator';
    public const PROPOSER = 'proposer';
    public const OTHER = 'other';

    public function __construct(public readonly string $kind, public readonly ?int $userId)
    {
    }

    public static function fromRole(?string $role, ?int $userId): self
    {
        $kind = match ($role) {
            'global_admin' => self::ADMIN,
            ReaAcl::CURATOR => self::CURATOR,
            ReaAcl::PROPOSER => self::PROPOSER,
            default => self::OTHER,
        };
        return new self($kind, $userId);
    }

    public function owns(ReaState $state): bool
    {
        return null !== $this->userId && $state->ownerId === $this->userId;
    }
}
