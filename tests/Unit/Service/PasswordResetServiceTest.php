<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Tests\Unit\Service;

use Semitexa\Core\Event\EventDispatcherInterface;
use Semitexa\Core\Auth\Event\UserPasswordReset;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Exception\StaleAggregateException;
use Semitexa\Core\Log\LoggerInterface;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\OrmManager;
use Semitexa\Platform\User\Application\Service\PasswordHasher;
use Semitexa\Platform\User\Application\Service\PasswordResetService;
use Semitexa\Platform\User\Application\Service\PasswordResetTokenStore;
use Semitexa\Platform\User\Application\Service\SecurityJournal;
use Semitexa\Platform\User\Application\Service\SignInRegistry;
use Semitexa\Platform\User\Application\Service\UnconfiguredPasswordResetMailer;
use Semitexa\Platform\User\Domain\Contract\PasswordResetMailerInterface;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;
use Semitexa\Platform\User\Domain\Enum\PasswordResetOutcome;
use Semitexa\Platform\User\Domain\Enum\SecurityEventKind;
use Semitexa\Platform\User\Domain\Enum\SignInState;
use Semitexa\Platform\User\Domain\Enum\UserStatus;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Semitexa\Platform\User\Domain\Model\SecurityEvent;

/**
 * The reset backend behind platform.forgot-password / platform.reset-password
 * (tk-parity-password-reset), on a real token table in in-memory SQLite.
 */
final class PasswordResetServiceTest extends TestCase
{
    private const OLD = 'correct-horse-battery';
    private const NEW = 'a-brand-new-passphrase';

    private OrmManager $orm;
    private PasswordResetTokenStore $tokens;
    /** @var list<array{user: PlatformUser, token: string, expiresAt: \DateTimeImmutable}> */
    private array $sent = [];
    private \DateTimeImmutable $now;
    /** @var list<array{string, array<string, mixed>}> */
    private array $errors = [];

