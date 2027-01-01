<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\Exception\StaleAggregateException;
use Semitexa\Orm\OrmManager;
use Semitexa\Platform\User\Application\Console\Command\UserEmailCommand;
use Semitexa\Platform\User\Application\Db\MySQL\Repository\PlatformUserRepository;
use Semitexa\Platform\User\Application\Service\AccountEmail;
use Semitexa\Platform\User\Application\Service\PasswordHasher;
use Semitexa\Platform\User\Application\Service\PasswordResetService;
use Semitexa\Platform\User\Application\Service\PasswordResetTokenStore;
use Semitexa\Platform\User\Application\Service\SecurityJournal;
use Semitexa\Platform\User\Auth\UserPrincipal;
use Semitexa\Platform\User\Domain\Contract\EmailChangeMailerInterface;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;
use Semitexa\Platform\User\Domain\Enum\PasswordResetOutcome;
use Semitexa\Platform\User\Domain\Enum\AccountRefusal;
use Semitexa\Platform\User\Domain\Enum\SecurityEventKind;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Enum\UserStatus;
use Semitexa\Platform\User\Domain\Exception\EmailChangeRefusedException;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Semitexa\Platform\User\Domain\Model\UserAct;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/** An account's email changes without a new account (tk-user-email-change), on real tables in in-memory SQLite. */
final class AccountEmailTest extends TestCase
{
    private const string OWNER = '01900000-0000-7000-8000-000000000001';
    private const string ANNA = '01900000-0000-7000-8000-000000000002';
    private const string BORIS = '01900000-0000-7000-8000-000000000003';
    private const string OTHER = '01900000-0000-7000-8000-000000000004';

