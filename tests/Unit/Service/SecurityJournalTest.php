<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\OrmManager;
use Semitexa\Core\Auth\Event\UserDeleted;
use Semitexa\Platform\User\Application\Service\SecurityJournal;
use Semitexa\Platform\User\Application\Service\SignInRegistry;
use Semitexa\Platform\User\Application\Service\UserDeletedSecurityListener;
use Semitexa\Platform\User\Domain\Enum\SignInState;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Semitexa\Platform\User\Domain\Enum\SecurityEventKind;
use Semitexa\Platform\User\Domain\Model\SecurityEvent;

/** An account reads what happened to its sign-ins and its password (tk-osbase-account-security). */
final class SecurityJournalTest extends TestCase
{
    private OrmManager $orm;
    private SecurityJournal $journal;
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->orm = new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true));
        $this->orm->getAdapter()->execute(
            'CREATE TABLE platform_user_security_event (
                id CHAR(32) PRIMARY KEY, user_id VARCHAR(36) NOT NULL, tenant_id VARCHAR(64) NOT NULL,
                kind VARCHAR(32) NOT NULL, at DATETIME NOT NULL, client VARCHAR(64) NOT NULL, detail TEXT NOT NULL
            )',
        );
        $this->journal = new SecurityJournal();
        (new \ReflectionProperty($this->journal, 'orm'))->setValue($this->journal, $this->orm);
        $this->now = new \DateTimeImmutable('2026-12-16 12:00:00');
    }

    protected function tearDown(): void
    {
        $this->orm->shutdown();
    }

    /** A deleted account's sign-ins and journal go with it, in its transaction (CodeRabbit, platform-user#20). */
    #[Test]
    public function a_deleted_account_takes_its_sign_ins_and_its_journal_and_nobody_else_s(): void
    {
        $this->orm->getAdapter()->execute(
            'CREATE TABLE platform_user_sign_in (
                handle_hash CHAR(64) PRIMARY KEY, id CHAR(32) NOT NULL UNIQUE, user_id VARCHAR(36) NOT NULL,
                tenant_id VARCHAR(64) NOT NULL, credential_version INT NOT NULL DEFAULT 0,
                started_at DATETIME NOT NULL, last_seen_at DATETIME NOT NULL, client VARCHAR(64) NOT NULL,
                ended_at DATETIME NULL, ended_reason VARCHAR(32) NULL
            )',
        );
        $registry = new SignInRegistry();
        (new \ReflectionProperty($registry, 'orm'))->setValue($registry, $this->orm);
        (new \ReflectionProperty($registry, 'journal'))->setValue($registry, $this->journal);
        $a = new PlatformUser(id: 'a', email: 'a@example.test', passwordHash: 'x', tenantId: 'museum', role: UserRole::Member);
        $b = new PlatformUser(id: 'b', email: 'b@example.test', passwordHash: 'x', tenantId: 'museum', role: UserRole::Member);
        $registry->open($a, 'Firefox on Linux', 3600, $this->now);
        $registry->open($a, 'Safari on iOS', 3600, $this->now);
        $kept = $registry->open($b, 'Firefox on Linux', 3600, $this->now);
        self::assertCount(2, $this->journal->of('a'), 'each sign-in journaled');
        $listener = new UserDeletedSecurityListener();
        (new \ReflectionProperty($listener, 'signIns'))->setValue($listener, $registry);
        (new \ReflectionProperty($listener, 'journal'))->setValue($listener, $this->journal);

        $listener->handle(new UserDeleted('a', 'museum'));

        self::assertSame([], $this->journal->of('a'));
        self::assertSame([], $registry->list($a, '', 3600, $this->now));
        // Gone, not ended: list() hides ended rows, so ask the table (review, platform-user#21).
        $rows = $this->orm->getQueryAdapter()->execute('SELECT user_id FROM platform_user_sign_in')->fetchAll();
        self::assertSame(['b'], array_column($rows, 'user_id'));
        self::assertCount(1, $this->journal->of('b'));
        self::assertSame(SignInState::Live, $registry->check($kept, $b, 3600, $this->now));
    }

    #[Test]
    public function an_account_reads_its_own_entries_newest_first_and_none_of_another_s(): void
    {
        self::assertTrue($this->journal->record('a', 'museum', SecurityEventKind::SignedIn, 'Firefox on Linux', $this->now));
        $this->journal->record('a', 'museum', SecurityEventKind::PasswordChanged, 'Firefox on Linux', $this->now->modify('+1 minute'), ['sessions_ended' => 2]);
        $this->journal->record('b', 'museum', SecurityEventKind::SignedIn, 'Safari on iOS', $this->now);

        $mine = $this->journal->of('a');
        self::assertSame(
            [SecurityEventKind::PasswordChanged, SecurityEventKind::SignedIn],
            array_map(static fn (SecurityEvent $e): SecurityEventKind => $e->kind, $mine),
        );
        self::assertSame(['sessions_ended' => 2], $mine[0]->detail);
        self::assertSame('Firefox on Linux', $mine[0]->client);
        self::assertSame('2026-12-16 12:01:00', $mine[0]->at->format('Y-m-d H:i:s'));
        self::assertCount(1, $this->journal->of('b'));
        self::assertSame([], $this->journal->of('nobody'));
    }

    /** The column holds 32 characters: a longer kind is cut off by MySQL or refused, and its entry is lost. */
    #[Test]
    public function every_kind_is_read_back_as_it_was_written(): void
    {
        self::assertLessThanOrEqual(32, max(array_map(static fn (SecurityEventKind $kind): int => strlen($kind->value), SecurityEventKind::cases())));

        foreach (SecurityEventKind::cases() as $minute => $kind) {
            $this->journal->record('a', 'museum', $kind, 'Firefox on Linux', $this->now->modify("+{$minute} minutes"));
        }
        self::assertSame(
            array_reverse(SecurityEventKind::cases()),
            array_map(static fn (SecurityEvent $e): SecurityEventKind => $e->kind, $this->journal->of('a')),
        );
    }

    #[Test]
    public function a_change_to_a_provider_s_connection_says_what_was_done_and_to_which_one(): void
    {
        $detail = ['did' => 'key_changed', 'name' => 'Main', 'provider' => 'gemini'];
        $this->journal->record('a', 'museum', SecurityEventKind::ModelConnection, 'Firefox on Linux', $this->now, $detail);

        self::assertSame(
            [['model_connection', $detail]],
            array_map(static fn (SecurityEvent $e): array => [$e->kind->value, $e->detail], $this->journal->of('a')),
        );
    }

    #[Test]
    public function a_journal_that_cannot_be_written_never_stops_what_it_records(): void
    {
        $this->orm->getAdapter()->execute('DROP TABLE platform_user_security_event');

        self::assertFalse($this->journal->record('a', 'museum', SecurityEventKind::SignedIn, 'Firefox on Linux', $this->now));
    }

    #[Test]
    public function a_detail_too_large_is_dropped_and_the_entry_kept(): void
    {
        $this->journal->record('a', 'museum', SecurityEventKind::SessionEnded, 'x', $this->now, ['note' => str_repeat('y', 5000)]);

        $events = $this->journal->of('a');
        self::assertCount(1, $events);
        self::assertSame([], $events[0]->detail);
    }

    #[Test]
    public function entries_older_than_the_retention_are_forgotten(): void
    {
        // Another account's old entry: a write trims only the writing account, so the purge by age is what removes it.
        $this->journal->record('b', 'museum', SecurityEventKind::SignedIn, 'x', $this->now->modify('-400 days'));
        $this->journal->record('a', 'museum', SecurityEventKind::SignedIn, 'y', $this->now);

        self::assertSame(1, $this->journal->purgeBefore($this->now->modify('-' . SecurityJournal::DEFAULT_RETAIN_DAYS . ' days')));
        self::assertSame([], $this->journal->of('b'));
        self::assertSame(['y'], array_map(static fn (SecurityEvent $e): string => $e->client, $this->journal->of('a')));
    }

    /** Two requests reporting one lockout (Fable on the journal PR): one entry. */
    #[Test]
    public function an_event_keyed_once_is_written_once(): void
    {
        self::assertTrue($this->journal->record('a', 'museum', SecurityEventKind::LockedOut, '', $this->now, ['until' => 'x'], once: 'lock-1'));
        self::assertFalse($this->journal->record('a', 'museum', SecurityEventKind::LockedOut, '', $this->now, ['until' => 'x'], once: 'lock-1'));
        self::assertTrue($this->journal->record('a', 'museum', SecurityEventKind::LockedOut, '', $this->now->modify('+1 hour'), ['until' => 'y'], once: 'lock-2'));
        self::assertTrue($this->journal->record('b', 'museum', SecurityEventKind::LockedOut, '', $this->now, ['until' => 'x'], once: 'lock-1'), 'another account, its own lock');

        self::assertCount(2, $this->journal->of('a'));
        self::assertCount(1, $this->journal->of('b'));
    }

    /** Retention runs on each write: an account's entries past DEFAULT_RETAIN_DAYS go, nobody else's. */
    #[Test]
    public function each_write_drops_that_account_s_entries_past_the_retention(): void
    {
        $old = $this->now->modify('-' . (SecurityJournal::DEFAULT_RETAIN_DAYS + 1) . ' days');
        $this->journal->record('a', 'museum', SecurityEventKind::SignedIn, 'old', $old);
        $this->journal->record('b', 'museum', SecurityEventKind::SignedIn, 'old', $old);
        self::assertCount(1, $this->journal->of('a'));

        $this->journal->record('a', 'museum', SecurityEventKind::SignedIn, 'new', $this->now);

        self::assertSame(['new'], array_map(static fn (SecurityEvent $e): string => $e->client, $this->journal->of('a')));
        self::assertSame(['old'], array_map(static fn (SecurityEvent $e): string => $e->client, $this->journal->of('b')), 'only the writing account is trimmed');
    }

    #[Test]
    public function the_journal_offers_no_way_to_change_an_entry(): void
    {
        $public = array_map(
            static fn (\ReflectionMethod $m): string => $m->getName(),
            (new \ReflectionClass(SecurityJournal::class))->getMethods(\ReflectionMethod::IS_PUBLIC),
        );
        sort($public);

        // Removing is by age (purgeBefore) or with the whole account (forget, on UserDeleted); nothing
        // edits one. recordWhileTheAccountExists only adds, as record does.
        self::assertSame(['fits', 'forget', 'nameOf', 'of', 'purgeBefore', 'record', 'recordWhileTheAccountExists'], $public);
    }
}