    protected function setUp(): void
    {
        $this->orm = new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true));
        $this->orm->getAdapter()->execute(
            'CREATE TABLE platform_user_password_reset (
                token_hash CHAR(64) PRIMARY KEY, user_id VARCHAR(36) NOT NULL, tenant_id VARCHAR(64) NOT NULL,
                created_at DATETIME NOT NULL, expires_at DATETIME NOT NULL, used_at DATETIME NULL,
                credential_version INT NOT NULL DEFAULT 0
            )',
        );
        $this->tokens = new PasswordResetTokenStore();
        self::set($this->tokens, 'orm', $this->orm);
        $this->now = new \DateTimeImmutable('2026-10-20 12:00:00');
    }

    protected function tearDown(): void
    {
        $this->orm->shutdown();
    }

    #[Test]
    public function a_link_resets_the_password_once_and_clears_the_lockout(): void
    {
        $users = self::users(self::user(failedAttempts: 5, lockedUntil: new \DateTimeImmutable('2026-10-20 13:00:00')));
        $service = $this->service($users);

        $service->request('Admin@Example.test ', null, $this->now);
        self::assertCount(1, $this->sent);
        $token = $this->sent[0]['token'];
        self::assertSame('2026-10-20 13:00:00', $this->sent[0]['expiresAt']->format('Y-m-d H:i:s'));
        self::assertGreaterThanOrEqual(43, strlen($token));
        $rows = $this->rowsWhere('1 = 1');
        self::assertCount(1, $rows);
        self::assertSame(hash('sha256', $token), $rows[0]['token_hash']);
        self::assertStringNotContainsString($token, (string) json_encode($rows), 'the table holds the hash, never the token');

        $result = $service->reset($token, self::NEW, $this->now->modify('+10 minutes'));

        self::assertTrue($result->succeeded());
        $updated = $users->findById('u-1');
        self::assertNotNull($updated);
        self::assertTrue($updated->verifyPassword(self::NEW));
        self::assertFalse($updated->verifyPassword(self::OLD));
        self::assertSame(0, $updated->getFailedAttempts());
        self::assertFalse($updated->isLocked($this->now));
        self::assertNotNull($updated->getTokensCountFrom(), 'also where nobody can be told to end its tokens');

        self::assertSame(
            PasswordResetOutcome::InvalidToken,
            $service->reset($token, 'yet-another-passphrase', $this->now->modify('+11 minutes'))->outcome,
            'a link works once',
        );
    }

    #[Test]
    public function a_reset_ends_every_session_and_the_journal_says_so(): void
    {
        $this->orm->getAdapter()->execute(
            'CREATE TABLE platform_user_sign_in (
                handle_hash CHAR(64) PRIMARY KEY, id CHAR(32) NOT NULL UNIQUE, user_id VARCHAR(36) NOT NULL,
                tenant_id VARCHAR(64) NOT NULL, credential_version INT NOT NULL DEFAULT 0,
                started_at DATETIME NOT NULL, last_seen_at DATETIME NOT NULL, client VARCHAR(64) NOT NULL,
                ended_at DATETIME NULL, ended_reason VARCHAR(32) NULL
            )',
        );
        $this->orm->getAdapter()->execute(
            'CREATE TABLE platform_user_security_event (
                id CHAR(32) PRIMARY KEY, user_id VARCHAR(36) NOT NULL, tenant_id VARCHAR(64) NOT NULL,
                kind VARCHAR(32) NOT NULL, at DATETIME NOT NULL, client VARCHAR(64) NOT NULL, detail TEXT NOT NULL
            )',
        );
        $journal = new SecurityJournal();
        self::set($journal, 'orm', $this->orm);
        $signIns = new SignInRegistry();
        self::set($signIns, 'orm', $this->orm);
        self::set($signIns, 'journal', $journal);
        $users = self::users(self::user());
        $service = $this->service($users);
        self::set($service, 'journal', $journal);
        self::set($service, 'signIns', $signIns);
        $user = $users->findById('u-1');
        self::assertNotNull($user);
        $laptop = $signIns->open($user, 'Firefox on Linux', 3600, $this->now);
        $signIns->open($user, 'Safari on iOS', 3600, $this->now);
        // Signed in with the new password before the sweep ran: the reset did not supersede it (review, platform-user#21).
        $successor = $user->withPasswordHash('new-hash');
        $fresh = $signIns->open($successor, 'Chrome on Android', 3600, $this->now);

        $service->request('admin@example.test', null, $this->now);
        self::assertTrue($service->reset($this->sent[0]['token'], self::NEW, $this->now->modify('+5 minutes'), 'Chrome on Android')->succeeded());

        self::assertSame(SignInState::None, $signIns->check($laptop, $user, 3600, $this->now->modify('+6 minutes')));
        self::assertSame(SignInState::Live, $signIns->check($fresh, $successor, 3600, $this->now->modify('+6 minutes')));
        self::assertSame(
            [['client' => 'Chrome on Android', 'ended_reason' => null], ['client' => 'Firefox on Linux', 'ended_reason' => 'password_changed'], ['client' => 'Safari on iOS', 'ended_reason' => 'password_changed']],
            $this->orm->getAdapter()->execute('SELECT client, ended_reason FROM platform_user_sign_in ORDER BY client')->fetchAll(),
        );
        $events = $journal->of('u-1');
        self::assertSame(
            [SecurityEventKind::PasswordReset, SecurityEventKind::SignedIn, SecurityEventKind::SignedIn, SecurityEventKind::SignedIn],
            array_map(static fn (SecurityEvent $e): SecurityEventKind => $e->kind, $events),
        );
        self::assertSame('Chrome on Android', $events[0]->client);
        self::assertSame(['sessions_ended' => 2], $events[0]->detail);
    }

    #[Test]
    public function a_reset_tells_of_it_once_and_a_refused_link_tells_nothing(): void
    {
        $users = self::users(self::user());
        $service = $this->service($users);
        $sent = [];
        self::set($service, 'events', self::resetEvents($sent));

        self::assertSame(PasswordResetOutcome::InvalidToken, $service->reset('no-such-link', self::NEW, $this->now)->outcome);
        self::assertSame([], $sent);

        $service->request('admin@example.test', null, $this->now);
        self::assertTrue($service->reset($this->sent[0]['token'], self::NEW, $this->now->modify('+1 minute'))->succeeded());
        self::assertEquals([new UserPasswordReset('u-1', self::user()->getTenantId())], $sent);
    }

    #[Test]
    public function a_reset_is_told_of_even_when_the_other_links_cannot_be_used_up(): void
    {
        $users = self::users(self::user());
        $service = $this->service($users);
        $sent = [];
        self::set($service, 'events', self::resetEvents($sent));
        $service->request('admin@example.test', null, $this->now);
        $service->request('admin@example.test', null, $this->now);
        self::assertCount(2, $this->sent);
        // Using up the second link fails, after the first has reset the password (review, platform-user#25).
        $this->orm->getAdapter()->execute(sprintf(
            "CREATE TRIGGER other_links_down BEFORE UPDATE ON platform_user_password_reset WHEN OLD.token_hash = '%s' BEGIN SELECT RAISE(ABORT, 'down'); END",
            hash('sha256', $this->sent[1]['token']),
        ));

        try {
            $service->reset($this->sent[0]['token'], self::NEW, $this->now->modify('+1 minute'));
            self::fail('the failure to use up the other links is not swallowed');
        } catch (\Throwable $e) {
            self::assertStringContainsString('down', $e->getMessage());
        }

        self::assertTrue($users->findById('u-1')?->verifyPassword(self::NEW));
        self::assertEquals([new UserPasswordReset('u-1', self::user()->getTenantId())], $sent);
    }

    #[Test]
    public function a_link_sent_for_the_new_password_while_the_reset_finishes_stays_good(): void
    {
        $users = self::users(self::user());
        $service = $this->service($users);
        $service->request('admin@example.test', null, $this->now);
        self::assertCount(1, $this->sent);
        // While the reset is told of, the person asks for another link: it is for the new password.
        self::set($service, 'events', new class ($service, $this->now) implements EventDispatcherInterface {
            public function __construct(private PasswordResetService $service, private \DateTimeImmutable $now) {}
            /** @param array<string, mixed> $payload */
            public function create(string $eventClass, array $payload): object
            {
                return new $eventClass();
            }
            public function dispatch(object $event): void
            {
                $this->service->request('admin@example.test', null, $this->now->modify('+2 minutes'));
            }
            public function addPostDispatchHook(callable $hook): void {}
        });

        self::assertTrue($service->reset($this->sent[0]['token'], self::NEW, $this->now->modify('+1 minute'))->succeeded());
        self::assertCount(2, $this->sent);

        $ignored = [];
        self::set($service, 'events', self::resetEvents($ignored));
        self::assertTrue(
            $service->reset($this->sent[1]['token'], 'a-third-passphrase-here', $this->now->modify('+3 minutes'))->succeeded(),
            'the link sent for the new password was not used up by the reset before it',
        );
    }

    #[Test]
    public function a_reset_whose_tokens_could_not_be_ended_stands_and_its_journal_says_so(): void
    {
        $this->orm->getAdapter()->execute(
            'CREATE TABLE platform_user_security_event (
                id CHAR(32) PRIMARY KEY, user_id VARCHAR(36) NOT NULL, tenant_id VARCHAR(64) NOT NULL,
                kind VARCHAR(32) NOT NULL, at DATETIME NOT NULL, client VARCHAR(64) NOT NULL, detail TEXT NOT NULL
            )',
        );
        $journal = new SecurityJournal();
        self::set($journal, 'orm', $this->orm);
        $users = self::users(self::user());
        $service = $this->service($users);
        self::set($service, 'journal', $journal);
        $sent = [];
        $failWith = new \RuntimeException('the token store is down');
        self::set($service, 'events', self::resetEvents($sent, $failWith));

        $service->request('admin@example.test', null, $this->now);
        self::assertTrue($service->reset($this->sent[0]['token'], self::NEW, $this->now->modify('+1 minute'))->succeeded());

        self::assertTrue($users->findById('u-1')?->verifyPassword(self::NEW));
        $events = $journal->of('u-1');
        self::assertCount(1, $events);
        self::assertSame(['sessions_ended' => 0, 'tokens_ended' => false], $events[0]->detail);
    }

    #[Test]
    public function an_expired_or_unknown_link_resets_nothing(): void
    {
        $users = self::users(self::user());
        $service = $this->service($users);
        $service->request('admin@example.test', null, $this->now);
        $token = $this->sent[0]['token'];

        self::assertSame(PasswordResetOutcome::InvalidToken, $service->reset($token, self::NEW, $this->now->modify('+1 hour'))->outcome);
        self::assertSame(PasswordResetOutcome::InvalidToken, $service->reset('not-a-token', self::NEW, $this->now)->outcome);
        self::assertSame(PasswordResetOutcome::InvalidToken, $service->reset('', self::NEW, $this->now)->outcome);
        self::assertTrue($users->findById('u-1')?->verifyPassword(self::OLD));
    }

    #[Test]
    public function a_refused_password_leaves_the_link_working(): void
    {
        $users = self::users(self::user());
        $service = $this->service($users);
        $service->request('admin@example.test', null, $this->now);
        $token = $this->sent[0]['token'];

        $refused = $service->reset($token, 'short', $this->now);

        self::assertSame(PasswordResetOutcome::PasswordRejected, $refused->outcome);
        self::assertNotNull($refused->passwordProblem);
        self::assertTrue($service->reset($token, self::NEW, $this->now)->succeeded());
    }

    #[Test]
    public function a_reset_uses_up_every_other_link_of_the_account(): void
    {
        $users = self::users(self::user());
        $service = $this->service($users);
        $service->request('admin@example.test', null, $this->now);
        $service->request('admin@example.test', null, $this->now->modify('+1 minute'));
        [$first, $second] = [$this->sent[0]['token'], $this->sent[1]['token']];

        self::assertTrue($service->reset($second, self::NEW, $this->now->modify('+2 minutes'))->succeeded());
        self::assertSame(PasswordResetOutcome::InvalidToken, $service->reset($first, 'someone-elses-choice', $this->now->modify('+3 minutes'))->outcome);
        self::assertTrue($users->findById('u-1')?->verifyPassword(self::NEW));
    }

    /** Only the reset flow revoked links: an attacker's live link outlived a change meant to lock them out. */
    #[Test]
    public function a_password_set_any_other_way_voids_the_links_sent_before(): void
    {
        $users = self::users(self::user());
        $service = $this->service($users);
        $sent = [];
        self::set($service, 'events', self::resetEvents($sent));
        $service->request('admin@example.test', null, $this->now);
        $user = $users->findById('u-1');
        self::assertNotNull($user);
        $users->update($user->withPasswordHash((new PasswordHasher())->hash('changed-in-the-console')));

        self::assertSame(PasswordResetOutcome::InvalidToken, $service->reset($this->sent[0]['token'], self::NEW, $this->now->modify('+1 minute'))->outcome);
        self::assertSame([], $sent, 'a link of a superseded version tells of no reset');
    }

    #[Test]
    public function an_unknown_or_disabled_address_gets_no_link_and_the_same_silence(): void
    {
        $this->service(self::users(null))->request('nobody@example.test', null, $this->now);
        $this->service(self::users(self::user(status: UserStatus::Disabled)))->request('admin@example.test', null, $this->now);

        self::assertSame([], $this->sent);
        self::assertSame([], $this->rowsWhere('1 = 1'));
    }

    #[Test]
    public function an_account_gets_at_most_the_limit_of_links_per_window(): void
    {
        $service = $this->service(self::users(self::user()));

        for ($i = 0; $i < 5; $i++) {
            $service->request('admin@example.test', null, $this->now->modify("+{$i} minutes"));
        }
        self::assertCount(3, $this->sent, 'three per fifteen minutes by default');

        $service->request('admin@example.test', null, $this->now->modify('+16 minutes'));
        self::assertCount(4, $this->sent, 'the window moves on');
    }

    #[Test]
    public function a_mailer_that_fails_answers_like_an_unknown_address_and_is_logged(): void
    {
        $mailer = new class () implements PasswordResetMailerInterface {
            public string $token = '';

            public function sendResetLink(PlatformUser $user, string $token, \DateTimeImmutable $expiresAt): void
            {
                $this->token = $token;
                throw new \RuntimeException('SMTP is down');
            }
        };

        // A 500 for real addresses and silence for unknown ones would say
        // which addresses have accounts.
        $this->service(self::users(self::user()), $mailer)->request('admin@example.test', null, $this->now);

        self::assertCount(1, $this->errors);
        self::assertStringContainsString('SMTP is down', (string) json_encode($this->errors));
        self::assertNotSame('', $mailer->token);
        self::assertStringNotContainsString($mailer->token, (string) json_encode($this->errors), 'the log never holds the token');
    }

    #[Test]
    public function without_a_mailer_every_request_is_refused_alike(): void
    {
        $service = $this->service(self::users(null), new UnconfiguredPasswordResetMailer());

        // The same refusal for an address with no account: answering only for
        // real ones would tell which addresses exist.
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(PasswordResetMailerInterface::class);

        $service->request('nobody@example.test', null, $this->now);
    }

    /** @return list<array<string, mixed>> */
    private function rowsWhere(string $condition): array
    {
        return $this->orm->getAdapter()->query('SELECT * FROM platform_user_password_reset WHERE ' . $condition)->fetchAll();
    }

    private function service(PlatformUserRepositoryInterface $users, ?PasswordResetMailerInterface $mailer = null): PasswordResetService
    {
        $service = new PasswordResetService();
        self::set($service, 'users', $users);
        self::set($service, 'hasher', self::hasher());
        self::set($service, 'tokens', $this->tokens);
        self::set($service, 'mailer', $mailer ?? new class ($this->sent) implements PasswordResetMailerInterface {
            /** @param list<array{user: PlatformUser, token: string, expiresAt: \DateTimeImmutable}> $sent */
            public function __construct(private array &$sent) {}

            public function sendResetLink(PlatformUser $user, string $token, \DateTimeImmutable $expiresAt): void
            {
                $this->sent[] = ['user' => $user, 'token' => $token, 'expiresAt' => $expiresAt];
            }
        });
        self::set($service, 'logger', new class ($this->errors) implements LoggerInterface {
            /** @param list<array{string, array<string, mixed>}> $errors */
            public function __construct(private array &$errors) {}

            public function error(string $message, array $context = []): void
            {
                $this->errors[] = [$message, $context];
            }

            public function critical(string $message, array $context = []): void
            {
                $this->errors[] = [$message, $context];
            }

            public function warning(string $message, array $context = []): void {}

            public function info(string $message, array $context = []): void {}

            public function notice(string $message, array $context = []): void {}

            public function debug(string $message, array $context = []): void {}
        });
        self::set($service, 'ttlSeconds', 3600);
        self::set($service, 'maxRequests', 3);
        self::set($service, 'windowSeconds', 900);

        return $service;
    }

    private static function hasher(): PasswordHasher
    {
        $hasher = new PasswordHasher();
        // The cheapest Argon2 cost: the test is about the links, not the hash.
        self::set($hasher, 'memoryKb', 8);
        self::set($hasher, 'timeCost', 1);

        return $hasher;
    }

    private static function user(
        UserStatus $status = UserStatus::Active,
        int $failedAttempts = 0,
        ?\DateTimeImmutable $lockedUntil = null,
    ): PlatformUser {
        return new PlatformUser(
            id: 'u-1',
            email: 'admin@example.test',
            passwordHash: password_hash(self::OLD, PASSWORD_BCRYPT, ['cost' => 4]),
            tenantId: 'regmus',
            status: $status,
            failedAttempts: $failedAttempts,
            lockedUntil: $lockedUntil,
        );
    }

    /**
     * A password set elsewhere between the reset's read and its write: the
     * row's version refuses the reset's write, and nothing else happens. Two
     * password writes never share a credential version, so the sweep's bound
     * cannot spare the other write's sessions (review, platform-user#22).
     */
    #[Test]
    public function a_reset_that_lost_to_another_password_write_changes_nothing(): void
    {
        $users = new class (self::user()) implements PlatformUserRepositoryInterface {
            public int $writes = 0;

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
                // The token was written by request(); the reset's password write comes later and loses.
                if ($user->getPasswordHash() !== $this->user?->getPasswordHash()) {
                    throw new StaleAggregateException('another write landed first');
                }
                ++$this->writes;
                $this->user = $user;
            }

            public function delete(string $id): void
            {
                $this->user = null;
            }
        };
        $service = $this->service($users);
        $sent = [];
        self::set($service, 'events', self::resetEvents($sent));
        $signIns = new class () extends SignInRegistry {
            public int $sweeps = 0;

            public function endAll(string $userId, string $reason, \DateTimeImmutable $now, ?int $signedInUnder = null): int
            {
                ++$this->sweeps;

                return 0;
            }
        };
        self::set($service, 'signIns', $signIns);

        $service->request('admin@example.test', null, $this->now);
        self::assertFalse($service->reset($this->sent[0]['token'], self::NEW, $this->now->modify('+5 minutes'))->succeeded());
        self::assertSame(0, $signIns->sweeps);
        self::assertTrue($users->findById('u-1')?->verifyPassword(self::OLD) ?? false);
        self::assertSame([], $sent, 'a reset that lost tells of none');
    }

    /** The email changed between the request's read and its mail: no working link goes to the old address. */
    #[Test]
    public function a_link_is_not_mailed_to_an_address_the_account_no_longer_has(): void
    {
        $users = new class (self::user()) implements PlatformUserRepositoryInterface {
            public function __construct(private readonly PlatformUser $asRead) {}

            public function findById(string $id): PlatformUser { return $this->asRead->withEmail('new@example.test'); }
            public function findByEmail(string $email, ?string $tenantId = null): PlatformUser { return $this->asRead; }
            public function findAll(?string $tenantId = null, bool $includeDisabled = false): array { return []; }
            public function save(PlatformUser $user): void {}
            public function update(PlatformUser $user): void {}
            public function delete(string $id): void {}
        };
        $service = $this->service($users);

        $fresh = $this->tokens->issue('u-1', '', $this->now, $this->now->modify('+1 hour'));
        $service->request('admin@example.test', null, $this->now);

        self::assertSame([], $this->sent);
        self::assertCount(1, $this->rowsWhere('used_at IS NOT NULL'), 'issued, and ended at once');
        self::assertNotNull($this->tokens->claim($fresh, $this->now), 'a link sent to the new address meanwhile');
        self::assertSame([], $this->errors);
    }

    private static function users(?PlatformUser $user): PlatformUserRepositoryInterface
    {
        return new class ($user) implements PlatformUserRepositoryInterface {
            public function __construct(private ?PlatformUser $user) {}

            public function findById(string $id): ?PlatformUser
            {
                return $this->user?->getId() === $id ? $this->user : null;
            }

            public function findByEmail(string $email, ?string $tenantId = null): ?PlatformUser
            {
                return $this->user?->getEmail() === $email ? $this->user : null;
            }

            public function findAll(?string $tenantId = null, bool $includeDisabled = false): array
            {
                return $this->user === null ? [] : [$this->user];
            }

            public function save(PlatformUser $user): void
            {
                $this->user = $user;
            }

            public function update(PlatformUser $user): void
            {
                $this->user = $user;
            }

            public function delete(string $id): void
            {
                $this->user = null;
            }
        };
    }

    private static function set(object $target, string $property, mixed $value): void
    {
        (new \ReflectionProperty($target, $property))->setValue($target, $value);
    }

    /**
     * A dispatcher that keeps what it was given in $sent, or throws $failWith as a listener would.
     *
     * @param list<object> $sent
     */
    private static function resetEvents(array &$sent, ?\Throwable &$failWith = null): EventDispatcherInterface
    {
        return new class ($sent, $failWith) implements EventDispatcherInterface {
            /** @param list<object> $sent */
            public function __construct(private array &$sent, private ?\Throwable &$failWith) {}

            /** @param array<string, mixed> $payload */
            public function create(string $eventClass, array $payload): object
            {
                return new $eventClass();
            }

            public function dispatch(object $event): void
            {
                if ($this->failWith !== null) {
                    throw $this->failWith;
                }
                $this->sent[] = $event;
            }

            public function addPostDispatchHook(callable $hook): void {}
        };
    }
}
