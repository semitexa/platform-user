<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\OrmManager;
use Semitexa\Platform\User\Application\Service\ActingAsUser;
use Semitexa\Platform\User\Application\Service\SecurityJournal;
use Semitexa\Platform\User\Application\Service\SignInRegistry;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;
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
        ] as $sql) {
            $this->orm->getAdapter()->execute($sql);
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

        $this->now = new \DateTimeImmutable('2026-12-23 09:00:00');
        $this->users->put(self::user('owner', UserRole::Owner, ''));
        $this->users->put(self::user('anna', UserRole::Admin, 'clinic'));
        $this->ownerSession = $this->signIns->open($this->users->get('owner'), 'Firefox on Linux', 3600, $this->now);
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
        self::assertNull($this->acting->accept($token, 'shop', $this->now), 'another site');
        self::assertNull($this->acting->accept($token, 'Clinic', $this->now), 'a site that differs in case');
        $handle = $this->acting->accept($token, 'clinic', $this->now->modify('+5 seconds'));
        self::assertIsString($handle);
        self::assertNull($this->acting->accept($token, 'clinic', $this->now->modify('+5 seconds')), 'followed once');

        $live = $this->acting->check($handle, $this->now->modify('+29 minutes 59 seconds'));
        self::assertSame(SignInState::Live, $live->state);
        self::assertSame(['owner', 'anna', 'Broken gallery'], [$live->actor?->getId(), $live->target?->getId(), $live->act?->reason]);
        self::assertSame(SignInState::Live, $this->acting->checkId($act->id, $this->now)->state);
        self::assertSame(SignInState::None, $this->acting->check($handle, $this->now->modify('+30 minutes'))->state);
        self::assertSame(SignInState::None, $this->acting->checkId($act->id, $this->now->modify('+30 minutes'))->state);
    }

    #[Test]
    public function a_link_not_followed_within_a_minute_is_dead(): void
    {
        self::assertNull($this->acting->accept($this->start()['token'], 'clinic', $this->now->modify('+60 seconds')));
    }

    #[Test]
    public function ending_the_act_stops_it_and_leaves_the_owner_s_session(): void
    {
        ['act' => $act, 'token' => $token] = $this->start();
        $handle = (string) $this->acting->accept($token, 'clinic', $this->now);

        self::assertTrue($this->acting->end($act->id, ActingAsUser::ENDED_BY_ACTOR, $this->now->modify('+10 minutes')));
        self::assertFalse($this->acting->end($act->id, ActingAsUser::ENDED_BY_ACTOR, $this->now->modify('+11 minutes')), 'ended once');
        self::assertSame(SignInState::None, $this->acting->check($handle, $this->now->modify('+10 minutes'))->state);
        self::assertSame(SignInState::Live, $this->signIns->check($this->ownerSession, $this->users->get('owner'), 3600, $this->now->modify('+10 minutes')));
        $kept = $this->acting->acts('anna')[0];
        self::assertSame([ActingAsUser::ENDED_BY_ACTOR, '2026-12-23 09:10:00'], [$kept->endedReason, $kept->endedAt?->format('Y-m-d H:i:s')]);

        $unopened = $this->start();
        $this->acting->end($unopened['act']->id, ActingAsUser::ENDED_BY_ACTOR, $this->now);
        self::assertNull($this->acting->accept($unopened['token'], 'clinic', $this->now), 'the link of an ended act');
    }

    /** @return iterable<string, array{\Closure(self): mixed}> */
    public static function endings(): iterable
    {
        yield 'the owner ended the session they started from' => [static fn (self $t) => $t->signIns->endThis($t->ownerSession, SignInRegistry::ENDED_SIGNED_OUT, $t->now)];
        yield 'the owner set a new password' => [static fn (self $t) => $t->users->put($t->users->get('owner')->withPasswordHash('new'))];
        yield 'the owner is one no more' => [static fn (self $t) => $t->users->put(self::user('owner', UserRole::Admin, 'clinic'))];
        yield 'the owner was disabled' => [static fn (self $t) => $t->users->put($t->users->get('owner')->withStatus(UserStatus::Disabled))];
        yield 'the user was disabled' => [static fn (self $t) => $t->users->put($t->users->get('anna')->withStatus(UserStatus::Disabled))];
        yield 'the user became an owner' => [static fn (self $t) => $t->users->put(self::user('anna', UserRole::Owner, ''))];
        yield 'the user moved to another site' => [static fn (self $t) => $t->users->put(self::user('anna', UserRole::Admin, 'shop'))];
        yield 'the user was deleted' => [static fn (self $t) => $t->users->delete('anna')];
    }

    /** @param \Closure(self): mixed $change */
    #[Test]
    #[DataProvider('endings')]
    public function the_act_is_over_when(\Closure $change): void
    {
        ['act' => $act, 'token' => $token] = $this->start();
        $handle = (string) $this->acting->accept($token, 'clinic', $this->now);
        self::assertSame(SignInState::Live, $this->acting->check($handle, $this->now)->state);

        $change($this);

        self::assertSame(SignInState::None, $this->acting->check($handle, $this->now)->state);
        self::assertSame(SignInState::None, $this->acting->checkId($act->id, $this->now)->state);
    }

    #[Test]
    public function a_store_that_cannot_be_read_lets_nobody_in(): void
    {
        $handle = (string) $this->acting->accept($this->start()['token'], 'clinic', $this->now);
        $this->orm->getAdapter()->execute('DROP TABLE platform_user_act');

        $check = $this->acting->check($handle, $this->now);

        self::assertSame(SignInState::Unavailable, $check->state);
        self::assertNull($check->target);
    }

    /** @return iterable<string, array{string, PlatformUser, PlatformUser}> */
    public static function refusals(): iterable
    {
        $owner = self::user('owner', UserRole::Owner, '');
        $anna = self::user('anna', UserRole::Admin, 'clinic');
        yield 'an admin' => ['Only an owner signs in as a user.', self::user('boss', UserRole::Admin, 'clinic'), $anna];
        yield 'a disabled owner' => ['Only an owner signs in as a user.', $owner->withStatus(UserStatus::Disabled), $anna];
        yield 'another owner' => ['Nobody signs in as an owner.', $owner, self::user('two', UserRole::Owner, '')];
        yield 'themselves' => ['Nobody signs in as an owner.', $owner, $owner];
        yield 'a disabled user' => ['This user cannot sign in: the account is not active.', $owner, $anna->withStatus(UserStatus::Disabled)];
        yield 'a user of no site' => ['This user belongs to no site.', $owner, self::user('lost', UserRole::Editor, '')];
    }

    #[Test]
    #[DataProvider('refusals')]
    public function it_refuses(string $why, PlatformUser $actor, PlatformUser $target): void
    {
        try {
            $this->acting->start($actor, $this->ownerSession, $target, 'why', 30, '', $this->now);
            self::fail('refused');
        } catch (ActRefusedException $e) {
            self::assertSame($why, $e->getMessage());
        }
        self::assertSame([], $this->acting->acts());
    }

    #[Test]
    public function a_reason_and_a_sensible_time_are_required(): void
    {
        foreach ([['  ', 30], [str_repeat('я', 501), 30], ['ok', 0], ['ok', 481]] as [$reason, $minutes]) {
            try {
                $this->start($reason, $minutes);
                self::fail('refused: ' . $minutes);
            } catch (ActRefusedException) {
                self::assertSame([], $this->acting->acts());
            }
        }
        self::assertSame(str_repeat('я', 500), $this->start(str_repeat('я', 500), 480)['act']->reason);
    }

    #[Test]
    public function both_journals_and_the_act_say_what_happened(): void
    {
        $act = $this->start(minutes: 30)['act'];
        $this->acting->record($act->id, 'POST /os/app/cms/save', $this->now->modify('+1 minute'));
        $this->acting->record($act->id, 'tool ' . str_repeat('x', 300), $this->now->modify('+2 minutes'));

        $mine = $this->only($this->journal->of('owner'), SecurityEventKind::ActedAsUser);
        self::assertSame(['act' => $act->id, 'user' => 'anna', 'site' => 'clinic'], $mine->detail);
        self::assertSame('Firefox on Linux', $mine->client);
        $theirs = $this->only($this->journal->of('anna'), SecurityEventKind::OwnerSignedInAs);
        self::assertSame(['act' => $act->id, 'minutes' => 30], $theirs->detail, 'the user is not told who');
        self::assertSame('', $theirs->client);

        $done = $this->acting->done($act->id);
        self::assertSame(['POST /os/app/cms/save', 255], [$done[0]['action'], strlen($done[1]['action'])]);
        self::assertSame([], $this->acting->done('another'));
        self::assertSame([], $this->acting->acts('owner'));
    }

    #[Test]
    public function only_hashes_are_stored_and_a_year_later_the_audit_goes(): void
    {
        ['act' => $act, 'token' => $token] = $this->start();
        $handle = (string) $this->acting->accept($token, 'clinic', $this->now);
        $this->acting->record($act->id, 'POST /x', $this->now);
        $stored = json_encode($this->orm->getAdapter()->execute('SELECT * FROM platform_user_act')->fetchAll(), JSON_THROW_ON_ERROR);
        self::assertStringContainsString(hash('sha256', $handle), $stored);
        self::assertSame([43, 43, 43], array_map(strlen(...), [$handle, $token, $this->ownerSession]));
        self::assertStringNotContainsString($handle, $stored);
        self::assertStringNotContainsString($token, $stored);
        self::assertStringNotContainsString($this->ownerSession, $stored);

        $later = $this->now->modify('+366 days');
        $new = $this->acting->start($this->users->get('owner'), $this->ownerSession, $this->users->get('anna'), 'again', 30, '', $later)['act'];

        self::assertSame([$new->id], array_map(static fn ($a): string => $a->id, $this->acting->acts()));
        self::assertSame([], $this->acting->done($act->id));
    }

    /** @return array{act: \Semitexa\Platform\User\Domain\Model\UserAct, token: string} */
    private function start(string $reason = 'Broken gallery', int $minutes = 60): array
    {
        return $this->acting->start($this->users->get('owner'), $this->ownerSession, $this->users->get('anna'), $reason, $minutes, 'Firefox on Linux', $this->now);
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
