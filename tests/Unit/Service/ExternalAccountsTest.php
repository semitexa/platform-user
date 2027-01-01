<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Auth\Application\Service\ExternalSignInProviders;
use Semitexa\Auth\Domain\Model\ExternalIdentity;
use Semitexa\Core\Event\EventDispatcherInterface;
use Semitexa\Core\Session\Session;
use Semitexa\Core\Session\SessionHandlerInterface;
use Semitexa\Core\Tenant\Layer\TenantLayerInterface;
use Semitexa\Core\Tenant\Layer\TenantLayerValueInterface;
use Semitexa\Core\Tenant\TenantContextInterface;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\OrmManager;
use Semitexa\Platform\User\Application\Db\MySQL\Repository\PlatformUserRepository;
use Semitexa\Platform\User\Application\Service\EmailVerificationTokenStore;
use Semitexa\Platform\User\Application\Service\ExternalAccounts;
use Semitexa\Platform\User\Application\Service\PasswordHasher;
use Semitexa\Platform\User\Application\Service\SecurityJournal;
use Semitexa\Platform\User\Application\Service\UserAuthenticator;
use Semitexa\Platform\User\Domain\Contract\SignInConnectedMailerInterface;
use Semitexa\Platform\User\Domain\Enum\ExternalEntryOutcome as Outcome;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Enum\UserStatus;
use Semitexa\Platform\User\Domain\Event\MemberVerified;
use Semitexa\Platform\User\Domain\Model\ExternalEntry;
use Semitexa\Platform\User\Domain\Model\PlatformUser;

/** Whose account somebody is let in to, when an outside provider says who they are. */
final class ExternalAccountsTest extends TestCase
{
    private const string ANNA = '01900000-0000-7000-8000-000000000001';
    private const string BORIS = '01900000-0000-7000-8000-000000000002';
    private const string OWNER = '01900000-0000-7000-8000-000000000003';
    private const string PASSWORD = 'correct-horse-battery';

    private OrmManager $orm;
    private PlatformUserRepository $users;
    private SecurityJournal $journal;
    private EmailVerificationTokenStore $links;
    private ExternalAccounts $external;
    private \DateTimeImmutable $now;

    /** @var list<object> */
    private array $events = [];

    /** @var list<string> */
    private array $mails = [];

    private ?\Closure $listener = null;

