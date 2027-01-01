<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Domain\Model;

use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Enum\UserStatus;

/**
 * A person who signs in.
 *
 * The raw password is never held here, only its hash. {@see verifyPassword()} is the
 * single place that compares, so no call site is tempted to do it with `===`.
 *
 * Tenant binding is a plain string rather than a relation on purpose: tenants in
 * Semitexa are declared in the environment (TENANT_*_DOMAINS), not in a table, so
 * a foreign key would point at nothing. An empty tenant id means "not bound to
 * one site" and is only meaningful together with {@see UserRole::Owner}.
 */
final readonly class PlatformUser
{
    public function __construct(
        private string $id,
        private string $email,
        private string $passwordHash,
        private string $displayName = '',
        private string $tenantId = '',
        private UserRole $role = UserRole::Editor,
        private UserStatus $status = UserStatus::Active,
        private \DateTimeImmutable $createdAt = new \DateTimeImmutable(),
        private ?\DateTimeImmutable $updatedAt = null,
        private ?\DateTimeImmutable $lastLoginAt = null,
        private int $failedAttempts = 0,
        private ?\DateTimeImmutable $lockedUntil = null,
        /**
         * Someone else chose this password, so its owner has not: the fact, not the policy that
         * follows from it. Cleared the moment the owner sets one ({@see withPasswordHash()}).
         */
        private bool $passwordIssuedByOperator = false,
        /**
         * What a session was signed in with. Every new password raises it, and {@see withStatus()}, and a session that
         * recorded a lower one is over: a password is changed or reset by someone who suspects another session.
         */
        private int $credentialVersion = 0,
        /**
         * The row as it was read, for the store's optimistic lock: a write made from an older read is refused. Without it
         * a failed sign-in that read the row before a password change wrote the old hash and version back after it.
         */
        private int $rowVersion = 0,
        /** {@see isLetInAnew()} */
        private bool $letInAnew = false,
        /** {@see getTokensCountFrom()} */
        private ?\DateTimeImmutable $tokensCountFrom = null,
    ) {}

    public function getId(): string
    {
        return $this->id;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    /** '' for an account without a password, which signs in through an outside provider only: no password opens it. */
    public function getPasswordHash(): string
    {
        return $this->passwordHash;
    }

    public function getDisplayName(): string
    {
        return $this->displayName !== '' ? $this->displayName : $this->email;
    }

    /** Given another address, made an owner or let in since it was read: the store looks who else has the address there. */
    public function isLetInAnew(): bool
    {
        return $this->letInAnew;
    }

    /** Empty string = bound to no single tenant (see {@see isOwner()}). */
    public function getTenantId(): string
    {
        return $this->tenantId;
    }

    public function getRole(): UserRole
    {
        return $this->role;
    }

    public function getStatus(): UserStatus
    {
        return $this->status;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): ?\DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function getLastLoginAt(): ?\DateTimeImmutable
    {
        return $this->lastLoginAt;
    }

    public function getFailedAttempts(): int
    {
        return $this->failedAttempts;
    }

    public function getLockedUntil(): ?\DateTimeImmutable
    {
        return $this->lockedUntil;
    }

    public function isOwner(): bool
    {
        return $this->role->isOwner();
    }

    /** True while a lockout from repeated failures is still in force. */
    public function isLocked(?\DateTimeImmutable $now = null): bool
    {
        if ($this->lockedUntil === null) {
            return false;
        }

        return $this->lockedUntil > ($now ?? new \DateTimeImmutable());
    }

    /** Both conditions that must hold before a password is even compared: together, so no caller forgets one. */
    public function canAuthenticate(?\DateTimeImmutable $now = null): bool
    {
        return $this->status->canAuthenticate() && !$this->isLocked($now);
    }

    /** Constant-time comparison of one attempt against the stored hash. */
    public function verifyPassword(#[\SensitiveParameter] string $rawPassword): bool
    {
        if ($this->passwordHash === '' || $rawPassword === '') {
            return false;
        }

        return password_verify($rawPassword, $this->passwordHash);
    }

    /**
     * True while the account still carries a password somebody else chose. DELIBERATELY NOT part of
     * {@see canAuthenticate()}: refusing the sign-in would leave the person unable to reach the one thing that clears
     * the flag. It obliges the SURFACE: whatever admits the session must allow the password change and nothing else
     * until {@see withPasswordHash()} clears it. semitexa/os does that in OsAdminGate; a console without such a gate
     * lets a flagged account work normally, and the flag then means nothing.
     */
    public function isPasswordIssuedByOperator(): bool
    {
        return $this->passwordIssuedByOperator;
    }

    public function getCredentialVersion(): int
    {
        return $this->credentialVersion;
    }

    /**
     * A token made before this second acts as the account no more. The write that ends them all stores it, so it
     * holds also when whoever has to revoke them could not be told; one of the same second may be made after it.
     */
    public function getTokensCountFrom(): ?\DateTimeImmutable
    {
        return $this->tokensCountFrom;
    }

    public function getRowVersion(): int
    {
        return $this->rowVersion;
    }

    /**
     * The owner set their own password, so nothing is owed any more. Every path that sets a hash goes through this:
     * a flag that one of them forgot to clear would demand, again and again, a change the person had just made.
     *
     * @param bool $endsTokens it was set without the old one, so whatever acts for the account ends with that
     */
    public function withPasswordHash(string $passwordHash, bool $endsTokens = false): self
    {
        return $this->with(
            passwordHash: $passwordHash,
            failedAttempts: 0,
            clearLock: true,
            passwordIssuedByOperator: false,
            credentialVersion: $this->credentialVersion + 1,
            tokensCountFrom: $endsTokens ? new \DateTimeImmutable('@' . time()) : null, // whole seconds, as it is stored
        );
    }

    /**
     * The SAME password, hashed with today's cost parameters: it ends no session and settles no obligation. Through
     * withPasswordHash() a sign-in that upgraded an operator-issued hash cleared the flag to replace it.
     */
    public function withRehashedPassword(string $passwordHash): self
    {
        return $this->with(passwordHash: $passwordHash);
    }

    /** An operator issued this password; its owner has to replace it. */
    public function withPasswordIssuedByOperator(string $passwordHash): self
    {
        return $this->withPasswordHash($passwordHash, endsTokens: true)->with(passwordIssuedByOperator: true);
    }

    /**
     * Disabled, or let in again, the account ends every session it has, the site's own too, which no table
     * lists: each holds the credential version of its sign-in. The status refuses them only while it is off:
     * one that made no request until then worked again, and so did a sign-in checked before and written after.
     * Its tokens end with them ({@see getTokensCountFrom()}).
     */
    public function withStatus(UserStatus $status): self
    {
        $ends = $status !== $this->status && in_array(UserStatus::Disabled, [$status, $this->status], true);

        return $this->with(
            status: $status,
            credentialVersion: $ends ? $this->credentialVersion + 1 : null,
            letInAnew: $status !== $this->status && $status->canAuthenticate(),
            tokensCountFrom: $ends ? new \DateTimeImmutable('@' . time()) : null,
        );
    }

    public function withRole(UserRole $role): self
    {
        return $this->with(role: $role, letInAnew: $role->isOwner() && !$this->isOwner());
    }

    public function withDisplayName(string $displayName): self
    {
        return $this->with(displayName: $displayName);
    }

    /** The address the account signs in with; whoever changes it asks AccountEmail, which checks it and records it. */
    public function withEmail(string $email): self
    {
        return $this->with(email: $email, letInAnew: $email !== $this->email);
    }

    /**
     * Records a successful sign-in. Made with the password it clears the failure counters; without it, through an
     * outside provider, what was counted against guesses of the password, a lock too, stays as it is.
     */
    public function withSuccessfulLogin(?\DateTimeImmutable $at = null, bool $withPassword = true): self
    {
        return $this->with(lastLoginAt: $at ?? new \DateTimeImmutable(), failedAttempts: $withPassword ? 0 : null, clearLock: $withPassword);
    }

    /**
     * Records one failed attempt, locking the account once the threshold is reached. A new instance keeps the
     * decision in the model rather than in whichever handler happened to catch the failure.
     */
    public function withFailedLogin(int $maxAttempts, int $lockSeconds, ?\DateTimeImmutable $now = null): self
    {
        $now ??= new \DateTimeImmutable();
        // A lockout that ran out starts the count again, or one miss after it
        // locked again for the full window, for good.
        $expired = $this->lockedUntil !== null && $this->lockedUntil <= $now;
        $attempts = ($expired ? 0 : $this->failedAttempts) + 1;

        return $this->with(
            failedAttempts: $attempts,
            lockedUntil: $attempts >= $maxAttempts
                ? $now->add(new \DateInterval('PT' . max(1, $lockSeconds) . 'S'))
                : ($expired ? null : $this->lockedUntil),
            clearLock: $expired && $attempts < $maxAttempts,
        );
    }

    private function with(
        ?string $passwordHash = null,
        ?string $displayName = null,
        ?UserRole $role = null,
        ?UserStatus $status = null,
        ?\DateTimeImmutable $lastLoginAt = null,
        ?int $failedAttempts = null,
        ?\DateTimeImmutable $lockedUntil = null,
        bool $clearLock = false,
        ?bool $passwordIssuedByOperator = null,
        ?int $credentialVersion = null,
        ?string $email = null,
        bool $letInAnew = false,
        ?\DateTimeImmutable $tokensCountFrom = null,
    ): self {
        return new self(
            id: $this->id,
            email: $email ?? $this->email,
            passwordHash: $passwordHash ?? $this->passwordHash,
            displayName: $displayName ?? $this->displayName,
            tenantId: $this->tenantId,
            role: $role ?? $this->role,
            status: $status ?? $this->status,
            createdAt: $this->createdAt,
            updatedAt: new \DateTimeImmutable(),
            lastLoginAt: $lastLoginAt ?? $this->lastLoginAt,
            failedAttempts: $failedAttempts ?? $this->failedAttempts,
            lockedUntil: $clearLock ? null : ($lockedUntil ?? $this->lockedUntil),
            passwordIssuedByOperator: $passwordIssuedByOperator ?? $this->passwordIssuedByOperator,
            credentialVersion: $credentialVersion ?? $this->credentialVersion,
            rowVersion: $this->rowVersion,
            letInAnew: $letInAnew || $this->letInAnew,
            tokensCountFrom: $tokensCountFrom ?? $this->tokensCountFrom,
        );
    }
}
