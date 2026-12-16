<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Platform\User\Domain\Enum\SecurityEventKind;
use Semitexa\Platform\User\Application\Service\SecurityJournal;
use Semitexa\Platform\User\Application\Service\PasswordHasher;
use Semitexa\Platform\User\Application\Service\UserAuthenticator;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;
use Semitexa\Platform\User\Domain\Contract\PlatformUserEmailLookupInterface;
use Semitexa\Core\Tenant\Layer\TenantLayerInterface;
use Semitexa\Core\Tenant\Layer\TenantLayerValueInterface;
use Semitexa\Core\Tenant\TenantContextInterface;
use Semitexa\Platform\User\Domain\Enum\AuthFailure;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Enum\UserStatus;
use Semitexa\Platform\User\Domain\Model\PlatformUser;

final class UserAuthenticatorTest extends TestCase
{
    private const PASSWORD = 'correct-horse-battery';

    #[Test]
    public function the_right_password_is_granted_and_the_sign_in_is_recorded(): void
    {
        $repo = self::repository(self::user());
        $auth = self::authenticator($repo);

        $attempt = $auth->attempt('admin@example.test', self::PASSWORD, 'regmus');

        self::assertTrue($attempt->success);
        self::assertNotNull($attempt->user);
        self::assertNotNull($repo->updated?->getLastLoginAt());
        self::assertSame(0, $repo->updated?->getFailedAttempts());
    }

    #[Test]
    public function an_unknown_address_and_a_wrong_password_are_reported_apart_but_shown_alike(): void
    {
        $missing = self::authenticator(self::repository(null))
            ->attempt('nobody@example.test', self::PASSWORD);
        $wrong = self::authenticator(self::repository(self::user()))
            ->attempt('admin@example.test', 'not-the-password');

        // The distinction is for the log; neither is safe to put in front of an
        // anonymous visitor, or the form becomes an account-enumeration oracle.
        self::assertSame(AuthFailure::NoSuchUser, $missing->failure);
        self::assertSame(AuthFailure::WrongPassword, $wrong->failure);
        self::assertFalse($missing->failure->isSafeToDisclose());
        self::assertFalse($wrong->failure->isSafeToDisclose());
        self::assertFalse(\Semitexa\Platform\User\Domain\Enum\AuthFailure::Locked->isSafeToDisclose(), 'only an account that exists can be locked');
    }

    #[Test]
    public function repeated_failures_lock_the_account_and_the_lock_then_wins_over_the_password(): void
    {
        $repo = self::repository(self::user(failedAttempts: 2));
        $auth = self::authenticator($repo);

        $third = $auth->attempt('admin@example.test', 'wrong');

        self::assertSame(AuthFailure::Locked, $third->failure);
        self::assertNotNull($third->lockedUntil);
        self::assertTrue($repo->updated?->isLocked());

        // The correct password does not get you past a live lock.
        $locked = self::authenticator(self::repository($repo->updated))
            ->attempt('admin@example.test', self::PASSWORD);

        self::assertFalse($locked->success);
        self::assertSame(AuthFailure::Locked, $locked->failure);
    }

    #[Test]
    public function the_attempt_that_locks_the_account_is_journaled_once(): void
    {
        $journal = new class () extends SecurityJournal {
            /** @var list<SecurityEventKind> */
            public array $kinds = [];
            /** @var list<array<string, scalar|null>> */
            public array $details = [];
            /** @var list<string|null> */
            public array $keys = [];

            public function record(string $userId, string $tenantId, SecurityEventKind $kind, string $client, \DateTimeImmutable $now, array $detail = [], ?string $once = null): bool
            {
                $this->kinds[] = $kind;
                $this->details[] = $detail;
                $this->keys[] = $once;

                return true;
            }
        };
        $repo = self::repository(self::user(failedAttempts: 2));
        $auth = self::authenticator($repo);
        self::set($auth, 'journal', $journal);

        self::assertSame(AuthFailure::Locked, $auth->attempt('admin@example.test', 'wrong')->failure);
        self::assertSame([SecurityEventKind::LockedOut], $journal->kinds);
        $updated = (new \ReflectionProperty($repo, 'updated'))->getValue($repo);
        self::assertInstanceOf(PlatformUser::class, $updated);
        $until = $updated->getLockedUntil();
        self::assertNotNull($until);
        // The stored lock's end, as detail and as the key: a parallel attempt reporting the same lock writes nothing more.
        self::assertSame([$until->format(DATE_ATOM), $until->format(DATE_ATOM)], [$journal->details[0]['until'] ?? null, $journal->keys[0]]);

        // Refused while locked: not journaled again.
        $locked = self::authenticator(self::repository($updated));
        self::set($locked, 'journal', $journal);
        $locked->attempt('admin@example.test', 'wrong again');
        self::assertCount(1, $journal->kinds);
    }

