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
        if (!in_array($kind, [self::ADMIN, self::CURATOR, self::PROPOSER, self::OTHER], true)) {
            throw new \InvalidArgumentException(sprintf('Unknown actor kind "%s".', $kind));
        }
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

    /**
     * Reads the identity on EVERY call, never at registration: the ACL is
     * built at bootstrap, before anyone has logged in.
     *
     * @return \Closure(): self
     */
    public static function resolver(object $authenticationService): \Closure
    {
        return static function () use ($authenticationService): self {
            $identity = $authenticationService->getIdentity();
            return self::fromRole(
                $identity ? (string) $identity->getRole() : null,
                $identity ? (int) $identity->getId() : null
            );
        };
    }

    public function owns(ReaState $state): bool
    {
        return null !== $this->userId && $state->ownerId === $this->userId;
    }
}