    private OrmManager $orm;
    private PlatformUserRepository $users;
    private PasswordResetTokenStore $resets;
    private SecurityJournal $journal;
    private AccountEmail $emails;
    private \DateTimeImmutable $now;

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
            'CREATE TABLE platform_user_password_reset (
                token_hash CHAR(64) PRIMARY KEY, user_id VARCHAR(36) NOT NULL, tenant_id VARCHAR(64) NOT NULL,
                created_at DATETIME NOT NULL, expires_at DATETIME NOT NULL, used_at DATETIME NULL, credential_version INT NOT NULL DEFAULT 0)',
            'CREATE TABLE platform_user_security_event (id CHAR(32) PRIMARY KEY, user_id VARCHAR(36) NOT NULL, tenant_id VARCHAR(64) NOT NULL,
                kind VARCHAR(32) NOT NULL, at DATETIME NOT NULL, client VARCHAR(64) NOT NULL, detail VARCHAR(1024) NOT NULL)',
        ] as $sql) {
            $this->orm->getAdapter()->execute($sql);
        }
        $this->users = new PlatformUserRepository();
        $this->resets = new PasswordResetTokenStore();
        $this->journal = new SecurityJournal();
        $this->emails = new AccountEmail();
        foreach ([$this->users, $this->resets, $this->journal, $this->emails] as $service) {
            self::set($service, 'orm', $this->orm);
        }
        self::set($this->emails, 'users', $this->users);
        self::set($this->emails, 'resets', $this->resets);
        self::set($this->emails, 'journal', $this->journal);
        $this->now = new \DateTimeImmutable('2026-12-23 09:00:00');

        $this->users->save(self::user(self::OWNER, 'owner@agency.test', '', UserRole::Owner));
        $this->users->save(self::user(self::ANNA, 'anna@clients.invalid', 'clinic', UserRole::Admin));
        $this->users->save(self::user(self::BORIS, 'boris@clinic.test', 'clinic', UserRole::Editor));
        $this->users->save(self::user(self::OTHER, 'anna@clinic.test', 'shop', UserRole::Admin));
    }

    protected function tearDown(): void
    {
        $this->orm->shutdown();
    }

    #[Test]
    public function the_same_account_signs_in_with_the_new_address(): void
    {
        $link = $this->resets->issue(self::ANNA, 'clinic', $this->now, $this->now->modify('+1 hour'));
        $before = $this->get(self::ANNA);

        $changed = $this->emails->change($before, ' Anna@Clinic.test ', new UserPrincipal($this->get(self::OWNER)), $this->now);

        self::assertSame('anna@clinic.test', $changed->getEmail(), 'taken on another site only');
        self::assertEquals($this->get(self::ANNA), $changed, 'as stored, so it can be changed further');
        self::assertNull($this->users->findByEmail('anna@clients.invalid', 'clinic'));
        $after = $this->users->findByEmail('anna@clinic.test', 'clinic');
        self::assertSame(
            [self::ANNA, $before->getPasswordHash(), $before->getCredentialVersion(), $before->getRole()],
            [$after?->getId(), $after?->getPasswordHash(), $after?->getCredentialVersion(), $after?->getRole()],
        );
        self::assertNull($this->resets->claim($link, $this->now), 'a link mailed to the old address');
        $told = $this->journal->of(self::ANNA);
        self::assertCount(1, $told);
        self::assertSame(SecurityEventKind::EmailChanged, $told[0]->kind);
        self::assertSame(['from' => 'anna@clients.invalid', 'to' => 'anna@clinic.test', 'by' => self::OWNER], $told[0]->detail);

        // The same address again is no change of it and no entry; what else was changed is stored.
        $link = $this->resets->issue(self::ANNA, 'clinic', $this->now, $this->now->modify('+1 hour'));
        $this->emails->change($changed->withDisplayName('Anna K.'), 'anna@clinic.test', null, $this->now);
        self::assertSame('Anna K.', $this->get(self::ANNA)->getDisplayName());
        self::assertCount(1, $this->journal->of(self::ANNA));
        self::assertNotNull($this->resets->claim($link, $this->now));
    }

    /**
     * Review, platform-user#31: a request that read the old address can add its link while the
     * change is stored, where the change does not see it, so the link itself says whom it is for.
     */
    #[Test]
    public function a_link_mailed_to_the_old_address_resets_nothing_even_if_the_change_did_not_end_it(): void
    {
        $issue = fn (string $sentTo): string => $this->resets->issue(self::ANNA, 'clinic', $this->now, $this->now->modify('+1 hour'), $this->get(self::ANNA)->getCredentialVersion(), $sentTo);
        $this->emails->change($this->get(self::ANNA), 'anna@clinic.test', null, $this->now);
        [$late, $other, $new] = [$issue('anna@clients.invalid'), $issue('anna@clients.invalid'), $issue('anna@clinic.test')];
        $reset = new PasswordResetService();
        self::set($reset, 'tokens', $this->resets);
        self::set($reset, 'hasher', new PasswordHasher());
        self::set($reset, 'users', $this->users);
        $use = fn (string $token): PasswordResetOutcome => $reset->reset($token, 'a-brand-new-passphrase', $this->now)->outcome;

        self::assertSame(PasswordResetOutcome::InvalidToken, $use($late));
        self::assertSame(PasswordResetOutcome::InvalidToken, $use(substr($other, 0, 43)), 'without its mark it is no link');
        self::assertSame(PasswordResetOutcome::InvalidToken, $use($issue('')), 'one from before links carried the address');
        self::assertSame('x', $this->get(self::ANNA)->getPasswordHash());
        self::assertSame(PasswordResetOutcome::Reset, $use($new));
        self::assertTrue(password_verify('a-brand-new-passphrase', $this->get(self::ANNA)->getPasswordHash()));
    }

    /** Review, platform-user#31: the check was left to the caller. */
    #[Test]
    public function a_change_by_someone_who_may_not_make_it_is_refused(): void
    {
        $anna = $this->get(self::ANNA);
        try {
            $this->emails->change($anna, 'anna@clinic.test', new UserPrincipal($anna), $this->now);
            self::fail('changed by its own holder');
        } catch (EmailChangeRefusedException $e) {
            self::assertStringStartsWith('Your own email is changed', $e->getMessage());
            self::assertSame(AccountRefusal::OwnEmail, $e->why);
        }
        self::assertSame('anna@clients.invalid', $this->get(self::ANNA)->getEmail());
    }

    /** Review, platform-user#31: the rule read the role and status asked for, and none was asked when the email stayed. */
    #[Test]
    public function the_edits_stored_with_an_email_are_judged_by_the_account_as_stored(): void
    {
        $admin = new UserPrincipal($this->get(self::ANNA));
        $boris = $this->get(self::BORIS);
        $why = function (PlatformUser $user, string $email, UserPrincipal $by): string {
            try {
                $this->emails->change($user, $email, $by, $this->now);
            } catch (EmailChangeRefusedException $e) {
                return $e->getMessage();
            }

            return 'changed';
        };

        self::assertSame('You cannot give a role above your own.', $why($boris->withRole(UserRole::Owner), $boris->getEmail(), $admin), 'the same email');
        self::assertSame('You cannot give a role above your own.', $why($boris->withRole(UserRole::Owner), 'boris2@clinic.test', $admin));
        self::assertSame('You do not administer this user.', $why($this->get(self::OWNER)->withRole(UserRole::Member), 'owner2@install.test', $admin), 'an owner staged as a member');
        self::assertEquals($boris, $this->get(self::BORIS));
        self::assertSame('changed', $why($boris->withDisplayName('Boris B.'), $boris->getEmail(), $admin));
        self::assertSame('Boris B.', $this->get(self::BORIS)->getDisplayName());
    }

    /** Review, platform-user#31: stored as an edit, each of these skipped what its own path asks and ends. */
    #[Test]
    public function nothing_but_a_name_and_a_role_set_on_the_account_is_stored(): void
    {
        $anna = $this->get(self::ANNA);
        $asSite = static fn (string $site): PlatformUser => new PlatformUser(id: $anna->getId(), email: $anna->getEmail(), passwordHash: $anna->getPasswordHash(), displayName: $anna->getDisplayName(), tenantId: $site, role: $anna->getRole(), rowVersion: $anna->getRowVersion());
        foreach ([
            'an email' => [$anna->withEmail('new@clinic.test'), 'new@clinic.test'],
            'a status, the email stays' => [$anna->withStatus(UserStatus::Disabled), $anna->getEmail()],
            'a status, with a new email' => [$anna->withStatus(UserStatus::Disabled), 'new@clinic.test'],
            'a site' => [$asSite('elsewhere'), $anna->getEmail()],
            'a password, the email stays' => [$anna->withPasswordHash('other'), $anna->getEmail()],
            'a password, with a new email' => [$anna->withPasswordIssuedByOperator('other'), 'new@clinic.test'],
            'a rehash' => [$anna->withRehashedPassword('other'), 'new@clinic.test'],
        ] as $what => [$staged, $email]) {
            $thrown = null;
            try {
                $this->emails->change($staged, $email, null, $this->now);
            } catch (StaleAggregateException $e) {
                $thrown = $e->getMessage();
            }
            self::assertSame('Only a name and a role may be changed on the account together with its email.', $thrown, $what);
            self::assertEquals($anna, $this->get(self::ANNA), $what);
        }
        self::assertSame([], $this->journal->of(self::ANNA));

        // Whatever else it carries is left as the row has it.
        $this->emails->change($anna->withFailedLogin(1, 600)->withDisplayName('Anna K.'), $anna->getEmail(), null, $this->now);
        self::assertSame(['Anna K.', 0, null], [$this->get(self::ANNA)->getDisplayName(), $this->get(self::ANNA)->getFailedAttempts(), $this->get(self::ANNA)->getLockedUntil()]);
    }

    /** Review, platform-user#31: a project's own repository answers null for an address two sites have. */
    #[Test]
    public function an_owner_takes_no_address_that_several_sites_have_without_the_lookup(): void
    {
        self::set($this->emails, 'users', new class ($this->users) implements PlatformUserRepositoryInterface {
            public function __construct(private readonly PlatformUserRepositoryInterface $real) {}
            public function findById(string $id): ?PlatformUser { return $this->real->findById($id); }
            public function findByEmail(string $email, ?string $tenantId = null): ?PlatformUser { return $tenantId === null ? null : $this->real->findByEmail($email, $tenantId); }
            public function findAll(?string $tenantId = null, bool $includeDisabled = false): array { return $this->real->findAll($tenantId, $includeDisabled); }
            public function save(PlatformUser $user): void { $this->real->save($user); }
            public function update(PlatformUser $user): void { $this->real->update($user); }
            public function delete(string $id): void { $this->real->delete($id); }
        });

        self::assertSame('Another account that signs in here already has this email.', $this->whyNot($this->get(self::OWNER), $this->get(self::BORIS)->getEmail()));
    }

    /** Review, platform-user#31: the link was used up, the email changed, and the reset then read the new account. */
    #[Test]
    public function a_reset_under_way_while_the_email_changes_sets_no_password(): void
    {
        $link = $this->resets->issue(self::ANNA, 'clinic', $this->now, $this->now->modify('+1 hour'), $this->get(self::ANNA)->getCredentialVersion(), 'anna@clients.invalid');
        $changeFirst = fn () => $this->emails->change($this->get(self::ANNA), 'anna@clinic.test', null, $this->now);
        $reset = new PasswordResetService();
        self::set($reset, 'tokens', $this->resets);
        self::set($reset, 'hasher', new PasswordHasher());
        self::set($reset, 'users', new class ($this->users, $changeFirst) implements PlatformUserRepositoryInterface {
            public function __construct(private readonly PlatformUserRepositoryInterface $real, private readonly \Closure $changeFirst) {}
            public function findById(string $id): ?PlatformUser { ($this->changeFirst)(); return $this->real->findById($id); }
            public function findByEmail(string $email, ?string $tenantId = null): ?PlatformUser { return $this->real->findByEmail($email, $tenantId); }
            public function findAll(?string $tenantId = null, bool $includeDisabled = false): array { return $this->real->findAll($tenantId, $includeDisabled); }
            public function save(PlatformUser $user): void { $this->real->save($user); }
            public function update(PlatformUser $user): void { $this->real->update($user); }
            public function delete(string $id): void { $this->real->delete($id); }
        });

        self::assertSame(PasswordResetOutcome::InvalidToken, $reset->reset($link, 'a-brand-new-passphrase', $this->now)->outcome);
        self::assertSame(['anna@clinic.test', 'x'], [$this->get(self::ANNA)->getEmail(), $this->get(self::ANNA)->getPasswordHash()]);
    }

    #[Test]
    public function the_owner_is_told_of_the_change_once_it_is_stored_for_good(): void
    {
        $told = $this->mailsTold();
        $this->emails->change($this->get(self::ANNA), 'anna@new.test', null, $this->now);
        self::assertSame(['anna@clients.invalid > anna@new.test'], $told->getArrayCopy());

        // Part of a larger write that is taken back.
        try {
            $this->orm->getTransactionManager()->run(function (): void {
                $this->emails->change($this->get(self::ANNA), 'anna@other.test', null, $this->now);
                throw new \DomainException('the rest was refused');
            });
            self::fail('the larger write failed');
        } catch (\DomainException) {
        }
        self::assertSame('anna@new.test', $this->get(self::ANNA)->getEmail());

        // The same address, and a name: nothing to tell.
        $this->emails->change($this->get(self::ANNA)->withDisplayName('Anna'), 'ANNA@new.test', null, $this->now);
        self::assertCount(1, $told);
    }

    #[Test]
    public function an_account_that_cannot_sign_in_is_not_told_to_sign_in(): void
    {
        $told = $this->mailsTold();
        $this->users->update($this->get(self::BORIS)->withStatus(UserStatus::Disabled));
        $this->emails->change($this->get(self::BORIS), 'boris@new.test', null, $this->now);
        self::assertCount(0, $told);

        // Let in by the write the change is a part of, as the Users app does.
        $this->orm->getTransactionManager()->run(function (): void {
            $stored = $this->emails->change($this->get(self::BORIS), 'boris@newer.test', null, $this->now);
            $this->users->update($stored->withStatus(UserStatus::Active));
        });
        self::assertSame(['boris@new.test > boris@newer.test'], $told->getArrayCopy());
    }

    /** Guesses lock an account for some minutes; whoever makes them must not be able to keep the change quiet. */
    #[Test]
    public function an_account_locked_by_guesses_is_told(): void
    {
        $told = $this->mailsTold();
        $this->users->update($this->get(self::ANNA)->withFailedLogin(1, 3600));
        self::assertFalse($this->get(self::ANNA)->canAuthenticate());

        $this->emails->change($this->get(self::ANNA), 'anna@new.test', null, $this->now);

        self::assertSame(['anna@clients.invalid > anna@new.test'], $told->getArrayCopy());
    }

    #[Test]
    public function a_change_stands_when_its_owner_cannot_be_told(): void
    {
        self::set($this->emails, 'mailer', new class implements EmailChangeMailerInterface {
            public function sendAddressChanged(PlatformUser $before, PlatformUser $now): void { throw new \RuntimeException('no mailer'); }
        });
        $log = (string) tempnam(sys_get_temp_dir(), 'log');
        $before = ini_set('error_log', $log);
        try {
            self::assertSame('anna@new.test', $this->emails->change($this->get(self::ANNA), 'anna@new.test', null, $this->now)->getEmail());
        } finally {
            ini_set('error_log', (string) $before);
            unlink($log);
        }
        self::assertSame('anna@new.test', $this->get(self::ANNA)->getEmail());
    }

    /** @return \ArrayObject<int, string> who was told, as "old > new" */
    private function mailsTold(): \ArrayObject
    {
        /** @var \ArrayObject<int, string> $told */
        $told = new \ArrayObject();
        self::set($this->emails, 'mailer', new class ($told) implements EmailChangeMailerInterface {
            /** @param \ArrayObject<int, string> $told */
            public function __construct(private \ArrayObject $told) {}
            public function sendAddressChanged(PlatformUser $before, PlatformUser $now): void { $this->told->append($before->getEmail() . ' > ' . $now->getEmail()); }
        });

        return $told;
    }

    #[Test]
    public function an_address_that_cannot_be_used_changes_nothing(): void
    {
        $link = $this->resets->issue(self::ANNA, 'clinic', $this->now, $this->now->modify('+1 hour'));
        foreach ([
            'boris@clinic.test' => 'Another account that signs in here already has this email.',
            // An owner signs in on every site: with one address for both, neither would be let in.
            'owner@agency.test' => 'Another account that signs in here already has this email.',
            'not an address' => 'This is not an email address.',
            '' => 'This is not an email address.',
        ] as $email => $why) {
            self::assertSame($why, $this->whyNot($this->get(self::ANNA), $email));
        }
        self::assertNotNull($this->whyNot($this->get(self::OWNER), 'boris@clinic.test'), 'nor may an owner take a site user\'s');
        $this->users->update($this->get(self::BORIS)->withStatus(UserStatus::Pending));
        self::assertStringContainsString('has not confirmed its email', (string) $this->whyNot($this->get(self::BORIS), 'b@clinic.test'));

        self::assertSame('anna@clients.invalid', $this->get(self::ANNA)->getEmail());
        self::assertSame([], $this->journal->of(self::ANNA));
        self::assertNotNull($this->resets->claim($link, $this->now));
    }

    /** Review, platform-user#31: an owner made with a site signs in on every site by role (SiteAccess). */
    #[Test]
    public function an_owner_bound_to_a_site_counts_on_every_site(): void
    {
        $id = '01900000-0000-7000-8000-000000000005';
        $this->users->save(self::user($id, 'old-owner@agency.test', 'agency', UserRole::Owner));
        $taken = 'Another account that signs in here already has this email.';

        self::assertSame($taken, $this->whyNot($this->get($id), 'boris@clinic.test'), 'a user of another site has it');
        self::assertSame($taken, $this->whyNot($this->get(self::BORIS), 'old-owner@agency.test'), 'an owner bound to another site has it');
        self::assertSame($taken, $this->whyNot($this->get(self::BORIS)->withRole(UserRole::Owner), 'anna@clinic.test'), 'made an owner in the same change');
        // Review, platform-user#40: beside one that cannot sign in the owner could, and got no reset link by the address alone.
        foreach ([UserStatus::Disabled, UserStatus::Pending, UserStatus::Active] as $status) {
            $this->orm->getAdapter()->execute("UPDATE platform_user SET status = :s WHERE email = 'boris@clinic.test'", ['s' => $status->value]);
            self::assertSame($status, $this->get(self::BORIS)->getStatus());
            self::assertSame($taken, $this->whyNot($this->get($id), 'boris@clinic.test'), $status->value);
        }
        self::assertNull($this->whyNot($this->get(self::BORIS), 'anna@clinic.test'), 'a user of another site is no obstacle to a site user');
    }

    /** A change of the address writes the account from the stored row: from when its tokens count is among what stays. */
    #[Test]
    public function from_when_the_tokens_count_outlives_a_change_of_the_address(): void
    {
        $this->users->update($this->get(self::BORIS)->withPasswordHash('y', endsTokens: true));
        $from = $this->get(self::BORIS)->getTokensCountFrom();
        self::assertNotNull($from);

        self::assertNull($this->whyNot($this->get(self::BORIS), 'boris.new@clinic.test'));

        self::assertSame('boris.new@clinic.test', $this->get(self::BORIS)->getEmail());
        self::assertEquals($from, $this->get(self::BORIS)->getTokensCountFrom());
    }

    /** Whoever writes it (user:add, a sign-up, the Users app, a project's own code): the store refuses what would lock two accounts out. */
    #[Test]
    public function the_store_keeps_no_two_accounts_that_one_site_takes_for_one_address(): void
    {
        $fifth = '01900000-0000-7000-8000-000000000005';
        $refused = function (\Closure $write): bool {
            $before = $this->orm->getAdapter()->execute('SELECT * FROM platform_user ORDER BY id')->rows;
            try {
                $write();
            } catch (EmailChangeRefusedException $e) {
                self::assertSame(AccountRefusal::EmailTaken, $e->why);
                self::assertSame($before, $this->orm->getAdapter()->execute('SELECT * FROM platform_user ORDER BY id')->rows);

                return true;
            }

            return false;
        };

        self::assertTrue($refused(fn () => $this->users->save(self::user($fifth, 'boris@clinic.test', '', UserRole::Owner))), 'an owner with a site user\'s address');
        self::assertTrue($refused(fn () => $this->users->save(self::user($fifth, 'boris@clinic.test', 'agency', UserRole::Owner))), 'the same, bound to a site');
        self::assertTrue($refused(fn () => $this->users->save(self::user($fifth, 'owner@agency.test', 'shop', UserRole::Member))), 'a site user with an owner\'s address');
        self::assertFalse($refused(fn () => $this->users->save(self::user($fifth, 'boris@clinic.test', 'shop', UserRole::Editor))), 'one person on two sites');
        self::assertTrue($refused(fn () => $this->users->update($this->get($fifth)->withRole(UserRole::Owner)->withDisplayName('B.'))), 'one of the two made an owner');
        self::assertTrue($refused(fn () => $this->users->update($this->get(self::ANNA)->withEmail('owner@agency.test')->withDisplayName('A.'))), 'given an owner\'s address');
        self::assertFalse($refused(fn () => $this->users->update($this->get(self::OTHER)->withRole(UserRole::Owner))), 'an owner whose address nobody else has');
        self::assertSame(UserRole::Owner, $this->get(self::OTHER)->getRole());
    }

    /** Review, platform-user#40: anyone may sign up with anyone's address, and that kept an operator from making its holder an owner. */
    #[Test]
    public function a_sign_up_nobody_confirmed_keeps_no_owner_from_the_address_and_is_refused_when_confirmed(): void
    {
        [$draft, $owner] = ['01900000-0000-7000-8000-000000000005', '01900000-0000-7000-8000-000000000006'];
        $this->users->save(new PlatformUser(id: $draft, email: 'new-owner@agency.test', passwordHash: 'x', tenantId: 'clinic', role: UserRole::Member, status: UserStatus::Pending));

        $this->users->save(self::user($owner, 'new-owner@agency.test', '', UserRole::Owner));
        self::assertSame('Another account that signs in here already has this email.', $this->whyNot($this->get(self::BORIS), 'new-owner@agency.test'), 'on its own site the address is not free');

        $notLetIn = function (UserStatus $stays) use ($draft): void {
            try {
                $this->users->update($this->get($draft)->withStatus(UserStatus::Active));
                self::fail('it was let in');
            } catch (EmailChangeRefusedException $e) {
                self::assertSame(AccountRefusal::EmailTaken, $e->why);
            }
            self::assertSame($stays, $this->get($draft)->getStatus());
        };
        $notLetIn(UserStatus::Pending);
        $this->users->update($this->get($draft)->withStatus(UserStatus::Disabled));
        $notLetIn(UserStatus::Disabled);
        // As the CRUD screen writes the status: the one it had, then the new one.
        $this->users->update($this->get($draft)->withStatus(UserStatus::Active)->withStatus(UserStatus::Disabled));
        self::assertSame(UserStatus::Disabled, $this->get($draft)->getStatus());
    }

    /** Review, platform-user#40: of two that are switched off neither could be let in again, though either alone signs in without a question. */
    #[Test]
    public function one_that_is_switched_off_keeps_nobody_from_the_address_until_it_is_let_in(): void
    {
        $this->orm->getAdapter()->execute("UPDATE platform_user SET email = 'owner@agency.test', status = 'disabled' WHERE email IN ('boris@clinic.test', 'owner@agency.test')");
        self::assertSame([UserStatus::Disabled, 'owner@agency.test'], [$this->get(self::BORIS)->getStatus(), $this->get(self::BORIS)->getEmail()]);

        $this->users->update($this->get(self::BORIS)->withStatus(UserStatus::Active));
        try {
            $this->users->update($this->get(self::OWNER)->withStatus(UserStatus::Active));
            self::fail('the owner was let in beside Boris');
        } catch (EmailChangeRefusedException $e) {
            self::assertSame(AccountRefusal::EmailTaken, $e->why);
        }
        $this->users->update($this->get(self::BORIS)->withStatus(UserStatus::Disabled));
        $this->users->update($this->get(self::OWNER)->withStatus(UserStatus::Active));

        self::assertSame([UserStatus::Disabled, UserStatus::Active], [$this->get(self::BORIS)->getStatus(), $this->get(self::OWNER)->getStatus()]);
    }

    /** Two such accounts made before the store refused them can still be told apart: neither is asked about until it takes an address, becomes an owner or is let in. */
    #[Test]
    public function a_pair_that_is_there_already_can_be_taken_apart(): void
    {
        $this->orm->getAdapter()->execute("UPDATE platform_user SET email = 'owner@agency.test' WHERE email = 'boris@clinic.test'");

        $this->users->update($this->get(self::BORIS)->withDisplayName('Boris')->withStatus(UserStatus::Disabled));
        $this->users->update($this->get(self::OWNER)->withSuccessfulLogin($this->now));
        self::assertSame(['Boris', UserStatus::Disabled], [$this->get(self::BORIS)->getDisplayName(), $this->get(self::BORIS)->getStatus()]);
        self::assertEquals($this->now, $this->get(self::OWNER)->getLastLoginAt());
        $this->emails->change($this->get(self::BORIS), 'boris@clinic.test', null, $this->now);
        $this->users->update($this->get(self::BORIS)->withStatus(UserStatus::Active));

        self::assertSame(['boris@clinic.test', 'owner@agency.test'], [$this->get(self::BORIS)->getEmail(), $this->get(self::OWNER)->getEmail()]);
    }

    /** Review, platform-user#31: an account with no name kept its old address as the name. */
    #[Test]
    public function a_name_that_was_only_the_address_follows_it(): void
    {
        $this->users->update($this->get(self::ANNA)->withDisplayName(''));
        self::assertSame('anna@clients.invalid', $this->get(self::ANNA)->getDisplayName());
        $this->emails->change($this->get(self::ANNA), 'anna@one.test', null, $this->now);
        self::assertSame('anna@one.test', $this->get(self::ANNA)->getDisplayName());

        $this->emails->change($this->get(self::ANNA)->withDisplayName('Anna'), 'anna@two.test', null, $this->now);
        self::assertSame('Anna', $this->get(self::ANNA)->getDisplayName());
        $this->emails->change($this->get(self::ANNA)->withDisplayName(''), 'anna@three.test', null, $this->now);
        self::assertSame('anna@three.test', $this->get(self::ANNA)->getDisplayName());
    }

    /** Two changes at once: the index answers for the address, the row's version for the account. */
    #[Test]
    public function a_change_that_lost_a_race_leaves_no_trace(): void
    {
        $asRead = $this->get(self::ANNA);
        $this->users->update($asRead->withDisplayName('Anna K.'));
        try {
            $this->emails->change($asRead, 'anna@new.test', null, $this->now);
            self::fail('wrote over a newer row');
        } catch (\Throwable $e) {
            self::assertInstanceOf(StaleAggregateException::class, $e);
        }

        // Not stored under another site's name for the question, so only the index knows it is taken.
        $this->orm->getAdapter()->execute("CREATE TRIGGER taken BEFORE UPDATE OF email ON platform_user WHEN NEW.email = 'late@clinic.test'
            BEGIN UPDATE platform_user SET email = 'late@clinic.test' WHERE email = 'boris@clinic.test'; END");
        self::assertSame('Another account that signs in here already has this email.', $this->whyNot($this->get(self::ANNA), 'late@clinic.test'));

        self::assertSame('anna@clients.invalid', $this->get(self::ANNA)->getEmail());
        self::assertSame([], $this->journal->of(self::ANNA));
    }

    #[Test]
    public function an_email_that_cannot_be_recorded_is_not_changed(): void
    {
        $this->orm->getAdapter()->execute('DROP TABLE platform_user_security_event');
        try {
            $this->emails->change($this->get(self::ANNA), 'anna@clinic.test', null, $this->now);
            self::fail('changed without a record');
        } catch (\Throwable $e) {
            self::assertSame('The email change could not be recorded; nothing was changed.', $e->getMessage());
        }
        self::assertSame('anna@clients.invalid', $this->get(self::ANNA)->getEmail());
    }

    #[Test]
    public function only_who_administers_the_account_and_never_for_themselves_or_acting_as_a_user(): void
    {
        $owner = $this->get(self::OWNER);
        $anna = $this->get(self::ANNA);
        $boris = $this->get(self::BORIS);
        $act = new UserAct('a', self::OWNER, self::ANNA, 'clinic', 'why', $this->now, $this->now->modify('+1 hour'));

        self::assertNull(AccountEmail::refusal(new UserPrincipal($owner), $anna));
        self::assertNull(AccountEmail::refusal(new UserPrincipal($anna), $boris));
        self::assertSame('An email is not changed while signed in as a user.', AccountEmail::refusal(new UserPrincipal($anna, $act), $boris));
        self::assertStringStartsWith('Your own email is changed', (string) AccountEmail::refusal(new UserPrincipal($anna), $anna));
        self::assertSame('Only an owner or an admin changes users.', AccountEmail::refusal(new UserPrincipal($boris), $anna));
        self::assertSame('Only an owner or an admin changes users.', AccountEmail::refusal(null, $anna));
        self::assertSame('You do not administer this user.', AccountEmail::refusal(new UserPrincipal($anna), $this->get(self::OTHER)));
        self::assertSame('You do not administer this user.', AccountEmail::refusal(new UserPrincipal($anna), $owner));
        self::assertSame([null, AccountRefusal::NotAdministered], [AccountEmail::whyNot(new UserPrincipal($anna), $boris), AccountEmail::whyNot(new UserPrincipal($anna), $owner)]);
    }

    #[Test]
    public function the_command_changes_it_too(): void
    {
        $command = new UserEmailCommand();
        self::set($command, 'users', $this->users);
        self::set($command, 'emails', $this->emails);
        $run = static function (array $options) use ($command): array {
            $tester = new CommandTester($command);

            return [$tester->execute($options), trim($tester->getDisplay())];
        };

        self::assertSame(Command::FAILURE, $run(['--email' => 'nobody@clinic.test', '--new' => 'x@clinic.test'])[0]);
        self::assertSame(
            [Command::FAILURE, 'Not changed: Another account that signs in here already has this email.'],
            $run(['--email' => 'anna@clients.invalid', '--new' => 'boris@clinic.test']),
        );
        self::assertSame(
            [Command::SUCCESS, 'anna@clients.invalid now signs in as anna@clinic.test. Password-reset links sent before no longer work.'],
            $run(['--email' => 'Anna@clients.invalid', '--new' => 'Anna@clinic.test', '--tenant' => 'clinic']),
        );
        self::assertSame(AccountEmail::BY_CONSOLE, $this->journal->of(self::ANNA)[0]->detail['by'] ?? null);
        self::assertSame([Command::SUCCESS, 'anna@clinic.test already has this email.'], $run(['--email' => 'anna@clinic.test', '--new' => 'anna@clinic.test', '--tenant' => 'clinic']));
    }

    private function whyNot(PlatformUser $user, string $email): ?string
    {
        try {
            $this->emails->change($user, $email, null, $this->now);
        } catch (EmailChangeRefusedException $e) {
            return $e->getMessage();
        }

        return null;
    }

    private function get(string $id): PlatformUser
    {
        return $this->users->findById($id) ?? throw new \LogicException($id);
    }

    private static function user(string $id, string $email, string $site, UserRole $role): PlatformUser
    {
        return new PlatformUser(id: $id, email: $email, passwordHash: 'x', tenantId: $site, role: $role);
    }

    private static function set(object $service, string $property, mixed $value): void
    {
        (new \ReflectionProperty($service, $property))->setValue($service, $value);
    }
}