    /** A lock whose write failed did not happen: nothing in the journal (review, platform-user#21). */
    #[Test]
    public function a_lock_that_could_not_be_stored_is_not_journaled(): void
    {
        $journal = new class () extends SecurityJournal {
            public int $written = 0;

            public function record(string $userId, string $tenantId, SecurityEventKind $kind, string $client, \DateTimeImmutable $now, array $detail = [], ?string $once = null): bool
            {
                ++$this->written;

                return true;
            }
        };
        $repo = self::repository(self::user(failedAttempts: 2));
        (new \ReflectionProperty($repo, 'throwOnUpdate'))->setValue($repo, true);
        $auth = self::authenticator($repo);
        self::set($auth, 'journal', $journal);

        // The answer is as before (see persist()); only the journal waits for a stored lock.
        self::assertSame(AuthFailure::Locked, $auth->attempt('admin@example.test', 'wrong')->failure);
        self::assertSame(0, $journal->written);
    }

    #[Test]
    public function a_disabled_account_is_refused_before_the_password_is_even_compared(): void
    {
        $attempt = self::authenticator(self::repository(self::user(status: UserStatus::Disabled)))
            ->attempt('admin@example.test', self::PASSWORD);

        self::assertFalse($attempt->success);
        self::assertSame(AuthFailure::Disabled, $attempt->failure);
    }

    #[Test]
    public function a_failed_bookkeeping_write_does_not_deny_a_valid_sign_in(): void
    {
        $repo = self::repository(self::user());
        $repo->throwOnUpdate = true;

        $attempt = self::authenticator($repo)->attempt('admin@example.test', self::PASSWORD);

        self::assertTrue($attempt->success);
    }

    /**
     * The site first: checked after the password, a right password for
     * another site's account was stamped as a sign-in, reset its failures
     * and answered apart from a wrong one.
     */
    #[Test]
    public function another_site_s_account_is_not_even_checked_at_this_site(): void
    {
        $repo = self::lookup([self::user()]);

        $attempt = self::authenticator($repo)->attemptAt('admin@example.test', self::PASSWORD, self::site('clinic'));

        self::assertFalse($attempt->success);
        self::assertSame(AuthFailure::NoSuchUser, $attempt->failure);
        self::assertNull($repo->updated, 'no sign-in stamp, no counter reset, no re-hash');
    }

    /** One address registered with two sites was refused at both: findByEmail() had no single answer. */
    #[Test]
    public function an_email_registered_with_two_sites_signs_in_at_each(): void
    {
        $clinic = new PlatformUser(
            id: 'u-2',
            email: 'admin@example.test',
            passwordHash: password_hash('clinic-password', PASSWORD_BCRYPT, ['cost' => 4]),
            tenantId: 'clinic',
            role: UserRole::Admin,
        );
        $repo = self::lookup([self::user(), $clinic]);

        self::assertSame('u-2', self::authenticator($repo)->attemptAt('admin@example.test', 'clinic-password', self::site('clinic'))->user?->getId());
        self::assertSame('u-1', self::authenticator($repo)->attemptAt('admin@example.test', self::PASSWORD, self::site('regmus'))->user?->getId());
        self::assertFalse(self::authenticator($repo)->attemptAt('admin@example.test', self::PASSWORD, null)->success, 'without a site, two accounts have no single answer');
    }

    /** @param list<PlatformUser> $users */
    private static function lookup(array $users): PlatformUserRepositoryInterface&PlatformUserEmailLookupInterface
    {
        return new class ($users) implements PlatformUserRepositoryInterface, PlatformUserEmailLookupInterface {
            public ?PlatformUser $updated = null;

            /** @param list<PlatformUser> $users */
            public function __construct(private array $users) {}
            public function findById(string $id): ?PlatformUser { return null; }
            public function findByEmail(string $email, ?string $tenantId = null): ?PlatformUser { return count($this->users) === 1 ? $this->users[0] : null; }
            public function findAllByEmail(string $email): array { return $this->users; }
            public function findAll(?string $tenantId = null, bool $includeDisabled = false): array { return $this->users; }
            public function save(PlatformUser $user): void {}
            public function update(PlatformUser $user): void { $this->updated = $user; }
            public function delete(string $id): void {}
        };
    }

    private static function site(string $tenantId): TenantContextInterface
    {
        return new class ($tenantId) implements TenantContextInterface {
            public function __construct(private string $id) {}
            public function getTenantId(): string { return $this->id; }
            public function isDefault(): bool { return false; }
            public function getLayer(TenantLayerInterface $layer): ?TenantLayerValueInterface { return null; }
            public function hasLayer(TenantLayerInterface $layer): bool { return false; }
        };
    }

