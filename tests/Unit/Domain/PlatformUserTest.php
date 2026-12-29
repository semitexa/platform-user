<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Tests\Unit\Domain;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Enum\UserStatus;
use Semitexa\Platform\User\Domain\Model\PlatformUser;

final class PlatformUserTest extends TestCase
{
    private static function user(
        string $password = 'correct-horse-battery',
        UserStatus $status = UserStatus::Active,
        int $failedAttempts = 0,
        ?\DateTimeImmutable $lockedUntil = null,
    ): PlatformUser {
        return new PlatformUser(
            id: 'u-1',
            email: 'admin@example.test',
            passwordHash: password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]),
            displayName: '',
            tenantId: 'regmus',
            role: UserRole::Admin,
            status: $status,
            failedAttempts: $failedAttempts,
            lockedUntil: $lockedUntil,
        );
    }

    #[Test]
    public function a_correct_password_verifies_and_a_wrong_one_does_not(): void
    {
        $user = self::user();

        self::assertTrue($user->verifyPassword('correct-horse-battery'));
        self::assertFalse($user->verifyPassword('correct-horse-batterY'));
        self::assertFalse($user->verifyPassword(''));
    }

    #[Test]
    public function the_account_locks_only_once_the_threshold_is_reached(): void
    {
        $user = self::user(failedAttempts: 3);

        $fourth = $user->withFailedLogin(maxAttempts: 5, lockSeconds: 900);
        self::assertSame(4, $fourth->getFailedAttempts());
        self::assertFalse($fourth->isLocked());

        $fifth = $fourth->withFailedLogin(maxAttempts: 5, lockSeconds: 900);
        self::assertSame(5, $fifth->getFailedAttempts());
        self::assertTrue($fifth->isLocked());
        self::assertFalse($fifth->canAuthenticate());
    }

    #[Test]
    public function an_expired_lock_no_longer_blocks(): void
    {
        $expired = self::user(lockedUntil: new \DateTimeImmutable('-1 second'));

        self::assertFalse($expired->isLocked());
        self::assertTrue($expired->canAuthenticate());
    }

    /** One miss after a lockout ran out locked again for the full window: one request per window kept anybody out. */
    #[Test]
    public function a_miss_after_a_lockout_ran_out_starts_the_count_again(): void
    {
        $after = self::user(failedAttempts: 5, lockedUntil: new \DateTimeImmutable('-1 second'))->withFailedLogin(maxAttempts: 5, lockSeconds: 900);

        self::assertSame(1, $after->getFailedAttempts());
        self::assertFalse($after->isLocked());
        self::assertNull($after->getLockedUntil());
    }

    #[Test]
    public function unrelated_edits_do_not_quietly_lift_an_active_lock(): void
    {
        // The obvious implementation of a copy-with helper drops any field the
        // caller did not name. For a lock that means renaming someone unlocks
        // their account, which is exactly the kind of silent grant nobody goes
        // looking for.
        $locked = self::user(failedAttempts: 5, lockedUntil: new \DateTimeImmutable('+10 minutes'));

        self::assertTrue($locked->withDisplayName('Renamed')->isLocked());
        self::assertTrue($locked->withRole(UserRole::Editor)->isLocked());
        self::assertTrue($locked->withStatus(UserStatus::Active)->isLocked());
    }

    #[Test]
    public function a_new_password_and_a_successful_sign_in_both_clear_the_lock(): void
    {
        $locked = self::user(failedAttempts: 5, lockedUntil: new \DateTimeImmutable('+10 minutes'));

        $rekeyed = $locked->withPasswordHash(password_hash('a-brand-new-one', PASSWORD_BCRYPT, ['cost' => 4]));
        self::assertFalse($rekeyed->isLocked());
        self::assertSame(0, $rekeyed->getFailedAttempts());
        self::assertTrue($rekeyed->verifyPassword('a-brand-new-one'));

        $signedIn = $locked->withSuccessfulLogin();
        self::assertFalse($signedIn->isLocked());
        self::assertSame(0, $signedIn->getFailedAttempts());
        self::assertNotNull($signedIn->getLastLoginAt());
    }

    #[Test]
    public function a_disabled_account_cannot_authenticate_even_with_the_right_password(): void
    {
        $disabled = self::user(status: UserStatus::Disabled);

        self::assertTrue($disabled->verifyPassword('correct-horse-battery'));
        self::assertFalse($disabled->canAuthenticate());
    }

    #[Test]
    public function every_new_password_raises_the_credential_version_and_a_rehash_does_not(): void
    {
        $user = self::user();
        $operatorIssued = $user->withPasswordIssuedByOperator(password_hash('issued-by-operator', PASSWORD_BCRYPT, ['cost' => 4]));
        $chosen = $operatorIssued->withPasswordHash(password_hash('chosen-by-owner', PASSWORD_BCRYPT, ['cost' => 4]));

        self::assertSame(0, $user->getCredentialVersion());
        self::assertSame(1, $operatorIssued->getCredentialVersion());
        self::assertSame(2, $chosen->getCredentialVersion());

        // Same password, new cost: no session ends and the owner still owes
        // their own password (a rehash through withPasswordHash cleared it).
        $rehashed = $operatorIssued->withRehashedPassword(password_hash('issued-by-operator', PASSWORD_BCRYPT, ['cost' => 5]));
        self::assertSame(1, $rehashed->getCredentialVersion());
        self::assertTrue($rehashed->isPasswordIssuedByOperator());
        self::assertTrue($rehashed->verifyPassword('issued-by-operator'));
    }

    /** Set in the write that ends them all, and kept by every write after it; the holder's own new password leaves the tokens. */
    #[Test]
    public function what_ends_the_tokens_of_an_account_says_from_when_they_count(): void
    {
        $started = new \DateTimeImmutable();
        $user = self::user();
        $hash = password_hash('another-long-password', PASSWORD_BCRYPT, ['cost' => 4]);
        self::assertNull($user->getTokensCountFrom());
        foreach ([$user->withPasswordHash($hash), $user->withRehashedPassword($hash), $user->withRole(UserRole::Admin), $user->withSuccessfulLogin(), $user->withStatus($user->getStatus())] as $keeps) {
            self::assertNull($keeps->getTokensCountFrom());
        }
        foreach ([
            'reset' => $user->withPasswordHash($hash, endsTokens: true),
            'given by an operator' => $user->withPasswordIssuedByOperator($hash),
            'switched off' => $user->withStatus(UserStatus::Disabled),
        ] as $how => $ends) {
            self::assertGreaterThanOrEqual($started->getTimestamp(), $ends->getTokensCountFrom()?->getTimestamp(), $how);
            self::assertSame('000000', $ends->getTokensCountFrom()?->format('u'), $how . ': the same before it is stored and after');
            self::assertSame($ends->getTokensCountFrom(), $ends->withPasswordHash($hash)->withFailedLogin(1, 60)->withEmail('b@example.test')->getTokensCountFrom(), $how);
        }
        $letIn = new PlatformUser('u-1', 'a@example.test', 'x', status: UserStatus::Disabled);
        self::assertNotNull($letIn->withStatus(UserStatus::Active)->getTokensCountFrom(), 'none made while it was off');
        self::assertNull((new PlatformUser('u-1', 'a@example.test', 'x', status: UserStatus::Pending))->withStatus(UserStatus::Active)->getTokensCountFrom());
    }

    #[Test]
    public function the_display_name_falls_back_to_the_address(): void
    {
        self::assertSame('admin@example.test', self::user()->getDisplayName());
    }
}
