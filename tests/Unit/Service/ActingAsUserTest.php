<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Adapter\SqliteAdapter;
use Semitexa\Orm\Application\Service\Uuid7;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\Exception\DeadlockException;
use Semitexa\Orm\OrmManager;
use Semitexa\Platform\User\Application\Service\ActingAsUser;
use Semitexa\Platform\User\Application\Service\SecurityJournal;
use Semitexa\Platform\User\Application\Service\SignInRegistry;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;
use Semitexa\Platform\User\Domain\Enum\AccountRefusal;
use Semitexa\Platform\User\Domain\Enum\SecurityEventKind;
use Semitexa\Platform\User\Domain\Enum\SignInState;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Enum\UserStatus;
use Semitexa\Platform\User\Domain\Exception\ActRefusedException;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Semitexa\Platform\User\Domain\Model\SecurityEvent;

/** An owner acts as a user for a set time, for a reason, on that user's site (tk-os-super-admin-signs-in-as-user). */
final class ActingAsUserTest extends TestCase
{
    private const string OWNER = '01900000-0000-7000-8000-000000000001';
    private const string ANNA = '01900000-0000-7000-8000-000000000002';
    private const string OTHER = '01900000-0000-7000-8000-000000000003';
    private const int LIFETIME = 3600;

    private OrmManager $orm;
    private ActingAsUser $acting;
    private SignInRegistry $signIns;
    private SecurityJournal $journal;
    private ActUsers $users;
    private \DateTimeImmutable $now;
    private string $ownerSession;

