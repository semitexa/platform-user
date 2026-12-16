<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\OrmManager;
use Semitexa\Platform\User\Application\Service\SignInRegistry;
use Semitexa\Platform\User\Domain\Enum\SignInState;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Semitexa\Platform\User\Domain\Model\SignIn;
use Semitexa\Platform\User\Domain\Service\SignInClient;

/**
 * An account sees the sessions it is signed in with and ends them
 * (tk-osbase-account-security, provider half).
 */
final class SignInRegistryTest extends TestCase
{
    private const LIFETIME = 3600;

    private OrmManager $orm;
    private SignInRegistry $registry;
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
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
        (new \ReflectionProperty($this->registry, 'orm'))->setValue($this->registry, $this->orm);
        $this->now = new \DateTimeImmutable('2026-12-16 12:00:00');
    }

    protected function tearDown(): void
    {
        $this->orm->shutdown();
    }

    #[Test]
    public function a_session_is_live_until_it_is_ended_and_belongs_to_its_account_only(): void
    {
        $a = self::user('a');
        $handle = $this->registry->open($a, 'Firefox on Linux', self::LIFETIME, $this->now);

        self::assertSame(SignInState::Live, $this->registry->check($handle, $a, self::LIFETIME, $this->now));
        self::assertSame(SignInState::None, $this->registry->check($handle, self::user('b'), self::LIFETIME, $this->now), 'another account holding the handle');
        self::assertSame(SignInState::None, $this->registry->check('not-a-handle', $a, self::LIFETIME, $this->now));
        self::assertSame(SignInState::None, $this->registry->check('', $a, self::LIFETIME, $this->now));

        self::assertTrue($this->registry->endThis($handle, SignInRegistry::ENDED_SIGNED_OUT, $this->now));
        self::assertSame(SignInState::None, $this->registry->check($handle, $a, self::LIFETIME, $this->now));
        self::assertFalse($this->registry->endThis($handle, SignInRegistry::ENDED_SIGNED_OUT, $this->now), 'ended once');
    }

    #[Test]
    public function the_handle_is_kept_only_as_its_hash(): void
    {
        $handle = $this->registry->open(self::user('a'), 'Chrome on macOS', self::LIFETIME, $this->now);
        $row = $this->orm->getAdapter()->execute('SELECT * FROM platform_user_sign_in')->fetchOne();

        self::assertIsArray($row);
        self::assertSame(hash('sha256', $handle), $row['handle_hash']);
        $stored = json_encode($row);
        self::assertIsString($stored);
        self::assertStringContainsString('Chrome on macOS', $stored, 'the row was read');
        self::assertStringNotContainsString($handle, $stored);
        self::assertGreaterThanOrEqual(40, strlen($handle), '32 random bytes');
    }

    #[Test]
    public function the_list_shows_the_account_s_own_live_sessions_and_marks_this_one(): void
    {
        $a = self::user('a');
        $laptop = $this->registry->open($a, 'Firefox on Linux', self::LIFETIME, $this->now->modify('-2 hours'));
        $phone = $this->registry->open($a, 'Safari on iOS', self::LIFETIME, $this->now->modify('-10 minutes'));
        $old = $this->registry->open($a, 'Edge on Windows', self::LIFETIME, $this->now->modify('-3 hours'));
        $this->registry->open(self::user('b'), 'Chrome on Android', self::LIFETIME, $this->now);
        // The laptop was used a minute ago; the old one not within the lifetime.
        self::assertSame(SignInState::Live, $this->registry->check($laptop, $a, 3 * 3600, $this->now->modify('-1 minute')));

        $list = $this->registry->list($a, $phone, self::LIFETIME, $this->now);

        self::assertSame(['Firefox on Linux', 'Safari on iOS'], array_map(static fn (SignIn $s): string => $s->client, $list));
        self::assertSame([false, true], array_map(static fn (SignIn $s): bool => $s->current, $list));
        self::assertCount(2, $list);
        foreach ($list as $session) {
            self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $session->id);
            self::assertNotSame('', $laptop . $phone . $old);
            self::assertStringNotContainsString($session->id, $laptop . $phone . $old, 'the id is not the handle');
        }
        self::assertSame([], $this->registry->list(self::user('nobody'), '', self::LIFETIME, $this->now));
    }

    #[Test]
    public function an_account_ends_one_session_by_its_id_or_all_the_others(): void
    {
        $a = self::user('a');
        $here = $this->registry->open($a, 'Firefox on Linux', self::LIFETIME, $this->now);
        $there = $this->registry->open($a, 'Safari on iOS', self::LIFETIME, $this->now);
        $third = $this->registry->open($a, 'Chrome on Windows', self::LIFETIME, $this->now);
        $b = $this->registry->open(self::user('b'), 'Chrome on Android', self::LIFETIME, $this->now);
        $thereId = $this->idOf('a', $there);

        self::assertFalse($this->registry->end('b', $thereId, SignInRegistry::ENDED_BY_ACCOUNT, $this->now), 'not by another account');
        self::assertSame(SignInState::Live, $this->registry->check($there, $a, self::LIFETIME, $this->now));
        self::assertTrue($this->registry->end('a', $thereId, SignInRegistry::ENDED_BY_ACCOUNT, $this->now));
        self::assertSame(SignInState::None, $this->registry->check($there, $a, self::LIFETIME, $this->now));

        self::assertSame(1, $this->registry->endOthers('a', $here, SignInRegistry::ENDED_BY_ACCOUNT, $this->now), 'the third; the ended one stays ended');
        self::assertSame(SignInState::Live, $this->registry->check($here, $a, self::LIFETIME, $this->now));
        self::assertSame(SignInState::None, $this->registry->check($third, $a, self::LIFETIME, $this->now));
        self::assertSame(SignInState::Live, $this->registry->check($b, self::user('b'), self::LIFETIME, $this->now), 'another account keeps its own');
    }

    #[Test]
    public function a_new_password_ends_every_other_session_and_the_one_that_set_it_stays(): void
    {
        $a = self::user('a');
        $here = $this->registry->open($a, 'Firefox on Linux', self::LIFETIME, $this->now);
        $there = $this->registry->open($a, 'Safari on iOS', self::LIFETIME, $this->now);
        $changed = $a->withPasswordHash('new');

        // Even before anything is ended, the old credential version is no session.
        self::assertSame(SignInState::None, $this->registry->check($there, $changed, self::LIFETIME, $this->now));
        self::assertTrue($this->registry->keepOnly($here, $changed, $a->getCredentialVersion(), SignInRegistry::ENDED_PASSWORD, $this->now));
        self::assertSame(SignInState::Live, $this->registry->check($here, $changed, self::LIFETIME, $this->now));
        self::assertSame(SignInState::None, $this->registry->check($there, $changed, self::LIFETIME, $this->now));
        self::assertSame(['password_changed'], array_column(
            $this->orm->getAdapter()->execute('SELECT ended_reason FROM platform_user_sign_in WHERE ended_at IS NOT NULL')->fetchAll(),
            'ended_reason',
        ));
    }

    #[Test]
    public function a_session_left_behind_by_an_earlier_password_is_not_taken_along(): void
    {
        $a = self::user('a');
        $old = $this->registry->open($a, 'Firefox on Linux', self::LIFETIME, $this->now);
        $once = $a->withPasswordHash('once');
        $twice = $once->withPasswordHash('twice');

        // The old session was signed in under version 0; the account is two changes on.
        self::assertFalse($this->registry->keepOnly($old, $twice, $once->getCredentialVersion(), SignInRegistry::ENDED_PASSWORD, $this->now));
        self::assertSame(SignInState::None, $this->registry->check($old, $twice, self::LIFETIME, $this->now));
    }

    #[Test]
    public function disabling_ends_every_session(): void
    {
        $a = self::user('a');
        $one = $this->registry->open($a, 'Firefox on Linux', self::LIFETIME, $this->now);
        $two = $this->registry->open($a, 'Safari on iOS', self::LIFETIME, $this->now);

        self::assertSame(2, $this->registry->endAll('a', SignInRegistry::ENDED_DISABLED, $this->now));
        self::assertSame(SignInState::None, $this->registry->check($one, $a, self::LIFETIME, $this->now));
        self::assertSame(SignInState::None, $this->registry->check($two, $a, self::LIFETIME, $this->now));
        self::assertSame(
            ['disabled', 'disabled'],
            array_column($this->orm->getAdapter()->execute('SELECT ended_reason FROM platform_user_sign_in')->fetchAll(), 'ended_reason'),
        );
    }

    #[Test]
    public function a_session_unseen_for_its_lifetime_is_over_and_a_seen_one_is_touched_at_most_every_few_minutes(): void
    {
        $a = self::user('a');
        $handle = $this->registry->open($a, 'Firefox on Linux', self::LIFETIME, $this->now);

        self::assertSame(SignInState::Live, $this->registry->check($handle, $a, self::LIFETIME, $this->now->modify('+1 minute')));
        self::assertSame('2026-12-16 12:00:00', $this->seen(), 'a read a minute in is not a write');
        self::assertSame(SignInState::Live, $this->registry->check($handle, $a, self::LIFETIME, $this->now->modify('+50 minutes')));
        self::assertSame('2026-12-16 12:50:00', $this->seen());
        self::assertSame(SignInState::Live, $this->registry->check($handle, $a, self::LIFETIME, $this->now->modify('+110 minutes')), 'seen at 12:50, live till 13:50');
        self::assertSame(SignInState::None, $this->registry->check($handle, $a, self::LIFETIME, $this->now->modify('+4 hours')));
    }

    #[Test]
    public function with_the_table_unreadable_nobody_is_signed_in(): void
    {
        $handle = $this->registry->open(self::user('a'), 'Firefox on Linux', self::LIFETIME, $this->now);
        $this->orm->getAdapter()->execute('DROP TABLE platform_user_sign_in');

        // Refused, but not "no session": the caller keeps the session for when the table is back.
        self::assertSame(SignInState::Unavailable, $this->registry->check($handle, self::user('a'), self::LIFETIME, $this->now));
    }

    #[Test]
    public function a_live_session_stays_live_when_marking_it_seen_fails(): void
    {
        $a = self::user('a');
        $handle = $this->registry->open($a, 'Firefox on Linux', self::LIFETIME, $this->now);
        // Reads still work; the touch's UPDATE is refused.
        $this->orm->getAdapter()->execute(
            "CREATE TRIGGER no_touch BEFORE UPDATE OF last_seen_at ON platform_user_sign_in BEGIN SELECT RAISE(ABORT, 'locked'); END",
        );

        self::assertSame(SignInState::Live, $this->registry->check($handle, $a, self::LIFETIME, $this->now->modify('+10 minutes')));
    }

    #[Test]
    public function a_short_lifetime_is_kept_alive_by_use(): void
    {
        $a = self::user('a');
        $handle = $this->registry->open($a, 'Firefox on Linux', 240, $this->now);

        // Used every three minutes, a four-minute session never runs out.
        foreach ([3, 6, 9, 12] as $minute) {
            self::assertSame(SignInState::Live, $this->registry->check($handle, $a, 240, $this->now->modify('+' . $minute . ' minutes')), 'minute ' . $minute);
        }
    }

    #[Test]
    public function sessions_ended_or_unseen_before_a_date_are_forgotten(): void
    {
        $a = self::user('a');
        $ended = $this->registry->open($a, 'x', self::LIFETIME, $this->now->modify('-40 days'));
        $this->registry->endThis($ended, SignInRegistry::ENDED_SIGNED_OUT, $this->now->modify('-40 days'));
        $this->registry->open($a, 'y', self::LIFETIME, $this->now->modify('-40 days'));
        // Another account's sign-in today: open() forgets only its own old rows.
        $live = $this->registry->open(self::user('b'), 'z', self::LIFETIME, $this->now);

        self::assertSame(2, $this->registry->purgeBefore($this->now->modify('-30 days')));
        self::assertSame(SignInState::Live, $this->registry->check($live, self::user('b'), self::LIFETIME, $this->now));
    }

    #[Test]
    public function a_sign_in_forgets_the_account_s_own_sessions_older_than_the_retention(): void
    {
        $a = self::user('a');
        $this->registry->open($a, 'x', self::LIFETIME, $this->now->modify('-40 days'));
        $this->registry->open(self::user('b'), 'y', self::LIFETIME, $this->now->modify('-40 days'));
        $recent = $this->registry->open($a, 'z', self::LIFETIME, $this->now->modify('-2 days'));
        $this->registry->endThis($recent, SignInRegistry::ENDED_SIGNED_OUT, $this->now->modify('-2 days'));

        $this->registry->open($a, 'now', self::LIFETIME, $this->now);

        self::assertSame(
            [['user_id' => 'a', 'client' => 'now'], ['user_id' => 'a', 'client' => 'z'], ['user_id' => 'b', 'client' => 'y']],
            $this->orm->getAdapter()->execute('SELECT user_id, client FROM platform_user_sign_in ORDER BY user_id, client')->fetchAll(),
        );
    }

    #[Test]
    public function a_lifetime_longer_than_the_retention_keeps_its_sessions(): void
    {
        $a = self::user('a');
        $sixty = 60 * 86400;
        $remembered = $this->registry->open($a, 'Firefox on Linux', $sixty, $this->now->modify('-40 days'));
        $this->registry->open($a, 'Safari on iOS', $sixty, $this->now);

        self::assertSame(SignInState::Live, $this->registry->check($remembered, $a, $sixty, $this->now));
    }

    #[Test]
    public function the_list_shows_only_sessions_the_check_lets_in(): void
    {
        $a = self::user('a');
        $before = $this->registry->open($a, 'Firefox on Linux', self::LIFETIME, $this->now);
        $changed = $a->withPasswordHash('new');
        $after = $this->registry->open($changed, 'Safari on iOS', self::LIFETIME, $this->now);
        // A fraction of a second past the lifetime of the first: both answers agree.
        $edge = new \DateTimeImmutable('2026-12-16 13:00:00.500000');

        self::assertSame(['Safari on iOS'], array_map(static fn (SignIn $s): string => $s->client, $this->registry->list($changed, $after, self::LIFETIME, $this->now)));
        self::assertSame(SignInState::None, $this->registry->check($before, $changed, self::LIFETIME, $this->now));
        self::assertSame(SignInState::Live, $this->registry->check($after, $changed, self::LIFETIME, $edge));
        self::assertCount(1, $this->registry->list($changed, $after, self::LIFETIME, $edge));
    }

    #[Test]
    public function a_session_used_at_the_edge_of_its_lifetime_is_renewed(): void
    {
        $a = self::user('a');
        $handle = $this->registry->open($a, 'Firefox on Linux', 2, $this->now);

        self::assertSame(SignInState::Live, $this->registry->check($handle, $a, 2, $this->now->modify('+1 second')));
        self::assertSame(SignInState::Live, $this->registry->check($handle, $a, 2, $this->now->modify('+3 seconds')), 'renewed at +1');
    }

    #[Test]
    public function a_client_is_named_coarsely(): void
    {
        self::assertSame('Firefox on Linux', SignInClient::describe('Mozilla/5.0 (X11; Linux x86_64; rv:133.0) Gecko/20100101 Firefox/133.0'));
        self::assertSame('Chrome on Android', SignInClient::describe('Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Mobile Safari/537.36'));
        self::assertSame('Safari on iOS', SignInClient::describe('Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1'));
        self::assertSame('Edge on Windows', SignInClient::describe('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36 Edg/131.0'));
        self::assertSame('Chrome on iOS', SignInClient::describe('Mozilla/5.0 (iPhone; CPU iPhone OS 10_3 like Mac OS X) AppleWebKit/602.1.50 (KHTML, like Gecko) CriOS/56.0.2924.75 Mobile/14E5239e Safari/602.1'));
        self::assertSame('Firefox on iOS', SignInClient::describe('Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) FxiOS/120.0 Mobile/15E148 Safari/605.1.15'));
        self::assertSame('Edge on Android', SignInClient::describe('Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Mobile Safari/537.36 EdgA/131.0'));
        self::assertSame('Edge on iOS', SignInClient::describe('Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 EdgiOS/120.0 Mobile/15E148 Safari/605.1.15'));
        self::assertSame('Another client', SignInClient::describe('curl/8.5.0'));
        self::assertSame('Another client', SignInClient::describe(null));
    }

    private function idOf(string $userId, string $handle): string
    {
        $row = $this->orm->getAdapter()->execute('SELECT id FROM platform_user_sign_in WHERE handle_hash = :h', ['h' => hash('sha256', $handle)])->fetchOne();
        self::assertIsArray($row);

        self::assertIsString($row['id']);

        return $row['id'];
    }

    private function seen(): string
    {
        $row = $this->orm->getAdapter()->execute('SELECT last_seen_at FROM platform_user_sign_in')->fetchOne();
        self::assertIsArray($row);

        self::assertIsString($row['last_seen_at']);

        return substr($row['last_seen_at'], 0, 19);
    }

    private static function user(string $id): PlatformUser
    {
        return new PlatformUser(id: $id, email: $id . '@example.test', passwordHash: 'x', tenantId: 'museum', role: UserRole::Member);
    }
}
