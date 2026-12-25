<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Semitexa\Auth\Application\Service\AuthSessionWriter;
use Semitexa\Auth\Application\Service\SessionAuthHandler;
use Semitexa\Core\Session\Session;
use Semitexa\Core\Session\SessionHandlerInterface;
use Semitexa\Core\Session\SessionInterface;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\OrmManager;
use Semitexa\Platform\User\Application\Service\PasswordHasher;
use Semitexa\Platform\User\Application\Service\PlatformUserProvider;
use Semitexa\Platform\User\Application\Service\SignInRegistry;
use Semitexa\Platform\User\Application\Service\UserAuthenticator;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;
use Semitexa\Platform\User\Domain\Enum\SignInState;
use Semitexa\Platform\User\Domain\Enum\UserStatus;
use Semitexa\Platform\User\Domain\Model\PlatformUser;

/**
 * An account that was disabled and let in again: no session from before works, whether or not it was
 * used meanwhile (tk-visitor-session-outlives-a-disable, tk-sign-in-in-flight-outlives-a-disable).
 */
final class DisabledAccountSessionsTest extends TestCase
{
    private const LIFETIME = 3600;

    private OrmManager $orm;

    private SignInRegistry $registry;

    private PlatformUserRepositoryInterface $users;

    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->now = new \DateTimeImmutable('2026-12-25 12:00:00');
        $this->orm = new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true));
        $this->orm->getAdapter()->execute(
            'CREATE TABLE platform_user_sign_in (
                handle_hash CHAR(64) PRIMARY KEY, id CHAR(32) NOT NULL UNIQUE, user_id VARCHAR(36) NOT NULL,
                tenant_id VARCHAR(64) NOT NULL, credential_version INT NOT NULL DEFAULT 0,
                started_at DATETIME NOT NULL, last_seen_at DATETIME NOT NULL, client VARCHAR(64) NOT NULL,
                ended_at DATETIME NULL, ended_reason VARCHAR(32) NULL
            )',
        );
        $this->registry = new SignInRegistry();
        self::set($this->registry, 'orm', $this->orm);
        $anna = new PlatformUser(id: 'anna', email: 'anna@museum.test', passwordHash: password_hash('correct-horse-battery', PASSWORD_BCRYPT, ['cost' => 4]), tenantId: 'museum');
        $this->users = new class ($anna) implements PlatformUserRepositoryInterface {
            public function __construct(private PlatformUser $user) {}
            public function findById(string $id): ?PlatformUser { return $this->user->getId() === $id ? $this->user : null; }
            public function findByEmail(string $email, ?string $tenantId = null): ?PlatformUser { return $this->user; }
            public function findAll(?string $tenantId = null, bool $includeDisabled = false): array { return [$this->user]; }
            public function save(PlatformUser $user): void { $this->user = $user; }
            public function update(PlatformUser $user): void { $this->user = $user; }
            public function delete(string $id): void {}
        };
    }

    protected function tearDown(): void
    {
        $this->orm->shutdown();
    }

    /** The site's own sign-in is in no table that could be swept. */
    #[Test]
    public function a_visitor_s_session_that_slept_through_a_disable_is_over(): void
    {
        $session = $this->siteSession();
        self::assertSame('anna', $this->visitorOf($session));

        $this->switchTo(UserStatus::Disabled);
        $this->switchTo(UserStatus::Active);

        self::assertNull($this->visitorOf($session));
        self::assertSame('anna', $this->visitorOf($this->siteSession()), 'she signs in again');
    }

    /** Its rows are ended with the disable: this one was not, as when the database was away for the sweep. */
    #[Test]
    public function a_console_session_that_no_sweep_ended_is_over(): void
    {
        $handle = $this->registry->open($this->anna(), 'Firefox on Linux', self::LIFETIME, $this->now);
        self::assertSame(SignInState::Live, $this->registry->check($handle, $this->anna(), self::LIFETIME, $this->now));
        self::assertCount(1, $this->registry->list($this->anna(), $handle, self::LIFETIME, $this->now));

        $this->switchTo(UserStatus::Disabled);
        $this->switchTo(UserStatus::Active);

        self::assertSame(SignInState::None, $this->registry->check($handle, $this->anna(), self::LIFETIME, $this->now));
        self::assertSame([], $this->registry->list($this->anna(), $handle, self::LIFETIME, $this->now), 'nor is it shown as one of hers');
    }

    /** The password was right a moment ago: switched off and on between that and the write of the session, both sweeps miss it. */
    #[Test]
    public function a_sign_in_on_its_way_through_a_disable_and_an_enable_opens_no_session(): void
    {
        $authenticator = new UserAuthenticator();
        self::set($authenticator, 'users', $this->users);
        self::set($authenticator, 'hasher', new PasswordHasher());
        self::set($authenticator, 'maxAttempts', 3);
        self::set($authenticator, 'lockSeconds', 900);
        $granted = $authenticator->attempt('anna@museum.test', 'correct-horse-battery', 'museum')->user;
        self::assertNotNull($granted);

        $this->switchTo(UserStatus::Disabled);
        $this->registry->endAll('anna', SignInRegistry::ENDED_DISABLED, $this->now);
        $this->registry->endAll('anna', SignInRegistry::ENDED_DISABLED, $this->now);
        $this->switchTo(UserStatus::Active);
        $handle = $this->registry->open($granted, 'Firefox on Linux', self::LIFETIME, $this->now);

        self::assertSame(SignInState::None, $this->registry->check($handle, $this->anna(), self::LIFETIME, $this->now));
        $now = $this->registry->open($this->anna(), 'Firefox on Linux', self::LIFETIME, $this->now);
        self::assertSame(SignInState::Live, $this->registry->check($now, $this->anna(), self::LIFETIME, $this->now), 'she signs in again');
    }

    /** Nothing but the account being switched off or on signs anybody out: a role, a name, a sign-up confirmed. */
    #[Test]
    #[TestWith([UserStatus::Active, UserStatus::Disabled, 1])]
    #[TestWith([UserStatus::Disabled, UserStatus::Active, 1])]
    #[TestWith([UserStatus::Active, UserStatus::Active, 0])]
    #[TestWith([UserStatus::Disabled, UserStatus::Disabled, 0])]
    #[TestWith([UserStatus::Pending, UserStatus::Active, 0])]
    public function a_status_raises_the_credential_version_when_it_lets_nobody_in_or_lets_them_in_again(UserStatus $from, UserStatus $to, int $raised): void
    {
        $user = new PlatformUser(id: 'anna', email: 'anna@museum.test', passwordHash: 'x', tenantId: 'museum', status: $from, credentialVersion: 4);

        self::assertSame([$to, 4 + $raised], [$user->withStatus($to)->getStatus(), $user->withStatus($to)->getCredentialVersion()]);
    }

    private function switchTo(UserStatus $status): void
    {
        $this->users->update($this->anna()->withStatus($status));
    }

    private function anna(): PlatformUser
    {
        $anna = $this->users->findById('anna');
        self::assertNotNull($anna);

        return $anna;
    }

    /** A session she signed in with on the site. */
    private function siteSession(): SessionInterface
    {
        $provider = new PlatformUserProvider();
        self::set($provider, 'users', $this->users);
        $writer = new AuthSessionWriter();
        self::set($writer, 'users', $provider);
        $session = new Session(bin2hex(random_bytes(16)), new class implements SessionHandlerInterface {
            public function read(string $sessionId): array { return []; }
            public function write(string $sessionId, array $data, int $lifetimeSeconds = 3600): void {}
            public function destroy(string $sessionId): void {}
        }, 'semitexa_session');
        $writer->setAuthenticated($session, 'anna', 'password');

        return $session;
    }

    /** Whom a request with this session is from, for the site. */
    private function visitorOf(SessionInterface $session): ?string
    {
        $provider = new PlatformUserProvider();
        self::set($provider, 'users', $this->users);
        $handler = new SessionAuthHandler();
        self::set($handler, 'session', $session);
        self::set($handler, 'userProvider', $provider);
        $result = $handler->handle(new \stdClass());

        return $result?->success === true ? $result->user?->getId() : null;
    }

    private static function set(object $target, string $property, mixed $value): void
    {
        (new \ReflectionProperty($target, $property))->setValue($target, $value);
    }
}