    protected function setUp(): void
    {
        $this->orm = new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true));
        foreach ([
            'CREATE TABLE platform_user_sign_in (handle_hash CHAR(64) PRIMARY KEY, id CHAR(32) NOT NULL UNIQUE, user_id VARCHAR(36) NOT NULL,
                tenant_id VARCHAR(64) NOT NULL, credential_version INT NOT NULL DEFAULT 0, started_at DATETIME NOT NULL,
                last_seen_at DATETIME NOT NULL, client VARCHAR(64) NOT NULL, ended_at DATETIME NULL, ended_reason VARCHAR(32) NULL)',
            'CREATE TABLE platform_user_security_event (id CHAR(32) PRIMARY KEY, user_id VARCHAR(36) NOT NULL, tenant_id VARCHAR(64) NOT NULL,
                kind VARCHAR(32) NOT NULL, at DATETIME NOT NULL, client VARCHAR(64) NOT NULL, detail VARCHAR(1024) NOT NULL)',
            'CREATE TABLE platform_user_act (id CHAR(32) PRIMARY KEY, secret_hash CHAR(64) NOT NULL UNIQUE, actor_id VARCHAR(36) NOT NULL,
                actor_sign_in CHAR(64) NOT NULL, actor_credential_version INT NOT NULL, target_id VARCHAR(36) NOT NULL, tenant_id VARCHAR(64) NOT NULL,
                reason VARCHAR(500) NOT NULL, started_at DATETIME NOT NULL, ends_at DATETIME NOT NULL, accepted_at DATETIME NULL,
                ended_at DATETIME NULL, ended_reason VARCHAR(32) NULL)',
            'CREATE TABLE platform_user_act_event (id VARCHAR(36) PRIMARY KEY, act_id CHAR(32) NOT NULL, action VARCHAR(255) NOT NULL,
                occurred_at DATETIME NOT NULL, seq BIGINT NOT NULL)',
            'CREATE TABLE platform_user (id BLOB PRIMARY KEY, tenant_id VARCHAR(64) NOT NULL, status VARCHAR(16) NOT NULL DEFAULT \'active\',
                role VARCHAR(32) NOT NULL, credential_version INT NOT NULL DEFAULT 0)',
        ] as $sql) {
            $this->orm->getAdapter()->execute($sql);
        }
        foreach ([self::OWNER => '', self::ANNA => 'clinic'] as $id => $site) {
            $this->orm->getAdapter()->execute('INSERT INTO platform_user (id, tenant_id, role) VALUES (:id, :site, :role)', ['id' => Uuid7::toBytes($id), 'site' => $site, 'role' => $site === '' ? 'owner' : 'admin']);
        }
        $this->users = new ActUsers();
        $this->journal = new SecurityJournal();
        $this->signIns = new SignInRegistry();
        $this->acting = new ActingAsUser();
        foreach ([$this->journal, $this->signIns, $this->acting] as $service) {
            (new \ReflectionProperty($service, 'orm'))->setValue($service, $this->orm);
        }
        (new \ReflectionProperty($this->acting, 'users'))->setValue($this->acting, $this->users);
        (new \ReflectionProperty($this->acting, 'journal'))->setValue($this->acting, $this->journal);
        (new \ReflectionProperty($this->acting, 'signIns'))->setValue($this->acting, $this->signIns);

        $this->now = new \DateTimeImmutable('2026-12-23 09:00:00');
        $this->users->put(self::user(self::OWNER, UserRole::Owner, ''));
        $this->users->put(self::user(self::ANNA, UserRole::Admin, 'clinic'));
        $this->ownerSession = $this->signIns->open($this->users->get(self::OWNER), 'Firefox on Linux', 3600, $this->now);
    }

    protected function tearDown(): void
    {
        $this->orm->shutdown();
    }

    #[Test]
    public function the_link_opens_the_user_s_site_once_and_the_act_ends_by_itself(): void
    {
        ['act' => $act, 'token' => $token] = $this->start(minutes: 30);

        self::assertSame(SignInState::None, $this->acting->check($token, $this->now)->state, 'the link is not a session');
        self::assertSame(SignInState::None, $this->acting->checkId($act->id, $this->now)->state, 'an act nobody opened is not live');
        self::assertSame([], $this->acting->acts(), 'nor one there was');
        self::assertNull($this->acting->accept($token, 'shop', 'Firefox on Linux', $this->now), 'another site');
        self::assertNull($this->acting->accept($token, 'Clinic', 'Firefox on Linux', $this->now), 'a site that differs in case');
        $handle = $this->acting->accept($token, 'clinic', 'Firefox on Linux', $this->now->modify('+5 seconds'));
        self::assertIsString($handle);
        self::assertNull($this->acting->accept($token, 'clinic', 'Firefox on Linux', $this->now->modify('+5 seconds')), 'followed once');

        $live = $this->acting->check($handle, $this->now->modify('+29 minutes 59 seconds'));
        self::assertSame(SignInState::Live, $live->state);
        self::assertSame([self::OWNER, self::ANNA, 'Broken gallery'], [$live->actor?->getId(), $live->target?->getId(), $live->act?->reason]);
        self::assertSame(SignInState::Live, $this->acting->checkId($act->id, $this->now)->state);
        self::assertSame(SignInState::None, $this->acting->check($handle, $this->now->modify('+30 minutes'))->state);
        self::assertSame(SignInState::None, $this->acting->checkId($act->id, $this->now->modify('+30 minutes'))->state);
    }

    #[Test]
    public function a_link_not_followed_within_a_minute_is_dead(): void
    {
        self::assertNull($this->acting->accept($this->start()['token'], 'clinic', 'Firefox on Linux', $this->now->modify('+60 seconds')));
    }

    #[Test]
    public function ending_the_act_stops_it_and_leaves_the_owner_s_session(): void
    {
        ['act' => $act, 'token' => $token] = $this->start();
        $handle = (string) $this->acting->accept($token, 'clinic', 'Firefox on Linux', $this->now);

        self::assertTrue($this->acting->end($act->id, ActingAsUser::ENDED_BY_ACTOR, $this->now->modify('+10 minutes')));
        self::assertFalse($this->acting->end($act->id, ActingAsUser::ENDED_BY_ACTOR, $this->now->modify('+11 minutes')), 'ended once');
        self::assertSame(SignInState::None, $this->acting->check($handle, $this->now->modify('+10 minutes'))->state);
        self::assertSame(SignInState::Live, $this->signIns->check($this->ownerSession, $this->users->get(self::OWNER), 3600, $this->now->modify('+10 minutes')));
        $kept = $this->acting->acts(self::ANNA)[0];
        self::assertSame([ActingAsUser::ENDED_BY_ACTOR, '2026-12-23 09:10:00'], [$kept->endedReason, $kept->endedAt?->format('Y-m-d H:i:s')]);

        $unopened = $this->start();
        $this->acting->end($unopened['act']->id, ActingAsUser::ENDED_BY_ACTOR, $this->now);
        self::assertNull($this->acting->accept($unopened['token'], 'clinic', 'Firefox on Linux', $this->now), 'the link of an ended act');
    }

    /** @return iterable<string, array{\Closure(self): mixed}> */
    public static function endings(): iterable
    {
        yield 'the owner ended the session they started from' => [static fn (self $t) => $t->signIns->endThis($t->ownerSession, SignInRegistry::ENDED_SIGNED_OUT, $t->now)];
        yield 'the owner set a new password' => [static fn (self $t) => $t->users->put($t->users->get(self::OWNER)->withPasswordHash('new'))];
        yield 'the owner is one no more' => [static fn (self $t) => $t->users->put(self::user(self::OWNER, UserRole::Admin, 'clinic'))];
        yield 'the owner was disabled' => [static fn (self $t) => $t->users->put($t->users->get(self::OWNER)->withStatus(UserStatus::Disabled))];
        yield 'the user was disabled' => [static fn (self $t) => $t->users->put($t->users->get(self::ANNA)->withStatus(UserStatus::Disabled))];
        yield 'the user became an owner' => [static fn (self $t) => $t->users->put(self::user(self::ANNA, UserRole::Owner, ''))];
        yield 'the user moved to another site' => [static fn (self $t) => $t->users->put(self::user(self::ANNA, UserRole::Admin, 'shop'))];
        yield 'the user was deleted' => [static fn (self $t) => $t->users->delete(self::ANNA)];
    }

    /** @param \Closure(self): mixed $change */
    #[Test]
    #[DataProvider('endings')]
    public function the_act_is_over_when(\Closure $change): void
    {
        ['act' => $act, 'token' => $token] = $this->start();
        $handle = (string) $this->acting->accept($token, 'clinic', 'Firefox on Linux', $this->now);
        self::assertSame(SignInState::Live, $this->acting->check($handle, $this->now)->state);

        $change($this);

        self::assertSame(SignInState::None, $this->acting->check($handle, $this->now)->state);
        self::assertSame(SignInState::None, $this->acting->checkId($act->id, $this->now)->state);

        // Everything put back as it was: the act stays over.
        $this->users->put(self::user(self::OWNER, UserRole::Owner, ''));
        $this->users->put(self::user(self::ANNA, UserRole::Admin, 'clinic'));
        self::assertSame(SignInState::None, $this->acting->check($handle, $this->now)->state);
    }

    #[Test]
    public function a_user_disabled_and_let_back_in_is_not_acted_as_again(): void
    {
        $handle = (string) $this->acting->accept($this->start()['token'], 'clinic', 'Firefox on Linux', $this->now);
        $unopened = $this->start();

        self::assertSame(2, $this->acting->endAllAs(self::ANNA, ActingAsUser::ENDED_DISABLED, $this->now));

        self::assertSame(SignInState::None, $this->acting->check($handle, $this->now)->state);
        self::assertNull($this->acting->accept($unopened['token'], 'clinic', 'Firefox on Linux', $this->now));
        self::assertSame(ActingAsUser::ENDED_DISABLED, $this->acting->acts()[0]->endedReason);
        self::assertSame(0, $this->acting->endAllAs(self::OWNER, ActingAsUser::ENDED_DISABLED, $this->now));
    }

    #[Test]
    public function only_a_session_that_is_live_starts_an_act(): void
    {
        $changed = $this->users->get(self::OWNER)->withPasswordHash('new');
        foreach ([[$changed, $this->ownerSession], [$this->users->get(self::OWNER), 'nothing'], [$this->users->get(self::OWNER), '']] as [$owner, $handle]) {
            try {
                $this->acting->start($owner, $handle, self::LIFETIME, $this->users->get(self::ANNA), 'why', 30, $this->now);
                self::fail('refused');
            } catch (ActRefusedException $e) {
                self::assertSame('Sign in again first.', $e->getMessage());
            }
        }
        self::assertSame([], $this->acting->acts());
    }

    #[Test]
    public function an_entry_that_cannot_be_recorded_lets_nobody_in_and_keeps_the_link(): void
    {
        ['act' => $act, 'token' => $token] = $this->start();
        // The owner's entry goes in, the user's does not.
        $this->orm->getAdapter()->execute("CREATE TRIGGER refuse BEFORE INSERT ON platform_user_security_event WHEN NEW.kind = 'owner_signed_in_as' BEGIN SELECT RAISE(ABORT, 'full'); END");

        try {
            $this->acting->accept($token, 'clinic', 'Firefox on Linux', $this->now);
            self::fail('refused');
        } catch (\RuntimeException $e) {
            self::assertSame('Signing in as a user could not be recorded; nobody was let in.', $e->getMessage());
        }

        self::assertSame(SignInState::None, $this->acting->checkId($act->id, $this->now)->state);
        self::assertSame([], array_filter($this->journal->of(self::OWNER), static fn (SecurityEvent $e): bool => $e->kind === SecurityEventKind::ActedAsUser));
        self::assertSame([], $this->journal->of(self::ANNA), 'the user is not told of a sign-in that did not happen');
        $this->orm->getAdapter()->execute('DROP TRIGGER refuse');
        self::assertIsString($this->acting->accept($token, 'clinic', 'Firefox on Linux', $this->now));
    }

    #[Test]
    public function a_store_that_cannot_be_read_lets_nobody_in(): void
    {
        $handle = (string) $this->acting->accept($this->start()['token'], 'clinic', 'Firefox on Linux', $this->now);
        $this->orm->getAdapter()->execute('DROP TABLE platform_user_act');

        $check = $this->acting->check($handle, $this->now);

        self::assertSame(SignInState::Unavailable, $check->state);
        self::assertNull($check->target);
    }

    /** @return iterable<string, array{string, PlatformUser, PlatformUser}> */
    public static function refusals(): iterable
    {
        $owner = self::user(self::OWNER, UserRole::Owner, '');
        $anna = self::user(self::ANNA, UserRole::Admin, 'clinic');
        yield 'an admin' => ['Only an owner signs in as a user.', self::user(self::OTHER, UserRole::Admin, 'clinic'), $anna];
        yield 'a disabled owner' => ['Only an owner signs in as a user.', $owner->withStatus(UserStatus::Disabled), $anna];
        yield 'another owner' => ['Nobody signs in as an owner.', $owner, self::user(self::OTHER, UserRole::Owner, '')];
        yield 'themselves' => ['Nobody signs in as an owner.', $owner, $owner];
        yield 'a disabled user' => ['This user cannot sign in: the account is not active.', $owner, $anna->withStatus(UserStatus::Disabled)];
        yield 'a user of no site' => ['This user belongs to no site.', $owner, self::user(self::OTHER, UserRole::Editor, '')];
    }

    #[Test]
    #[DataProvider('refusals')]
    public function it_refuses(string $why, PlatformUser $actor, PlatformUser $target): void
    {
        try {
            $this->acting->start($actor, $this->ownerSession, self::LIFETIME, $target, 'why', 30, $this->now);
            self::fail('refused');
        } catch (ActRefusedException $e) {
            self::assertSame($why, $e->getMessage());
        }
        self::assertSame([], $this->acting->acts());
    }

    #[Test]
    public function a_reason_and_a_sensible_time_are_required(): void
    {
        foreach ([
            ['  ', 30, AccountRefusal::NoReason, [], 'Say why you sign in as this user.'],
            [str_repeat('я', 501), 30, AccountRefusal::LongReason, ['max' => 500], 'The reason is longer than 500 characters.'],
            ['ok', 0, AccountRefusal::MinutesNotOffered, ['max' => 480], 'Choose a time between 1 and 480 minutes.'],
            ['ok', 481, AccountRefusal::MinutesNotOffered, ['max' => 480], 'Choose a time between 1 and 480 minutes.'],
        ] as [$reason, $minutes, $why, $params, $said]) {
            try {
                $this->start($reason, $minutes);
                self::fail('refused: ' . $minutes);
            } catch (ActRefusedException $e) {
                self::assertSame([$why, $params, $said], [$e->why, $e->params, $e->getMessage()]);
                self::assertSame([], $this->acting->acts());
            }
        }
        self::assertSame(str_repeat('я', 500), $this->start(str_repeat('я', 500), 480)['act']->reason);
    }

    #[Test]
    public function both_journals_and_the_act_say_what_happened(): void
    {
        ['act' => $act, 'token' => $token] = $this->start(minutes: 30);
        self::assertSame([], $this->journal->of(self::ANNA), 'a link nobody followed is no sign-in');
        self::assertIsString($this->acting->accept($token, 'clinic', 'Firefox on Linux', $this->now));
        $this->acting->record($act->id, 'POST /os/app/cms/save', $this->now->modify('+1 minute'));
        $this->acting->record($act->id, 'tool ' . str_repeat('x', 300), $this->now->modify('+2 minutes'));

        $mine = $this->only($this->journal->of(self::OWNER), SecurityEventKind::ActedAsUser);
        self::assertSame(['act' => $act->id, 'user' => self::ANNA, 'site' => 'clinic'], $mine->detail);
        self::assertSame('Firefox on Linux', $mine->client);
        $theirs = $this->only($this->journal->of(self::ANNA), SecurityEventKind::OwnerSignedInAs);
        self::assertSame(['act' => $act->id, 'minutes' => 30], $theirs->detail, 'the user is not told who');
        self::assertSame('', $theirs->client);

        $done = $this->acting->done($act->id);
        self::assertSame(['POST /os/app/cms/save', 255], [$done[0]['action'], strlen($done[1]['action'])]);
        self::assertSame([], $this->acting->done('another'));
        self::assertSame([], $this->acting->acts(self::OWNER));
    }

    /** Review, platform-user#30: an act started from a card opened before the user was disabled outlived it. */
    #[Test]
    public function the_user_is_read_again_when_the_act_starts_and_when_the_link_is_followed(): void
    {
        $shown = $this->users->get(self::ANNA);
        $this->users->put($shown->withStatus(UserStatus::Disabled));
        try {
            $this->acting->start($this->users->get(self::OWNER), $this->ownerSession, self::LIFETIME, $shown, 'why', 30, $this->now);
            self::fail('started as a disabled user');
        } catch (ActRefusedException $e) {
            self::assertSame('This user cannot sign in: the account is not active.', $e->getMessage());
        }
        foreach ([
            [AccountRefusal::UserMoved, 'This user was moved to another site meanwhile.', fn () => $this->users->put(self::user(self::ANNA, UserRole::Admin, 'shop'))],
            [AccountRefusal::NoSuchUser, 'There is no such user.', fn () => $this->users->delete(self::ANNA)],
        ] as [$why, $said, $change]) {
            $change();
            try {
                $this->acting->start($this->users->get(self::OWNER), $this->ownerSession, self::LIFETIME, $shown, 'why', 30, $this->now);
                self::fail($said);
            } catch (ActRefusedException $e) {
                self::assertSame([$why, $said], [$e->why, $e->getMessage()]);
            }
        }
        $this->users->put($shown);

        $token = $this->start()['token'];
        $owner = $this->users->get(self::OWNER);
        $this->users->put($owner->withPasswordHash('new'));
        self::assertNull($this->acting->accept($token, 'clinic', 'Firefox on Linux', $this->now));
        $this->users->put($owner);
        $this->users->put($shown->withStatus(UserStatus::Disabled));
        self::assertNull($this->acting->accept($token, 'clinic', 'Firefox on Linux', $this->now));
        self::assertSame([], $this->journal->of(self::OWNER), 'no sign-in was recorded that never was');
        self::assertSame([], $this->journal->of(self::ANNA));
        $this->users->put($shown);
        self::assertNotNull($this->acting->accept($token, 'clinic', 'Firefox on Linux', $this->now));
    }

    /** Review, api#56: a request checked before the end could still be recorded, and let through, after it. */
    #[Test]
    public function nothing_is_recorded_once_the_act_is_over_or_before_it_began(): void
    {
        ['act' => $act, 'token' => $token] = $this->start(minutes: 30);
        $refused = function (\DateTimeImmutable $at) use ($act): bool {
            try {
                $this->acting->record($act->id, 'POST /x', $at);
            } catch (\RuntimeException) {
                return true;
            }

            return false;
        };
        self::assertTrue($refused($this->now), 'the link was not followed yet');
        $this->acting->accept($token, 'clinic', 'Firefox on Linux', $this->now);
        self::assertFalse($refused($this->now));
        self::assertTrue($refused($this->now->modify('+30 minutes')));
        $this->acting->end($act->id, ActingAsUser::ENDED_BY_ACTOR, $this->now);
        self::assertTrue($refused($this->now));
        self::assertCount(1, $this->acting->done($act->id));
    }

    /** Review, platform-user#30: the owner signed out between the check and the statement that acts on it. */
    #[Test]
    public function an_owner_who_signed_out_neither_begins_an_act_nor_goes_on_with_one(): void
    {
        ['act' => $act, 'token' => $token] = $this->start();
        ['token' => $unused] = $this->start();
        self::assertNotNull($this->acting->accept($token, 'clinic', 'Firefox on Linux', $this->now));
        $told = count($this->journal->of(self::ANNA));
        $this->signIns->endAll(self::OWNER, SignInRegistry::ENDED_DISABLED, $this->now);

        self::assertNull($this->acting->accept($unused, 'clinic', 'Firefox on Linux', $this->now));
        self::assertCount($told, $this->journal->of(self::ANNA), 'no journal tells of it');
        try {
            $this->acting->record($act->id, 'POST /x', $this->now);
            self::fail('recorded, and so let through');
        } catch (\RuntimeException $e) {
            self::assertSame('The act has ended.', $e->getMessage());
        }
        self::assertSame([], $this->acting->done($act->id));
    }

    /** Review, platform-user#30: the status is written before the acts are ended, or their ending failed. */
    #[Test]
    public function a_user_disabled_meanwhile_is_neither_signed_in_as_nor_acted_for(): void
    {
        ['act' => $act, 'token' => $token] = $this->start();
        ['token' => $unused] = $this->start();
        self::assertNotNull($this->acting->accept($token, 'clinic', 'Firefox on Linux', $this->now));
        $this->acting->record($act->id, 'POST /before', $this->now);
        $told = count($this->journal->of(self::ANNA));
        $this->orm->getAdapter()->execute("UPDATE platform_user SET status = 'disabled' WHERE id = :id", ['id' => Uuid7::toBytes(self::ANNA)]);

        self::assertNull($this->acting->accept($unused, 'clinic', 'Firefox on Linux', $this->now));
        self::assertCount($told, $this->journal->of(self::ANNA), 'no journal tells of it');
        try {
            $this->acting->record($act->id, 'POST /after', $this->now);
            self::fail('recorded, and so let through');
        } catch (\RuntimeException $e) {
            self::assertSame('The act has ended.', $e->getMessage());
        }
        self::assertSame(['POST /before'], array_column($this->acting->done($act->id), 'action'));
    }

    #[Test]
    public function only_hashes_are_stored_and_a_year_later_the_audit_goes(): void
    {
        ['act' => $act, 'token' => $token] = $this->start();
        $handle = (string) $this->acting->accept($token, 'clinic', 'Firefox on Linux', $this->now);
        $this->acting->record($act->id, 'POST /x', $this->now);
        $stored = json_encode($this->orm->getAdapter()->execute('SELECT * FROM platform_user_act')->fetchAll(), JSON_THROW_ON_ERROR);
        self::assertStringContainsString(hash('sha256', $handle), $stored);
        self::assertSame([43, 43, 43], array_map(strlen(...), [$handle, $token, $this->ownerSession]));
        self::assertStringNotContainsString($handle, $stored);
        self::assertStringNotContainsString($token, $stored);
        self::assertStringNotContainsString($this->ownerSession, $stored);

        // Done in the act's last minutes: it goes with the act, not a year after itself.
        $this->acting->record($act->id, 'POST /late', $this->now->modify('+50 minutes'));
        $later = $this->now->modify('+365 days +30 minutes');
        $new = $this->acting->start($this->users->get(self::OWNER), $this->ownerSession, 400 * 86400, $this->users->get(self::ANNA), 'again', 30, $later);
        self::assertNotNull($this->acting->accept($new['token'], 'clinic', 'Firefox on Linux', $later));

        self::assertSame([$new['act']->id], array_map(static fn ($a): string => $a->id, $this->acting->acts()));
        self::assertSame([], $this->acting->done($act->id));
    }

    #[Test]
    public function an_agent_goes_on_after_the_owner_left_and_signed_out_until_its_own_time(): void
    {
        $under = $this->acted();
        $agent = $this->acting->startForAgent($under, 'Claude Code', 7, $this->now);
        $this->acting->end($under->id, ActingAsUser::ENDED_BY_ACTOR, $this->now);
        $this->signIns->endAll(self::OWNER, 'signed_out', $this->now);

        $later = $this->now->modify('+6 days 23 hours');
        $live = $this->acting->checkId($agent->id, $later);
        self::assertSame([self::OWNER, self::ANNA, true, 'Broken gallery'], [$live->actor?->getId(), $live->target?->getId(), $live->act?->forAgent, $live->act?->reason]);
        $this->acting->record($agent->id, 'POST /mcp one', $later);
        $this->acting->record($agent->id, 'POST /mcp two', $later->modify('+1 second'));
        self::assertSame(['POST /mcp two'], array_column($this->acting->done($agent->id, 1, latest: true), 'action'));
        self::assertSame(SignInState::None, $this->acting->checkId($agent->id, $this->now->modify('+7 days'))->state);

        self::assertSame([$agent->id], array_map(static fn ($a) => $a->id, $this->acting->acts(self::ANNA, forAgents: true)));
        self::assertSame([$under->id], array_map(static fn ($a) => $a->id, $this->acting->acts(self::ANNA, forAgents: false)));
        self::assertSame(['act' => $agent->id, 'name' => 'Claude Code', 'days' => 7, 'user' => self::ANNA, 'site' => 'clinic'], $this->only($this->journal->of(self::OWNER), SecurityEventKind::AgentConnected)->detail);
        self::assertSame(['act' => $agent->id, 'name' => 'Claude Code', 'days' => 7], $this->only($this->journal->of(self::ANNA), SecurityEventKind::OwnerConnectedAgent)->detail);
    }

    /** The operator's decision of 2026-12-23: the client reads who let the agent in; an owner with no name is not told by address. */
    #[Test]
    public function the_user_s_journal_names_the_owner_who_let_the_agent_in(): void
    {
        $under = $this->acted();
        $by = function (string $name, string $agent = 'Claude Code') use ($under): array {
            $this->users->put(new PlatformUser(id: self::OWNER, email: self::OWNER . '@example.test', passwordHash: 'x', displayName: $name, role: UserRole::Owner));
            $id = $this->acting->startForAgent($under, $agent, 7, $this->now)->id;
            $told = array_values(array_filter($this->journal->of(self::ANNA), static fn (SecurityEvent $e): bool => ($e->detail['act'] ?? null) === $id));

            return array_diff_key($told[0]->detail, ['act' => 0]);
        };

        self::assertSame(['name' => 'Claude Code', 'days' => 7, 'by' => 'The owner'], $by(' The owner '));
        self::assertSame(['name' => 'Claude Code', 'days' => 7], $by(''));
        self::assertSame(['name' => 'Claude Code', 'days' => 7], $by(self::OWNER . '@example.test'));
        self::assertSame(['name' => 'Claude Code', 'days' => 7], $by(self::OWNER . '@EXAMPLE.test'), 'the address in other letters');
        self::assertSame(['name' => 'Claude Code', 'days' => 7], $by('The owner <old@example.test>'), 'an address beside the name');
        $long = str_repeat("\u{1F916}", 100);
        self::assertSame(['name' => $long, 'days' => 7, 'by' => $long], $by($long . 'x', $long), 'both fit the journal');
        self::assertSame(['name' => $long, 'days' => 7], $by('A' . str_repeat("\u{2028}", 98) . 'z', $long), 'six bytes each: the name goes, what the event said before stays');
    }

    /** On MariaDB the owner's row and the user's are read in the other order, and the server refuses one of two that wait for each other. */
    #[Test]
    public function a_write_the_server_refused_as_a_deadlock_starts_over(): void
    {
        $adapter = $this->orm->getAdapter();
        self::assertInstanceOf(SqliteAdapter::class, $adapter);
        $refusals = 0;
        $adapter->getPdo()->sqliteCreateFunction('refuse_once', static function () use (&$refusals): int {
            return $refusals++ % 2 === 0 ? throw new DeadlockException('Deadlock found when trying to get lock', '40001', 1213) : 0;
        }, 0);
        ['act' => $act, 'token' => $token] = $this->start();
        foreach (['UPDATE ON platform_user_act', 'INSERT ON platform_user_act', 'INSERT ON platform_user_act_event'] as $i => $write) {
            $adapter->execute("CREATE TRIGGER refuse_{$i} BEFORE {$write} BEGIN SELECT refuse_once(); END");
        }

        $handle = $this->acting->accept($token, 'clinic', 'Firefox on Linux', $this->now);
        self::assertSame(2, $refusals, 'refused, then written');
        self::assertSame($act->id, $this->acting->check((string) $handle, $this->now)->act?->id, 'the handle given is the one written');
        $agent = $this->acting->startForAgent($act, 'Claude Code', 7, $this->now);
        self::assertSame(4, $refusals);
        $this->acting->record($agent->id, 'POST /mcp', $this->now);
        self::assertSame(6, $refusals);

        self::assertSame(['POST /mcp'], array_column($this->acting->done($agent->id), 'action'), 'written once');
        self::assertCount(1, $this->acting->acts(self::ANNA, forAgents: true));
        self::assertCount(2, $this->journal->of(self::ANNA), 'the sign-in and the agent, once each');
    }

    /** @return iterable<string, array{\Closure(self, string): void}> */
    public static function agentEndings(): iterable
    {
        yield 'it is revoked' => [static function (self $t, string $id): void { $t->acting->end($id, ActingAsUser::ENDED_REVOKED, $t->now); }];
        yield 'the user is disabled' => [static function (self $t): void { $t->acting->endAllAs(self::ANNA, ActingAsUser::ENDED_DISABLED, $t->now); }];
        yield 'the owner is no longer one' => [static function (self $t): void { $t->users->put(self::user(self::OWNER, UserRole::Admin, '')); }];
        yield 'the owner set a new password' => [static function (self $t): void { $t->users->put($t->users->get(self::OWNER)->withPasswordHash('y')); }];
        yield 'the user moved to another site' => [static function (self $t): void { $t->users->put(self::user(self::ANNA, UserRole::Admin, 'shop')); }];
        yield 'the owner is disabled' => [static function (self $t): void { $t->users->put($t->users->get(self::OWNER)->withStatus(UserStatus::Disabled)); }];
        yield 'the owner was disabled, and nobody asked meanwhile' => [static function (self $t): void { $t->acting->endAllAs(self::OWNER, ActingAsUser::ENDED_DISABLED, $t->now); }];
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\DataProvider('agentEndings')]
    public function an_agent_stops_when(\Closure $change): void
    {
        $agent = $this->acting->startForAgent($this->acted(), 'Claude Code', 30, $this->now);
        self::assertSame(SignInState::Live, $this->acting->checkId($agent->id, $this->now)->state);

        $change($this, $agent->id);

        self::assertSame(SignInState::None, $this->acting->checkId($agent->id, $this->now)->state);
        $this->expectExceptionMessage('The act has ended.');
        $this->acting->record($agent->id, 'POST /mcp', $this->now);
    }

    /** Review, platform-user#32: the request was checked, and the owner or the user changed before it was recorded. */
    #[Test]
    public function nothing_is_recorded_for_an_account_that_changed_after_the_check(): void
    {
        $under = $this->acted();
        $agent = $this->acting->startForAgent($under, 'Claude Code', 30, $this->now);
        $set = fn (string $what) => $this->orm->getAdapter()->execute("UPDATE platform_user SET {$what} WHERE tenant_id = ''");
        $recorded = function (string $id): bool {
            try {
                $this->acting->record($id, 'POST /x', $this->now);
            } catch (\RuntimeException) {
                return false;
            }

            return true;
        };
        foreach (["status = 'disabled'" => "status = 'active'", "role = 'admin'" => "role = 'owner'", 'credential_version = 1' => 'credential_version = 0'] as $changed => $back) {
            $set($changed);
            self::assertSame([false, false], [$recorded($agent->id), $recorded($under->id)], $changed);
            $set($back);
            self::assertSame([true, true], [$recorded($agent->id), $recorded($under->id)], $back);
        }
        // The user moved to another site; a site's name is compared to the letter.
        foreach (['shop', 'Clinic'] as $site) {
            $this->orm->getAdapter()->execute('UPDATE platform_user SET tenant_id = :site WHERE id = :id', ['site' => $site, 'id' => Uuid7::toBytes(self::ANNA)]);
            self::assertSame([false, false], [$recorded($agent->id), $recorded($under->id)], $site);
        }
    }

    /** Review, platform-user#32: the owner let back in had their agents back too. */
    #[Test]
    public function an_agent_of_an_owner_disabled_and_let_back_in_stays_out(): void
    {
        $asked = $this->acting->startForAgent($this->acted(), 'asked meanwhile', 30, $this->now);
        $owner = $this->users->get(self::OWNER);
        $this->users->put($owner->withStatus(UserStatus::Disabled));
        self::assertSame(SignInState::None, $this->acting->checkId($asked->id, $this->now)->state);
        $this->users->put($owner);
        self::assertSame(SignInState::None, $this->acting->checkId($asked->id, $this->now)->state);

        $silent = $this->acting->startForAgent($this->acted(), 'asked nothing', 30, $this->now);
        self::assertSame(3, $this->acting->endAllAs(self::OWNER, ActingAsUser::ENDED_DISABLED, $this->now), 'both of the owner\'s own, and the agent');
        self::assertSame(SignInState::None, $this->acting->checkId($silent->id, $this->now)->state);
    }

    /** Review, platform-user#32: a journal entry over 1024 bytes loses its detail, the agent's name with it. */
    #[Test]
    public function an_agent_has_a_name_both_journals_can_keep(): void
    {
        $under = $this->acted();
        foreach (['', '  ', str_repeat('a', 101)] as $name) {
            try {
                $this->acting->startForAgent($under, $name, 7, $this->now);
                self::fail('let in as "' . $name . '"');
            } catch (ActRefusedException $e) {
                self::assertSame('Name the agent, in at most 100 characters.', $e->getMessage());
                self::assertSame([AccountRefusal::AgentWithoutName, ['max' => 100]], [$e->why, $e->params]);
            }
        }
        $longest = str_repeat("\u{1F916}", 100);
        $this->acting->startForAgent($under, $longest, 7, $this->now);
        self::assertSame($longest, $this->only($this->journal->of(self::OWNER), SecurityEventKind::AgentConnected)->detail['name'] ?? null);
        self::assertSame($longest, $this->only($this->journal->of(self::ANNA), SecurityEventKind::OwnerConnectedAgent)->detail['name'] ?? null);
    }

    #[Test]
    public function an_agent_is_let_in_only_from_a_live_act_of_the_owner_and_for_a_time_that_is_offered(): void
    {
        $under = $this->acted();
        $agent = $this->acting->startForAgent($under, 'Claude Code', 90, $this->now);
        $refused = function (\Semitexa\Platform\User\Domain\Model\UserAct $act, int $days): ?string {
            try {
                $this->acting->startForAgent($act, 'x', $days, $this->now);
            } catch (ActRefusedException $e) {
                self::assertSame($e->why->message($e->params), $e->getMessage(), 'what the sentence names is there for another one');

                return $e->getMessage();
            }

            return null;
        };
        self::assertSame(['Choose 7, 30, 90 days.', 'Choose 7, 30, 90 days.'], [$refused($under, 1), $refused($under, 91)]);
        self::assertSame('You are no longer signed in as this user.', $refused($agent, 7), 'an agent lets no other in');
        $this->acting->end($under->id, ActingAsUser::ENDED_BY_ACTOR, $this->now);
        self::assertSame('You are no longer signed in as this user.', $refused($under, 7));
        self::assertCount(1, $this->acting->acts(self::ANNA, forAgents: true));
    }

    #[Test]
    public function an_agent_that_cannot_be_recorded_is_not_let_in(): void
    {
        $under = $this->acted();
        $this->orm->getAdapter()->execute("DELETE FROM platform_user WHERE tenant_id = 'clinic'");
        try {
            $this->acting->startForAgent($under, 'Claude Code', 7, $this->now);
            self::fail('it was let in');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('could not be recorded', $e->getMessage());
        }
        self::assertSame([], $this->acting->acts(self::ANNA, forAgents: true));
        self::assertSame([], array_filter($this->journal->of(self::OWNER), static fn (SecurityEvent $e): bool => $e->kind === SecurityEventKind::AgentConnected), 'the owner\'s entry goes with it');
    }

    private function acted(): \Semitexa\Platform\User\Domain\Model\UserAct
    {
        ['act' => $act, 'token' => $token] = $this->start();
        self::assertIsString($this->acting->accept($token, 'clinic', 'Firefox on Linux', $this->now));

        return $act;
    }

    /** @return array{act: \Semitexa\Platform\User\Domain\Model\UserAct, token: string} */
    private function start(string $reason = 'Broken gallery', int $minutes = 60): array
    {
        return $this->acting->start($this->users->get(self::OWNER), $this->ownerSession, self::LIFETIME, $this->users->get(self::ANNA), $reason, $minutes, $this->now);
    }

    /** @param list<SecurityEvent> $events */
    private function only(array $events, SecurityEventKind $kind): SecurityEvent
    {
        $found = array_values(array_filter($events, static fn (SecurityEvent $e): bool => $e->kind === $kind));
        self::assertCount(1, $found);

        return $found[0];
    }

    private static function user(string $id, UserRole $role, string $site): PlatformUser
    {
        return new PlatformUser(id: $id, email: $id . '@example.test', passwordHash: 'x', tenantId: $site, role: $role);
    }
}

final class ActUsers implements PlatformUserRepositoryInterface
{
    /** @var array<string, PlatformUser> */
    private array $rows = [];

    public function put(PlatformUser $user): void { $this->rows[$user->getId()] = $user; }
    public function get(string $id): PlatformUser { return $this->rows[$id] ?? throw new \LogicException($id); }
    public function findById(string $id): ?PlatformUser { return $this->rows[$id] ?? null; }
    public function findByEmail(string $email, ?string $tenantId = null): ?PlatformUser { return null; }
    public function findAll(?string $tenantId = null, bool $includeDisabled = false): array { return array_values($this->rows); }
    public function save(PlatformUser $user): void { $this->put($user); }
    public function update(PlatformUser $user): void { $this->put($user); }
    public function delete(string $id): void { unset($this->rows[$id]); }
}