    private static function user(
        UserStatus $status = UserStatus::Active,
        int $failedAttempts = 0,
    ): PlatformUser {
        return new PlatformUser(
            id: 'u-1',
            email: 'admin@example.test',
            passwordHash: password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]),
            tenantId: 'regmus',
            role: UserRole::Admin,
            status: $status,
            failedAttempts: $failedAttempts,
        );
    }

    /** Counted after the check, a burst of guesses was checked in full, the right password among them. */
    #[Test]
    public function once_the_attempts_are_used_up_the_right_password_is_not_even_checked(): void
    {
        $user = self::user();
        $users = new class ($user) implements PlatformUserRepositoryInterface, \Semitexa\Platform\User\Domain\Contract\FailedLoginCounterInterface {
            public function __construct(private PlatformUser $user) {}
            public function findById(string $id): ?PlatformUser { return $this->user; }
            public function findByEmail(string $email, ?string $tenantId = null): ?PlatformUser { return $this->user; }
            public function findAll(?string $tenantId = null, bool $includeDisabled = false): array { return [$this->user]; }
            public function save(PlatformUser $user): void {}
            public function update(PlatformUser $user): void {}
            public function delete(string $id): void {}
            public function reserveLoginAttempt(PlatformUser $user, int $maxAttempts): bool { return false; }
            public function lockIfExhausted(PlatformUser $user, int $maxAttempts, int $lockSeconds): ?PlatformUser { return $this->user; }
        };

        $attempt = self::authenticator($users)->attempt('admin@example.test', self::PASSWORD);

        self::assertFalse($attempt->success);
        self::assertSame(AuthFailure::Locked, $attempt->failure);
    }

    /**
     * A counter that throws lets the attempt through uncounted: the lockout
     * is off while it fails, and the log was silent about it.
     */
    #[Test]
    public function a_failing_attempt_counter_is_logged_not_silent(): void
    {
        $user = self::user();
        $users = new class ($user) implements PlatformUserRepositoryInterface, \Semitexa\Platform\User\Domain\Contract\FailedLoginCounterInterface {
            public bool $reserve = true;
            public function __construct(private PlatformUser $user) {}
            public function findById(string $id): ?PlatformUser { return $this->user; }
            public function findByEmail(string $email, ?string $tenantId = null): ?PlatformUser { return $this->user; }
            public function findAll(?string $tenantId = null, bool $includeDisabled = false): array { return [$this->user]; }
            public function save(PlatformUser $user): void {}
            public function update(PlatformUser $user): void {}
            public function delete(string $id): void {}
            public function reserveLoginAttempt(PlatformUser $user, int $maxAttempts): bool
            {
                if ($this->reserve) {
                    throw new \RuntimeException('lock wait timeout');
                }

                return false;
            }
            public function lockIfExhausted(PlatformUser $user, int $maxAttempts, int $lockSeconds): ?PlatformUser { throw new \RuntimeException('deadlock'); }
        };
        $log = sys_get_temp_dir() . '/user-authenticator-' . bin2hex(random_bytes(6)) . '.log';
        $previous = ini_get('error_log');
        ini_set('error_log', $log);
        try {
            $wrong = self::authenticator($users)->attempt('admin@example.test', 'not-the-password');
            $users->reserve = false;
            $exhausted = self::authenticator($users)->attempt('admin@example.test', self::PASSWORD);
            $lines = array_map(
                static fn (string $line): string => (string) preg_replace('/^\[[^\]]*\] /', '', $line),
                file($log, FILE_IGNORE_NEW_LINES) ?: [],
            );
        } finally {
            ini_set('error_log', $previous === false ? '' : $previous);
            @unlink($log);
        }

        self::assertSame(AuthFailure::WrongPassword, $wrong->failure, 'sign-in is not blocked by the counter');
        self::assertSame(AuthFailure::Locked, $exhausted->failure);
        self::assertSame([
            '[Semitexa] Login attempt could not be counted; the lockout does not limit it user=u-1 error=lock wait timeout',
            '[Semitexa] Lockout after a failed login could not be written user=u-1 error=deadlock',
            '[Semitexa] Lock of an account out of attempts could not be written; it stays refused until one is user=u-1 error=deadlock',
        ], $lines);
    }

    private static function repository(?PlatformUser $user): PlatformUserRepositoryInterface
    {
        return new class ($user) implements PlatformUserRepositoryInterface {
            public ?PlatformUser $updated = null;
            public bool $throwOnUpdate = false;

            public function __construct(private ?PlatformUser $user) {}

            public function findById(string $id): ?PlatformUser
            {
                return $this->user;
            }

            public function findByEmail(string $email, ?string $tenantId = null): ?PlatformUser
            {
                return $this->user;
            }

            public function findAll(?string $tenantId = null, bool $includeDisabled = false): array
            {
                return $this->user === null ? [] : [$this->user];
            }

            public function save(PlatformUser $user): void {}

            public function update(PlatformUser $user): void
            {
                if ($this->throwOnUpdate) {
                    throw new \RuntimeException('database is away');
                }

                $this->updated = $user;
            }

            public function delete(string $id): void {}
        };
    }

    private static function authenticator(PlatformUserRepositoryInterface $users): UserAuthenticator
    {
        $auth = new UserAuthenticator();

        self::set($auth, 'users', $users);
        self::set($auth, 'hasher', new PasswordHasher());
        self::set($auth, 'maxAttempts', 3);
        self::set($auth, 'lockSeconds', 900);

        return $auth;
    }

    private static function set(object $target, string $property, mixed $value): void
    {
        $ref = new \ReflectionProperty($target, $property);
        $ref->setValue($target, $value);
    }
}