    protected function setUp(): void
    {
        $this->orm = new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true));
        foreach ([
            'CREATE TABLE platform_user (
                id BLOB PRIMARY KEY, email VARCHAR(255) NOT NULL, password_hash TEXT NOT NULL, display_name VARCHAR(255) NOT NULL,
                tenant_id VARCHAR(64) NOT NULL, role VARCHAR(32) NOT NULL, status VARCHAR(16) NOT NULL, created_at DATETIME NOT NULL,
                updated_at DATETIME NULL, last_login_at DATETIME NULL, failed_attempts INT NOT NULL DEFAULT 0, locked_until DATETIME NULL,
                password_issued_by_operator INT NOT NULL DEFAULT 0, credential_version INT NOT NULL DEFAULT 0, row_version INT NOT NULL DEFAULT 0,
                tokens_count_from DATETIME NULL, UNIQUE (tenant_id, email))',
            'CREATE TABLE platform_user_external_sign_in (
                id CHAR(32) PRIMARY KEY, identity_hash CHAR(64) NOT NULL, user_id VARCHAR(36) NOT NULL, tenant_id VARCHAR(64) NOT NULL,
                provider VARCHAR(32) NOT NULL, issuer VARCHAR(255) NOT NULL, name VARCHAR(120) NOT NULL, address VARCHAR(255) NOT NULL,
                connected_at DATETIME NOT NULL, last_used_at DATETIME NULL, UNIQUE (identity_hash, tenant_id))',
            'CREATE TABLE platform_user_email_verification (
                token_hash CHAR(64) PRIMARY KEY, user_id VARCHAR(36) NOT NULL, tenant_id VARCHAR(64) NOT NULL,
                created_at DATETIME NOT NULL, expires_at DATETIME NOT NULL, used_at DATETIME NULL, credential_version INT NOT NULL DEFAULT 0)',
            'CREATE TABLE platform_user_security_event (id CHAR(32) PRIMARY KEY, user_id VARCHAR(36) NOT NULL, tenant_id VARCHAR(64) NOT NULL,
                kind VARCHAR(32) NOT NULL, at DATETIME NOT NULL, client VARCHAR(64) NOT NULL, detail VARCHAR(1024) NOT NULL)',
        ] as $sql) {
            $this->orm->getAdapter()->execute($sql);
        }
        $this->users = new PlatformUserRepository();
        $this->journal = new SecurityJournal();
        $this->links = new EmailVerificationTokenStore();
        $this->external = new ExternalAccounts();
        $authenticator = new UserAuthenticator();
        foreach ([$this->users, $this->journal, $this->links, $this->external] as $service) {
            self::set($service, 'orm', $this->orm);
        }
        self::set($authenticator, 'users', $this->users);
        self::set($authenticator, 'hasher', new PasswordHasher());
        self::set($this->external, 'users', $this->users);
        self::set($this->external, 'authenticator', $authenticator);
        self::set($this->external, 'signUpLinks', $this->links);
        self::set($this->external, 'journal', $this->journal);
        self::set($this->external, 'providers', new class extends ExternalSignInProviders {
            protected function installed(): array { return []; }
        });
        self::set($this->external, 'events', new class (function (object $event): void {
            $this->events[] = $event;
            $this->listener === null || ($this->listener)($event);
        }) implements EventDispatcherInterface {
            public function __construct(private \Closure $hear) {}
            public function create(string $eventClass, array $payload = []): object { throw new \LogicException('not asked here'); }
            public function dispatch(object $event): void { ($this->hear)($event); }
            public function addPostDispatchHook(callable $hook): void {}
        });
        self::set($this->external, 'mailer', new class (function (string $mail): void { $this->mails[] = $mail; }) implements SignInConnectedMailerInterface {
            public function __construct(private \Closure $sent) {}
            public function sendConnected(PlatformUser $user, string $provider, ExternalIdentity $identity): void { ($this->sent)("{$user->getEmail()} {$provider} {$identity->email}"); }
        });
        $this->now = new \DateTimeImmutable('@' . time());

        $this->users->save(self::user(self::ANNA, 'anna@clinic.test', 'clinic'));
        $this->users->save(self::user(self::BORIS, 'boris@clinic.test', 'clinic'));
        $this->users->save(self::user(self::OWNER, 'owner@agency.test', '', UserRole::Owner));
    }

    protected function tearDown(): void
    {
        $this->orm->shutdown();
    }

    #[Test]
    public function an_address_nobody_has_is_a_new_member_without_a_password(): void
    {
        $entry = $this->enter($session = self::browser(), self::github('New@Person.test', name: " Nel\u{202E}ly\n N. "), registerAt: 'clinic');

        self::assertSame(Outcome::Registered, $entry->outcome);
        $nelly = $entry->letIn();
        self::assertNotNull($nelly);
        self::assertEquals($this->users->findByEmail('new@person.test', 'clinic'), $nelly, 'as stored');
        self::assertSame(['new@person.test', 'Nel ly N.', 'clinic', UserRole::Member, UserStatus::Active], [$nelly->getEmail(), $nelly->getDisplayName(), $nelly->getTenantId(), $nelly->getRole(), $nelly->getStatus()]);
        self::assertSame('', $nelly->getPasswordHash());
        self::assertEquals([new MemberVerified($nelly->getId(), 'clinic')], $this->events);
        self::assertSame(['external_sign_in_connected'], $this->kinds($nelly->getId()));
        self::assertSame([], $this->mails, 'they did it themselves, just now');
        self::assertNull($this->external->waiting($session, $this->now));

        // And from now on, whatever address the provider has for them.
        $again = $this->enter(self::browser(), self::github('renamed@person.test', name: 'N'));
        self::assertSame([Outcome::SignedIn, $nelly->getId()], [$again->outcome, $again->letIn()?->getId()]);
        self::assertSame('new@person.test', $again->letIn()?->getEmail());
        self::assertCount(1, $this->events, 'told once');
    }

    #[Test]
    public function where_nobody_may_sign_up_a_stranger_stays_one(): void
    {
        $entry = $this->enter(self::browser(), self::github('new@person.test'));

        self::assertSame([Outcome::NoAccount, null], [$entry->outcome, $entry->letIn()]);
        self::assertCount(3, $this->users->findAll(null, true));
    }

    /** Anyone can type somebody's address at sign-up and wait for them to confirm it. */
    #[Test]
    public function a_sign_up_that_waits_at_the_address_is_taken_over_without_its_password_and_links(): void
    {
        $draft = self::user('01900000-0000-7000-8000-000000000009', 'new@person.test', 'clinic', UserRole::Member, UserStatus::Pending);
        $this->users->save($draft);
        $link = $this->links->issue($draft->getId(), 'clinic', $this->now, $this->now->modify('+1 day'));
        self::assertSame(Outcome::NoAccount, $this->enter(self::browser(), self::github('new@person.test', name: 'Nelly'))->outcome, 'closed to sign-ups, a draft is no account');

        $entry = $this->enter(self::browser(), self::github('new@person.test', name: 'Nelly'), registerAt: 'clinic');

        self::assertSame(Outcome::Registered, $entry->outcome);
        $stored = $this->get($draft->getId());
        self::assertSame([UserStatus::Active, 'Nelly', ''], [$stored->getStatus(), $stored->getDisplayName(), $stored->getPasswordHash()]);
        self::assertFalse($stored->verifyPassword(self::PASSWORD), 'whoever typed it');
        self::assertGreaterThan($draft->getCredentialVersion(), $stored->getCredentialVersion());
        self::assertNull($this->links->peek($link, $this->now));
    }

    #[Test]
    public function an_account_with_the_same_address_is_not_connected_until_its_password_is_shown(): void
    {
        $session = self::browser();
        $entry = $this->enter($session, self::github('anna@clinic.test', name: 'Ann'), registerAt: 'clinic');

        self::assertSame(Outcome::ToConfirm, $entry->outcome);
        self::assertNull($entry->letIn(), 'nobody is signed in by an address');
        self::assertSame([], $this->external->of($this->get(self::ANNA)));
        $waiting = $this->external->waiting($session, $this->now);
        self::assertSame([self::ANNA, 'Ann', 'anna@clinic.test', null], [$waiting?->userId, $waiting?->identity->name, $waiting?->identity->email, $waiting?->provenUnder]);

        foreach (['', 'not-the-password-at-all'] as $wrong) {
            $answer = $this->external->confirm($session, self::site('clinic'), null, $wrong, $this->now);
            self::assertSame([Outcome::NotProven, null], [$answer->outcome, $answer->letIn()]);
        }
        self::assertSame(1, $this->get(self::ANNA)->getFailedAttempts(), 'a guess like any other');
        self::assertSame([], $this->external->of($this->get(self::ANNA)));

        $answer = $this->external->confirm($session, self::site('clinic'), null, self::PASSWORD, $this->now);
        self::assertSame([Outcome::Connected, self::ANNA], [$answer->outcome, $answer->letIn()?->getId()]);
        self::assertSame(['anna@clinic.test github anna@clinic.test'], $this->mails);
        self::assertSame(['external_sign_in_connected'], $this->kinds(self::ANNA));
        self::assertSame(Outcome::Expired, $this->external->confirm($session, self::site('clinic'), null, self::PASSWORD, $this->now)->outcome, 'once');

        self::assertSame(self::ANNA, $this->enter(self::browser(), self::github('anna@clinic.test'))->letIn()?->getId());
        self::assertTrue($this->get(self::ANNA)->verifyPassword(self::PASSWORD), 'her password still works');
    }

    /** Her password given at the sign-in page, in the same browser and after it began to wait, is the other proof. */
    #[Test]
    public function her_password_given_at_a_sign_in_is_a_proof_while_she_stays_signed_in(): void
    {
        $session = self::browser();
        self::assertSame(Outcome::ToConfirm, $this->enter($session, self::gitlab('anna@clinic.test'))->outcome);
        $this->external->proven($session, $this->get(self::ANNA), $this->now);

        // Her session was ended from elsewhere, or is another's now: whoever sits there has shown nothing.
        foreach ([null, $this->get(self::BORIS)] as $signedIn) {
            self::assertFalse($this->external->isProven($this->external->waiting($session, $this->now) ?? self::fail(), $signedIn));
            self::assertSame(Outcome::NotProven, $this->external->confirm($session, self::site('clinic'), $signedIn, now: $this->now)->outcome);
        }
        self::assertSame([], $this->methods(self::ANNA), 'nor has she said yes');

        $anna = $this->get(self::ANNA);
        self::assertTrue($this->external->isProven($this->external->waiting($session, $this->now) ?? self::fail(), $anna));
        self::assertSame(Outcome::Connected, $this->external->confirm($session, self::site('clinic'), $anna, now: $this->now)->outcome);
        self::assertSame(['gitlab'], $this->methods(self::ANNA));
    }

    /** A browser that is signed in at the provider comes back without anybody having been asked anything. */
    #[Test]
    public function a_provider_is_a_proof_only_of_an_account_without_a_password(): void
    {
        $this->connected(self::ANNA, self::github('anna@clinic.test'));
        $session = self::browser();
        $this->enter($session, self::gitlab('anna@clinic.test'));
        self::assertSame(Outcome::SignedIn, $this->enter($session, self::github('anna@clinic.test'))->outcome);

        $anna = $this->get(self::ANNA);
        self::assertSame(Outcome::NotProven, $this->external->confirm($session, self::site('clinic'), $anna, now: $this->now)->outcome);
        self::assertSame(Outcome::Connected, $this->external->confirm($session, self::site('clinic'), $anna, self::PASSWORD, $this->now)->outcome, 'it still waits for her password');

        $nelly = $this->enter($session = self::browser(), self::github('new@person.test', '43'), registerAt: 'clinic')->letIn() ?? self::fail();
        $this->external->connect($session, self::gitlab('new@person.test', '43'), $nelly, $this->now);
        self::assertSame(Outcome::NotProven, $this->external->confirm($session, self::site('clinic'), $nelly, now: $this->now)->outcome, 'signed in is not enough');
        $this->enter($session, self::github('new@person.test', '43'));
        self::assertSame(Outcome::Connected, $this->external->confirm($session, self::site('clinic'), $nelly, now: $this->now)->outcome);
    }

    #[Test]
    public function whoever_arrives_finds_only_what_waits_for_them(): void
    {
        $session = self::browser();
        $this->enter($session, self::github('anna@clinic.test'));

        $this->external->arrived($session, $this->get(self::ANNA), $this->now);
        self::assertNull(($this->external->waiting($session, $this->now) ?? self::fail())->provenUnder, 'which proves nothing');

        $this->external->arrived($session, $this->get(self::BORIS), $this->now);
        self::assertNull($this->external->waiting($session, $this->now));
    }

    #[Test]
    public function somebody_else_who_signs_in_gets_nothing_that_waited(): void
    {
        $session = self::browser();
        $this->enter($session, self::github('anna@clinic.test'));

        $this->external->proven($session, $this->get(self::BORIS), $this->now);

        self::assertNull($this->external->waiting($session, $this->now));
        self::assertSame(Outcome::Expired, $this->external->confirm($session, self::site('clinic'), null, self::PASSWORD, $this->now)->outcome);
        self::assertSame([[], []], [$this->methods(self::ANNA), $this->methods(self::BORIS)]);
    }

    /** Whoever had the old password signed in, and waits with a provider's account of their own. */
    #[Test]
    public function a_password_set_meanwhile_takes_the_proof_back(): void
    {
        $session = self::browser();
        $this->external->connect($session, self::github('thief@evil.test'), $this->get(self::ANNA), $this->now);
        $this->external->proven($session, $this->get(self::ANNA), $this->now);

        $before = $this->get(self::ANNA);
        $this->users->update($before->withPasswordHash(self::hash('a-new-password-of-hers'), endsTokens: true));

        foreach ([null, $before, $this->get(self::ANNA)] as $signedIn) {
            self::assertSame(Outcome::NotProven, $this->external->confirm($session, self::site('clinic'), $signedIn, now: $this->now)->outcome);
            self::assertSame(Outcome::NotProven, $this->external->confirm($session, self::site('clinic'), $signedIn, self::PASSWORD, $this->now)->outcome);
        }
        self::assertSame([], $this->methods(self::ANNA));
    }

    #[Test]
    public function what_waits_waits_ten_minutes(): void
    {
        $session = self::browser();
        $this->enter($session, self::github('anna@clinic.test'));

        self::assertNotNull($this->external->waiting($session, $this->now->modify('+600 seconds')));
        self::assertNull($this->external->waiting($session, $this->now->modify('+601 seconds')));
        self::assertSame(Outcome::Expired, $this->external->confirm($session, self::site('clinic'), null, self::PASSWORD, $this->now->modify('+601 seconds'))->outcome);
        self::assertSame([], $this->methods(self::ANNA));
    }

    #[Test]
    public function what_was_begun_on_one_site_is_not_confirmed_on_another(): void
    {
        $session = self::browser();
        $this->enter($session, self::github('anna@clinic.test'));

        self::assertSame(Outcome::Expired, $this->external->confirm($session, self::site('shop'), null, self::PASSWORD, $this->now)->outcome);
        self::assertSame([], $this->methods(self::ANNA));
    }

    /** An open session is not enough to let somebody in for good. */
    #[Test]
    public function connecting_from_the_settings_asks_for_the_proof_as_well(): void
    {
        $session = self::browser();

        self::assertSame(Outcome::ToConfirm, $this->external->connect($session, self::github('ann@home.test'), $this->get(self::ANNA), $this->now)->outcome);
        self::assertSame(Outcome::NotProven, $this->external->confirm($session, self::site('clinic'), $this->get(self::ANNA), now: $this->now)->outcome);
        self::assertSame(Outcome::Connected, $this->external->confirm($session, self::site('clinic'), null, self::PASSWORD, $this->now)->outcome);

        self::assertSame(['anna@clinic.test github ann@home.test'], $this->mails, 'to the account\'s own address');
        self::assertSame(Outcome::Connected, $this->external->connect($session, self::github('ann@home.test'), $this->get(self::ANNA), $this->now)->outcome, 'already');
        self::assertSame(Outcome::Taken, $this->external->connect($session, self::github('ann@home.test'), $this->get(self::BORIS), $this->now)->outcome);
        self::assertNull($this->external->waiting($session, $this->now));
    }

    #[Test]
    public function one_provider_s_account_is_one_account_s_here(): void
    {
        [$one, $two] = [self::browser(), self::browser()];
        $this->external->connect($one, self::github('ann@home.test'), $this->get(self::ANNA), $this->now);
        $this->external->connect($two, self::github('ann@home.test'), $this->get(self::BORIS), $this->now);

        self::assertSame(Outcome::Connected, $this->external->confirm($one, self::site('clinic'), null, self::PASSWORD, $this->now)->outcome);
        $second = $this->external->confirm($two, self::site('clinic'), null, self::PASSWORD, $this->now);
        self::assertSame([Outcome::Taken, null], [$second->outcome, $second->letIn()]);
        self::assertSame([], $this->methods(self::BORIS));
    }

    /** The same number at another server is another person, and so is the same server under another name. */
    #[Test]
    public function a_person_is_their_id_at_that_very_server(): void
    {
        $this->connected(self::ANNA, self::gitlab('anna@clinic.test', subject: '7'));

        foreach ([
            self::gitlab('x@y.test', subject: '7', issuer: 'https://gitlab.evil.test'),
            self::gitlab('x@y.test', subject: '77'),
            self::github('x@y.test', subject: '7'),
            self::gitlab('x@y.test', subject: 'A7', issuer: 'https://gitlab.com'),
        ] as $other) {
            self::assertSame(Outcome::NoAccount, $this->enter(self::browser(), $other)->outcome);
        }
        self::assertSame(self::ANNA, $this->enter(self::browser(), self::gitlab('x@y.test', subject: '7'))->letIn()?->getId());
    }

    /** @return iterable<string, array{\Closure(PlatformUser): PlatformUser}> */
    public static function ends(): iterable
    {
        yield 'a password set without the old one' => [static fn (PlatformUser $user): PlatformUser => $user->withPasswordHash(self::hash('a-new-password-of-hers'), endsTokens: true)];
        yield 'a password an operator issued' => [static fn (PlatformUser $user): PlatformUser => $user->withPasswordIssuedByOperator(self::hash('an-issued-password'))];
        yield 'switched off, and on again' => [static fn (PlatformUser $user): PlatformUser => $user->withStatus(UserStatus::Disabled)->withStatus(UserStatus::Active)];
    }

    /**
     * By the account's own row: no listener has run here.
     *
     * @param \Closure(PlatformUser): PlatformUser $end
     */
    #[Test]
    #[DataProvider('ends')]
    public function what_was_connected_before_signs_in_no_more(\Closure $end): void
    {
        $this->connected(self::ANNA, self::github('thief@evil.test'), $this->now->modify('-1 minute'));
        self::assertSame(['github'], $this->methods(self::ANNA));

        $this->users->update($end($this->get(self::ANNA)));

        self::assertSame([], $this->methods(self::ANNA));
        self::assertSame(Outcome::NoAccount, $this->enter(self::browser(), self::github('thief@evil.test'))->outcome);

        // The place it held is free: for her, and for another account.
        $this->connected(self::BORIS, self::github('thief@evil.test'), new \DateTimeImmutable('@' . time()));
        self::assertSame(self::BORIS, $this->enter(self::browser(), self::github('thief@evil.test'))->letIn()?->getId());
    }

    /** Which of the two came first could not be told afterwards, so nothing is connected in that second. */
    #[Test]
    public function nothing_is_connected_in_the_very_second_of_a_reset(): void
    {
        $this->users->update($this->get(self::ANNA)->withPasswordHash(self::hash('a-new-password-of-hers'), endsTokens: true));
        $second = $this->get(self::ANNA)->getTokensCountFrom();
        self::assertNotNull($second);

        $this->external->connect($session = self::browser(), self::github('thief@evil.test'), $this->get(self::ANNA), $second);
        $this->external->proven($session, $this->get(self::ANNA), $second);
        self::assertSame(Outcome::TryAgain, $this->external->confirm($session, self::site('clinic'), $this->get(self::ANNA), now: $second)->outcome);
        self::assertSame([[], []], [$this->methods(self::ANNA), $this->mails], 'and nobody is told that it is connected');

        $this->connected(self::ANNA, self::github('thief@evil.test'), $second->modify('+1 second'), proven: true);
        self::assertSame(['github'], $this->methods(self::ANNA));
    }

    #[Test]
    public function an_account_switched_off_is_not_let_in_and_is_not_made_anew(): void
    {
        $this->connected(self::ANNA, self::github('anna@clinic.test'));
        $this->users->update($this->get(self::ANNA)->withStatus(UserStatus::Disabled));

        foreach ([self::github('anna@clinic.test'), self::gitlab('anna@clinic.test')] as $identity) {
            $session = self::browser();
            $entry = $this->enter($session, $identity, registerAt: 'clinic');
            self::assertSame([Outcome::NotLetIn, null], [$entry->outcome, $entry->letIn()]);
            self::assertNull($this->external->waiting($session, $this->now));
        }
        self::assertCount(3, $this->users->findAll(null, true));
    }

    #[Test]
    public function an_account_of_another_site_is_none_here(): void
    {
        $this->connected(self::ANNA, self::github('anna@clinic.test'));

        self::assertSame(Outcome::NoAccount, $this->enter(self::browser(), self::github('anna@clinic.test'), 'shop')->outcome);
        $there = $this->enter(self::browser(), self::github('anna@clinic.test'), 'shop', 'shop');
        self::assertSame([Outcome::Registered, 'shop'], [$there->outcome, $there->letIn()?->getTenantId()]);
        self::assertSame(self::ANNA, $this->enter(self::browser(), self::github('anna@clinic.test'))->letIn()?->getId(), 'each on its own site');
    }

    /** An owner signs in on every site, so their address is an account on each. */
    #[Test]
    public function an_owner_s_address_makes_no_member(): void
    {
        $session = self::browser();

        self::assertSame(Outcome::ToConfirm, $this->enter($session, self::github('owner@agency.test'), registerAt: 'clinic')->outcome);
        self::assertSame(self::OWNER, $this->external->confirm($session, self::site('clinic'), null, self::PASSWORD, $this->now)->letIn()?->getId());
        self::assertSame(self::OWNER, $this->enter(self::browser(), self::github('owner@agency.test'), 'shop')->letIn()?->getId());
    }

    /** Guessing her password must not keep her out, nor does her signing in give the guesses back. */
    #[Test]
    public function guesses_of_the_password_do_not_count_here(): void
    {
        $this->connected(self::ANNA, self::github('anna@clinic.test'));
        $this->users->update($this->get(self::ANNA)->withFailedLogin(1, 900));

        self::assertSame(Outcome::SignedIn, $this->enter(self::browser(), self::github('anna@clinic.test'))->outcome);

        $anna = $this->get(self::ANNA);
        self::assertTrue($anna->isLocked());
        self::assertSame(1, $anna->getFailedAttempts());
        self::assertEquals($this->now, $anna->getLastLoginAt());
        self::assertEquals($this->now, $this->external->of($anna)[0]->lastUsedAt);
    }

    #[Test]
    public function a_listener_that_fails_leaves_nobody_behind(): void
    {
        $this->listener = static fn () => throw new \Semitexa\Orm\Exception\StaleAggregateException('its own write');
        try {
            $this->enter(self::browser(), self::github('new@person.test'), registerAt: 'clinic');
            self::fail('the failure is said');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('a listener of MemberVerified failed', $e->getMessage());
        }
        self::assertNull($this->users->findByEmail('new@person.test', 'clinic'));
        self::assertSame(Outcome::NoAccount, $this->enter(self::browser(), self::github('new@person.test'))->outcome);

        $this->listener = null;
        self::assertSame(Outcome::Registered, $this->enter(self::browser(), self::github('new@person.test'), registerAt: 'clinic')->outcome);
    }

    #[Test]
    public function the_last_way_in_stays(): void
    {
        $nelly = $this->enter(self::browser(), self::github('new@person.test'), registerAt: 'clinic')->letIn();
        self::assertNotNull($nelly);
        $github = $this->external->of($nelly)[0];

        self::assertFalse($this->external->mayDisconnect($nelly));
        self::assertFalse($this->external->disconnect($nelly, $github->id, $this->now));
        self::assertSame(['github'], $this->methods($nelly->getId()));

        $this->connected($nelly->getId(), self::gitlab('new@person.test'), proven: true);
        self::assertFalse($this->external->disconnect($this->get(self::ANNA), $github->id, $this->now), 'not hers to disconnect');
        self::assertTrue($this->external->disconnect($nelly, $github->id, $this->now));
        self::assertSame(['gitlab'], $this->methods($nelly->getId()));
        // In one second, so in no order.
        self::assertEqualsCanonicalizing(['external_sign_in_connected', 'external_sign_in_connected', 'external_sign_in_disconnected'], $this->kinds($nelly->getId()));
        self::assertSame(Outcome::ToConfirm, $this->enter(self::browser(), self::github('new@person.test'))->outcome, 'an address like any other');
    }

    #[Test]
    public function one_with_a_password_may_disconnect_them_all(): void
    {
        $this->connected(self::ANNA, self::github('anna@clinic.test'));

        self::assertTrue($this->external->disconnect($this->get(self::ANNA), $this->external->of($this->get(self::ANNA))[0]->id, $this->now));
        self::assertSame([], $this->methods(self::ANNA));
    }

    #[Test]
    public function everything_goes_with_the_account(): void
    {
        $this->connected(self::ANNA, self::github('anna@clinic.test'));
        $this->connected(self::ANNA, self::gitlab('anna@clinic.test'));

        self::assertSame(2, $this->external->endAllOf(self::ANNA));
        self::assertSame([], $this->methods(self::ANNA));
    }

    private function enter(Session $session, ExternalIdentity $identity, string $site = 'clinic', ?string $registerAt = null): ExternalEntry
    {
        return $this->external->enter($session, $identity, self::site($site), $registerAt, $this->now);
    }

    private function connected(string $userId, ExternalIdentity $identity, ?\DateTimeImmutable $at = null, bool $proven = false): void
    {
        $session = self::browser();
        $this->external->connect($session, $identity, $this->get($userId), $at ?? $this->now);
        $proven && $this->external->proven($session, $this->get($userId), $at ?? $this->now);
        self::assertSame(Outcome::Connected, $this->external->confirm($session, self::site($this->get($userId)->getTenantId()), $proven ? $this->get($userId) : null, $proven ? '' : self::PASSWORD, $at ?? $this->now)->outcome);
        $this->mails = [];
    }

    private function get(string $id): PlatformUser
    {
        return $this->users->findById($id) ?? throw new \LogicException('no such account');
    }

    /** @return list<string> */
    private function methods(string $userId): array
    {
        $providers = array_column($this->external->of($this->get($userId)), 'provider');
        sort($providers);

        return $providers;
    }

    /** @return list<string> */
    private function kinds(string $userId): array
    {
        return array_map(static fn ($event): string => $event->kind->value, $this->journal->of($userId));
    }

    private static function github(string $email, string $subject = '42', string $name = 'ada'): ExternalIdentity
    {
        return new ExternalIdentity('github', 'https://github.com', $subject, $email, true, $name);
    }

    private static function gitlab(string $email, string $subject = '42', string $issuer = 'https://gitlab.com'): ExternalIdentity
    {
        return new ExternalIdentity('gitlab', $issuer, $subject, $email, true, 'ada');
    }

    private static function user(string $id, string $email, string $site, UserRole $role = UserRole::Member, UserStatus $status = UserStatus::Active): PlatformUser
    {
        return new PlatformUser(id: $id, email: $email, passwordHash: self::hash(self::PASSWORD), displayName: 'Somebody', tenantId: $site, role: $role, status: $status);
    }

    private static function hash(string $password): string
    {
        return password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]);
    }

    private static function browser(): Session
    {
        return new Session(bin2hex(random_bytes(16)), new class implements SessionHandlerInterface {
            public function read(string $sessionId): array { return []; }
            public function write(string $sessionId, array $data, int $lifetimeSeconds = 3600): void {}
            public function destroy(string $sessionId): void {}
        }, 'session');
    }

    private static function site(string $id): TenantContextInterface
    {
        return new class ($id) implements TenantContextInterface {
            public function __construct(private string $id) {}
            public function getTenantId(): string { return $this->id; }
            public function isDefault(): bool { return false; }
            public function getLayer(TenantLayerInterface $layer): ?TenantLayerValueInterface { return null; }
            public function hasLayer(TenantLayerInterface $layer): bool { return false; }
        };
    }

    private static function set(object $service, string $property, object $value): void
    {
        (new \ReflectionProperty($service, $property))->setValue($service, $value);
    }
}
