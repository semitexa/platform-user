<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Auth;

use Semitexa\Auth\Domain\Contract\CredentialStampedInterface;
use Semitexa\Core\Auth\AuthenticatableInterface;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Semitexa\Platform\User\Domain\Model\UserAct;

/**
 * What the pipeline sees once someone is signed in.
 *
 * Handlers reach the tenant and role through this rather than re-reading the
 * database: `$context->authResult?->user instanceof UserPrincipal`.
 */
final readonly class UserPrincipal implements AuthenticatableInterface, CredentialStampedInterface
{
    /** @param UserAct|null $act the act under way when it is an owner acting as this user ({@see \Semitexa\Platform\User\Application\Service\ActingAsUser}) */
    public function __construct(
        public PlatformUser $user,
        public ?UserAct $act = null,
    ) {}

    /** Whether an owner is acting as this user: what belongs to the account alone is then refused. */
    public function isActedAs(): bool
    {
        return $this->act !== null;
    }

    public function getId(): string
    {
        return $this->user->getId();
    }

    public function getAuthIdentifierName(): string
    {
        return 'platform_user_id';
    }

    public function getAuthIdentifier(): string
    {
        return $this->user->getId();
    }

    /** Empty string = bound to no single tenant (owner). */
    public function getTenantId(): string
    {
        return $this->user->getTenantId();
    }

    public function isOwner(): bool
    {
        return $this->user->isOwner();
    }

    /** Raised by every new password, and when the account is disabled or let in again: a session signed in before ends (SessionAuthHandler). */
    public function credentialStamp(): string
    {
        return (string) $this->user->getCredentialVersion();
    }

    public function getDisplayName(): string
    {
        return $this->user->getDisplayName();
    }
}
