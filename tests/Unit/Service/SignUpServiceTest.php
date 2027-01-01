<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Platform\User\Domain\Enum\SecurityEventKind;
use Semitexa\Platform\User\Application\Service\SecurityJournal;
use Semitexa\Core\Event\EventDispatcherInterface;
use Semitexa\Core\Log\LoggerInterface;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\Exception\ConstraintViolationException;
use Semitexa\Orm\Exception\DeadlockException;
use Semitexa\Orm\OrmManager;
use Semitexa\Platform\User\Application\Service\EmailVerificationTokenStore;
use Semitexa\Platform\User\Application\Service\PasswordHasher;
use Semitexa\Platform\User\Application\Service\PendingSignUpReaper;
use Semitexa\Platform\User\Application\Service\SignUpService;
use Semitexa\Platform\User\Domain\Contract\PlatformUserEmailLookupInterface;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;
use Semitexa\Platform\User\Domain\Contract\SignUpMailerInterface;
use Semitexa\Platform\User\Domain\Enum\AccountRefusal;
use Semitexa\Platform\User\Domain\Enum\SignUpOutcome;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Enum\UserStatus;
use Semitexa\Platform\User\Domain\Event\MemberVerified;
use Semitexa\Platform\User\Domain\Exception\EmailChangeRefusedException;
use Semitexa\Platform\User\Domain\Model\PlatformUser;

/**
 * Self sign-up (tk-osbase-self-registration): a pending member, a link that
 * activates only with the password signed up with, one answer for every
 * address, a mail limit per address. On a real token table in SQLite.
 */
final class SignUpServiceTest extends TestCase
{
    private const SITE = 'museum';
    private const PASSWORD = 'correct-horse-battery';
    /** The secret the page gave the browser Anna signs up in. */
    private const string BROWSER = 'a1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f90';

    private OrmManager $orm;
    private EmailVerificationTokenStore $tokens;
    private \DateTimeImmutable $now;
    /** @var list<array{kind: string, email: string, token: string}> */
    private array $mails = [];
    /** @var list<object> */
    private array $events = [];
    /** @var array<string, PlatformUser> */
    private array $rows = [];
    /** Another sign-up of the same address saved first: the unique key refuses this one's row, when set. */
    private bool $duplicate = false;
    /** Another sign-up overtakes this one right after its update, when set. */
    private bool $overtaken = false;
    private ?\Throwable $updateFails = null;

    private bool $updateFailsOnce = false;

    private ?\Throwable $saveFails = null;

    private ?\Throwable $listenerFails = null;
    /** @var list<string> */
    private array $logged = [];

    protected function setUp(): void
    {
        $this->orm = new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true));
        $this->orm->getAdapter()->execute(
            'CREATE TABLE platform_user_email_verification (
                token_hash CHAR(64) PRIMARY KEY, user_id VARCHAR(36) NOT NULL, tenant_id VARCHAR(64) NOT NULL,
                created_at DATETIME NOT NULL, expires_at DATETIME NOT NULL, used_at DATETIME NULL,
                credential_version INT NOT NULL DEFAULT 0
            )',
        );
        $this->tokens = new EmailVerificationTokenStore();
        self::set($this->tokens, 'orm', $this->orm);
        $this->now = new \DateTimeImmutable('2026-12-16 12:00:00', new \DateTimeZone('UTC'));
    }

    protected function tearDown(): void
    {
        $this->orm->shutdown();
        self::assertSame([], $this->logged, 'nothing failed quietly');
    }

    #[Test]
    public function a_new_address_gets_a_pending_member_and_one_link_and_cannot_sign_in_yet(): void
    {
        $result = $this->service()->register(' Anna@Example.test', self::PASSWORD, self::SITE, 'Anna', $this->now);

        self::assertSame(SignUpOutcome::Accepted, $result->outcome);
        $anna = $this->only();
        self::assertSame('anna@example.test', $anna->getEmail());
        self::assertSame(UserStatus::Pending, $anna->getStatus());
        self::assertSame(UserRole::Member, $anna->getRole());
        self::assertSame(self::SITE, $anna->getTenantId());
        self::assertFalse($anna->canAuthenticate($this->now), 'no sign-in before the link');
        self::assertSame(['link'], array_column($this->mails, 'kind'));
        $rows = $this->tokenRows();
        self::assertCount(1, $rows);
        self::assertSame(hash('sha256', $this->mails[0]['token']), $rows[0]['token_hash']);
        // verify:accept-test-change $rows is asserted to hold one row with the token's hash on the two lines above
        self::assertStringNotContainsString($this->mails[0]['token'], (string) json_encode($rows), 'the table holds the hash only');
    }

    /** A link confirmed on another site is no link there, and stays good on its own (review, semitexa-os#58). */
    #[Test]
    public function a_link_confirmed_on_another_site_activates_nothing(): void
    {
        $service = $this->service();
        $service->register('anna@example.test', self::PASSWORD, self::SITE, '', $this->now);
        $token = $this->mails[0]['token'];

        self::assertSame(SignUpOutcome::InvalidLink, $service->verify($token, self::PASSWORD, $this->now, 'another-site')->outcome);
        self::assertSame(UserStatus::Pending, $this->only()->getStatus());
        self::assertSame([], $this->events);
        self::assertSame(SignUpOutcome::Verified, $service->verify($token, self::PASSWORD, $this->now, self::SITE)->outcome);
    }

    #[Test]
    public function the_link_activates_once_with_the_password_and_never_again(): void
    {
        $service = $this->service();
        $service->register('anna@example.test', self::PASSWORD, self::SITE, '', $this->now);
        $token = $this->mails[0]['token'];

        self::assertSame(SignUpOutcome::PasswordMismatch, $service->verify($token, 'not-the-password-at-all', $this->now)->outcome);
        self::assertSame(UserStatus::Pending, $this->only()->getStatus(), 'a wrong password changes nothing');
        self::assertSame(SignUpOutcome::Verified, $service->verify($token, self::PASSWORD, $this->now)->outcome, 'and leaves the link working');
        self::assertSame(UserStatus::Active, $this->only()->getStatus());
        self::assertTrue($this->only()->canAuthenticate($this->now));
        self::assertEquals([new MemberVerified($this->only()->getId(), self::SITE)], $this->events);

        self::assertSame(SignUpOutcome::InvalidLink, $service->verify($token, self::PASSWORD, $this->now)->outcome);
        self::assertCount(1, $this->events, 'verified once');
    }

    #[Test]
    public function a_verified_email_is_in_the_account_s_journal_once(): void
    {
        $journal = new class () extends SecurityJournal {
            /** @var list<SecurityEventKind> */
            public array $kinds = [];
            /** @var list<array<string, scalar|null>> */
            public array $details = [];

            public function record(string $userId, string $tenantId, SecurityEventKind $kind, string $client, \DateTimeImmutable $now, array $detail = [], ?string $once = null): bool
            {
                $this->kinds[] = $kind;
                $this->details[] = $detail;

                return true;
            }
        };
        $service = $this->service();
        self::set($service, 'journal', $journal);
        $service->register('anna@example.test', self::PASSWORD, self::SITE, '', $this->now);
        $token = $this->mails[0]['token'];

        $service->verify($token, 'not-the-password-at-all', $this->now);
        self::assertSame([], $journal->kinds, 'a wrong password verifies nothing');
        $service->verify($token, self::PASSWORD, $this->now);
        $service->verify($token, self::PASSWORD, $this->now);

        self::assertSame([SecurityEventKind::EmailVerified], $journal->kinds);
    }

    #[Test]
    public function an_expired_link_is_refused_and_changes_nothing(): void
    {
        $service = $this->service();
        $service->register('anna@example.test', self::PASSWORD, self::SITE, '', $this->now);

        self::assertSame(SignUpOutcome::InvalidLink, $service->verify($this->mails[0]['token'], self::PASSWORD, $this->now->modify('+25 hours'))->outcome);
        self::assertSame(UserStatus::Pending, $this->only()->getStatus());
        self::assertSame([], $this->events);
    }

    #[Test]
    public function an_address_with_an_account_gets_the_same_answer_a_notice_and_no_second_account(): void
    {
        $service = $this->service();
        $new = $service->register('anna@example.test', self::PASSWORD, self::SITE, '', $this->now);
        $service->verify($this->mails[0]['token'], self::PASSWORD, $this->now);

        $again = $service->register('anna@example.test', 'another-long-password', self::SITE, '', $this->now);

        self::assertEquals($new, $again, 'one answer for a new and a registered address');
        self::assertCount(1, $this->rows);
        self::assertTrue($this->only()->verifyPassword(self::PASSWORD), 'the account keeps its password');
        self::assertSame(['link', 'notice'], array_column($this->mails, 'kind'));
        self::assertSame('', $this->mails[1]['token'], 'a notice carries no link');
    }

    /**
     * A stranger who signs up with Anna's address after her voids her link and
     * gets none: the newest link goes to Anna's inbox and opens only with the
     * stranger's password, which she does not know. She signs up again.
     */
    #[Test]
    public function a_stranger_signing_up_with_someone_s_address_activates_nothing(): void
    {
        $service = $this->service();
        $service->register('anna@example.test', self::PASSWORD, self::SITE, '', $this->now);
        $service->register('anna@example.test', 'the-strangers-password', self::SITE, '', $this->now);
        [$hers, $strangers] = array_column($this->mails, 'token');

        self::assertSame(SignUpOutcome::InvalidLink, $service->verify($hers, self::PASSWORD, $this->now)->outcome, 'her earlier link is void');
        self::assertSame(SignUpOutcome::PasswordMismatch, $service->verify($strangers, self::PASSWORD, $this->now)->outcome);
        self::assertSame(UserStatus::Pending, $this->only()->getStatus());

        $service->register('anna@example.test', self::PASSWORD, self::SITE, '', $this->now);
        self::assertSame(SignUpOutcome::Verified, $service->verify($this->mails[2]['token'], self::PASSWORD, $this->now)->outcome);
        self::assertTrue($this->only()->verifyPassword(self::PASSWORD));
    }

    /** tk-signup-confirm-signs-in: the browser that signed up needs no password, and the page gets the account to sign in. */
    #[Test]
    public function in_the_browser_that_signed_up_the_link_needs_no_password_and_works_once(): void
    {
        $service = $this->service();
        $service->register('anna@example.test', self::PASSWORD, self::SITE, 'Anna', $this->now, self::BROWSER);
        $token = $this->mails[0]['token'];

        self::assertTrue(SignUpService::isOfBrowser($token, self::BROWSER));
        $result = $service->verify($token, '', $this->now, self::SITE, self::BROWSER);

        self::assertSame(SignUpOutcome::Verified, $result->outcome);
        self::assertEquals($this->only(), $result->user, 'the account as it is stored now');
        self::assertSame(UserStatus::Active, $result->user?->getStatus());
        self::assertTrue($result->user->verifyPassword(self::PASSWORD));
        self::assertEquals([new MemberVerified($this->only()->getId(), self::SITE)], $this->events);

        $again = $service->verify($token, '', $this->now, self::SITE, self::BROWSER);
        self::assertSame([SignUpOutcome::InvalidLink, null], [$again->outcome, $again->user]);
        self::assertCount(1, $this->events);
    }

    /**
     * The link alone, as whoever reads the mail or its address bar has it, is never enough; nor is the secret of
     * another browser, nor one that is cut, nor a link that was changed to fit.
     */
    #[Test]
    public function without_that_browser_the_link_asks_for_the_password(): void
    {
        $service = $this->service();
        $service->register('anna@example.test', self::PASSWORD, self::SITE, '', $this->now, self::BROWSER);
        $token = $this->mails[0]['token'];
        $other = str_repeat('b', 64);

        foreach (['none' => '', 'another' => $other, 'cut' => substr(self::BROWSER, 0, -1), 'the link itself' => $token] as $which => $browser) {
            self::assertFalse(SignUpService::isOfBrowser($token, $browser), $which);
            $result = $service->verify($token, '', $this->now, self::SITE, $browser);
            self::assertSame([SignUpOutcome::PasswordMismatch, null], [$result->outcome, $result->user], $which);
        }
        // The mark of the stranger's own browser put on it: the stored hash covers the mark.
        $random = substr($token, 0, 43);
        $forged = $random . substr(hash('sha256', $random . "\n" . $other), 0, 32);
        self::assertTrue(SignUpService::isOfBrowser($forged, $other), 'the mark by itself would fit');
        self::assertSame(SignUpOutcome::InvalidLink, $service->verify($forged, '', $this->now, self::SITE, $other)->outcome);
        self::assertSame(SignUpOutcome::InvalidLink, $service->verify($random, '', $this->now, self::SITE, '')->outcome);
        self::assertSame(UserStatus::Pending, $this->only()->getStatus());
        self::assertSame([], $this->events);

        self::assertSame(SignUpOutcome::PasswordMismatch, $service->verify($token, 'not-the-password-at-all', $this->now, self::SITE, self::BROWSER)->outcome, 'one that is typed is checked there too');
        self::assertSame(SignUpOutcome::Verified, $service->verify($token, self::PASSWORD, $this->now, self::SITE, $other)->outcome, 'and elsewhere the password is enough');
    }

    /**
     * A stranger signs up with Anna's address, before her and after her. The link is in her inbox and she opens it:
     * confirmed, the account would have a password the stranger knows.
     */
    #[Test]
    public function the_owner_of_an_address_does_not_confirm_a_stranger_s_password(): void
    {
        $service = $this->service();
        $stranger = str_repeat('c', 64);
        $service->register('anna@example.test', 'the-strangers-password', self::SITE, 'Mallory', $this->now, $stranger);
        self::assertSame(SignUpOutcome::PasswordMismatch, $service->verify($this->mails[0]['token'], '', $this->now, self::SITE)->outcome, 'she never signed up');

        $service->register('anna@example.test', self::PASSWORD, self::SITE, ' Anna ', $this->now, self::BROWSER);
        self::assertSame('Anna', $this->only()->getDisplayName(), 'the stranger has not named her account');
        $service->register('anna@example.test', 'the-strangers-password', self::SITE, '', $this->now, $stranger);
        foreach ([SignUpOutcome::InvalidLink, SignUpOutcome::InvalidLink, SignUpOutcome::PasswordMismatch] as $mail => $outcome) {
            self::assertSame($outcome, $service->verify($this->mails[$mail]['token'], '', $this->now, self::SITE, self::BROWSER)->outcome, "her browser, mail {$mail}");
        }
        foreach ([0, 1] as $mail) {
            self::assertSame(SignUpOutcome::InvalidLink, $service->verify($this->mails[$mail]['token'], '', $this->now, self::SITE, $stranger)->outcome, 'an earlier link is void');
        }
        self::assertSame(UserStatus::Pending, $this->only()->getStatus());
        self::assertSame([], $this->events);
    }

    #[Test]
    public function a_link_of_that_browser_is_still_bound_to_its_time_and_its_site(): void
    {
        $service = $this->service();
        $service->register('anna@example.test', self::PASSWORD, self::SITE, '', $this->now, self::BROWSER);
        $token = $this->mails[0]['token'];
        $live = fn (?string $site, string $at = '+0 minutes'): array => [
            $service->isLive($token, $site, $this->now->modify($at)),
            $service->verify($token, '', $this->now->modify($at), $site, self::BROWSER)->outcome,
        ];

        self::assertSame([false, SignUpOutcome::InvalidLink], $live('another-site'));
        self::assertSame([false, SignUpOutcome::InvalidLink], $live(self::SITE, '+86400 seconds'));
        self::assertTrue($service->isLive($token, self::SITE, $this->now->modify('+86399 seconds')));
        self::assertTrue($service->isLive($token, self::SITE, $this->now));
        self::assertTrue($service->isLive($token, self::SITE, $this->now), 'asking uses nothing up');
        self::assertSame(SignUpOutcome::Verified, $service->verify($token, '', $this->now, self::SITE, self::BROWSER)->outcome);
        self::assertFalse($service->isLive($token, self::SITE, $this->now));
        self::assertFalse($service->isLive('', self::SITE, $this->now));
    }

    /** As long as the browser keeps the secret, the next person at it is taken for who signed up. */
    #[Test]
    public function a_browser_is_known_for_an_hour_and_never_longer_than_the_link_works(): void
    {
        $service = $this->service();
        self::assertSame(3600, $service->browserSecretSeconds());
        self::set($service, 'ttlSeconds', 600);
        self::assertSame(600, $service->browserSecretSeconds());
    }

    #[Test]
    public function a_secret_that_could_be_guessed_is_refused_and_a_link_sent_again_asks_for_the_password(): void
    {
        $service = $this->service();
        try {
            $service->register('anna@example.test', self::PASSWORD, self::SITE, '', $this->now, str_repeat('a', SignUpService::BROWSER_SECRET_MIN - 1));
            self::fail('a short secret was taken');
        } catch (\InvalidArgumentException) {
            self::assertSame([[], []], [$this->rows, $this->mails]);
        }

        $service->register('anna@example.test', self::PASSWORD, self::SITE, '', $this->now, self::BROWSER);
        $service->resend('anna@example.test', self::SITE, $this->now);
        $token = $this->mails[1]['token'];
        self::assertTrue($service->isLive($token, self::SITE, $this->now));
        self::assertSame(SignUpOutcome::PasswordMismatch, $service->verify($token, '', $this->now, self::SITE, self::BROWSER)->outcome);
    }

    #[Test]
    public function one_address_gets_at_most_three_mails_an_hour_with_the_same_answer(): void
    {
        $service = $this->service();
        $answers = [];
        for ($i = 0; $i < 5; $i++) {
            $answers[] = $service->register('anna@example.test', self::PASSWORD, self::SITE, '', $this->now)->outcome;
        }
        $service->resend('anna@example.test', self::SITE, $this->now);

        self::assertSame(array_fill(0, 5, SignUpOutcome::Accepted), $answers);
        self::assertCount(3, $this->mails);
        $service->resend('anna@example.test', self::SITE, $this->now->modify('+61 minutes'));
        self::assertCount(4, $this->mails, 'a new hour, a new mail');
    }

    #[Test]
    public function a_disabled_account_gets_nothing_and_a_weak_password_or_bad_address_is_said(): void
    {
        $this->rows['u-1'] = new PlatformUser(id: 'u-1', email: 'banned@example.test', passwordHash: 'x', tenantId: self::SITE, role: UserRole::Member, status: UserStatus::Disabled);
        $service = $this->service();

        self::assertSame(SignUpOutcome::Accepted, $service->register('banned@example.test', self::PASSWORD, self::SITE, '', $this->now)->outcome);
        self::assertSame([], $this->mails);
        // Nor when an owner of another site has the address as well.
        $this->rows['o-1'] = new PlatformUser(id: 'o-1', email: 'banned@example.test', passwordHash: 'x', tenantId: 'another', role: UserRole::Owner);
        $service->register('banned@example.test', self::PASSWORD, self::SITE, '', $this->now);
        self::assertSame([], $this->mails);
        unset($this->rows['o-1']);
        self::assertSame(SignUpOutcome::PasswordRejected, $service->register('new@example.test', 'short', self::SITE, '', $this->now)->outcome);
        self::assertSame(SignUpOutcome::InvalidEmail, $service->register('not-an-address', self::PASSWORD, self::SITE, '', $this->now)->outcome);
        self::assertCount(1, $this->rows);
    }

    /** The owner's address has no site of its own; a sign-up on a site with it makes no second row (Fable, platform-user#19). */
    #[Test]
    public function the_owner_s_address_is_an_account_on_every_site(): void
    {
        $this->rows['o-1'] = new PlatformUser(id: 'o-1', email: 'owner@example.test', passwordHash: password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]), tenantId: '', role: UserRole::Owner);
        $service = $this->service();

        self::assertSame(SignUpOutcome::Accepted, $service->register('owner@example.test', 'the-strangers-password', self::SITE, '', $this->now)->outcome);
        self::assertCount(1, $this->rows);
        self::assertSame(['notice'], array_column($this->mails, 'kind'), 'the owner is told, nothing is made');
    }

    /** Review, platform-user#40: beside a site's account it could not be found by its address alone, to be let in again. */
    #[Test]
    public function the_address_of_an_owner_who_is_switched_off_stays_theirs(): void
    {
        $this->rows['o-1'] = new PlatformUser(id: 'o-1', email: 'owner@example.test', passwordHash: 'kept', tenantId: '', role: UserRole::Owner, status: UserStatus::Disabled);
        $before = $this->rows;

        self::assertSame(SignUpOutcome::Accepted, $this->service()->register('owner@example.test', self::PASSWORD, self::SITE, '', $this->now)->outcome);
        self::assertSame([$before, [], []], [$this->rows, $this->mails, $this->logged]);
    }

    /** Review, platform-user#40: nobody confirmed it, so it is no account, and its password is not another site's to replace. */
    #[Test]
    public function a_sign_up_of_no_site_that_nobody_confirmed_keeps_nobody_from_signing_up_on_a_site(): void
    {
        $this->rows['p-1'] = new PlatformUser(id: 'p-1', email: 'anna@example.test', passwordHash: 'kept', tenantId: '', role: UserRole::Member, status: UserStatus::Pending);
        $this->service()->register('anna@example.test', self::PASSWORD, self::SITE, '', $this->now);

        self::assertSame(['link'], array_column($this->mails, 'kind'));
        self::assertSame('kept', $this->rows['p-1']->getPasswordHash());
        self::assertSame(['', self::SITE], array_values(array_map(static fn (PlatformUser $user): string => $user->getTenantId(), $this->rows)));
    }

    /** An owner made of a site's user keeps the site and signs in on every other one too. */
    #[Test]
    public function the_address_of_an_owner_bound_to_another_site_is_an_account_here_too(): void
    {
        $this->rows['o-1'] = new PlatformUser(id: 'o-1', email: 'owner@example.test', passwordHash: 'x', tenantId: 'another', role: UserRole::Owner);
        $this->rows['m-1'] = new PlatformUser(id: 'm-1', email: 'anna@example.test', passwordHash: 'x', tenantId: 'another', role: UserRole::Member);
        $service = $this->service();

        $service->register('owner@example.test', 'the-strangers-password', self::SITE, '', $this->now);
        self::assertSame(['notice'], array_column($this->mails, 'kind'));
        self::assertCount(2, $this->rows);

        $service->register('anna@example.test', self::PASSWORD, self::SITE, '', $this->now);
        self::assertSame(['notice', 'link'], array_column($this->mails, 'kind'), 'a member of another site may be one here');
        self::assertCount(3, $this->rows);
    }

    /** Review, platform-user#40: the owner was given the address after a sign-up here, and a new link to that one would be refused. */
    #[Test]
    public function a_sign_up_that_waits_gets_no_new_link_once_an_owner_has_the_address(): void
    {
        $service = $this->service();
        $service->register('anna@example.test', self::PASSWORD, self::SITE, '', $this->now);
        $waiting = $this->rows;
        $this->rows['o-1'] = new PlatformUser(id: 'o-1', email: 'anna@example.test', passwordHash: 'x', tenantId: 'another', role: UserRole::Owner);

        $service->register('anna@example.test', 'another-long-password', self::SITE, '', $this->now);

        self::assertSame(['link', 'notice'], array_column($this->mails, 'kind'));
        self::assertEquals($waiting, array_diff_key($this->rows, ['o-1' => true]), 'what waits is left as it was');

        unset($this->rows['o-1']);
        $service->register('anna@example.test', 'another-long-password', self::SITE, '', $this->now);
        self::assertSame(['link', 'notice', 'link'], array_column($this->mails, 'kind'), 'with nobody in the way the latest sign-up wins');
        self::assertCount(1, $this->rows);
    }

    /** An owner given the address while the sign-up was on its way: no account, and nothing in the log. */
    #[Test]
    public function a_sign_up_that_loses_the_address_to_an_owner_backs_out_quietly(): void
    {
        $this->saveFails = new EmailChangeRefusedException(AccountRefusal::EmailTaken);

        self::assertSame(SignUpOutcome::Accepted, $this->service()->register('anna@example.test', self::PASSWORD, self::SITE, '', $this->now)->outcome);
        self::assertSame([[], [], []], [$this->rows, $this->mails, $this->logged]);
    }

    /** Over the limit the draft and the last link stay: replacing it unmailed voided the link (CodeRabbit, platform-user#19). */
    #[Test]
    public function a_sign_up_over_the_mail_limit_keeps_the_last_link_working(): void
    {
        $service = $this->service();
        foreach (['first-long-password', 'second-long-password', 'third-long-password', 'fourth-long-password'] as $password) {
            $service->register('anna@example.test', $password, self::SITE, '', $this->now);
        }

        self::assertCount(3, $this->mails);
        self::assertSame(SignUpOutcome::Verified, $service->verify($this->mails[2]['token'], 'third-long-password', $this->now)->outcome);
    }

    /** Clearing old sign-ups failing does not stop this one (CodeRabbit, platform-user#19). */
    #[Test]
    public function a_failing_cleanup_does_not_stop_the_sign_up(): void
    {
        $service = $this->service(reaper: new class () extends PendingSignUpReaper {
            public function reap(\DateTimeImmutable $now): int
            {
                throw new \RuntimeException('a UserDeleted listener failed');
            }
        });

        $service->register('anna@example.test', self::PASSWORD, self::SITE, '', $this->now);

        self::assertSame(UserStatus::Pending, $this->only()->getStatus());
        self::assertSame(['link'], array_column($this->mails, 'kind'));
        self::assertSame(['Old sign-ups were not cleared.'], $this->logged);
        $this->logged = [];
    }

    /** The claim is rolled back with a failed activation, so the link can be tried again (CodeRabbit, platform-user#19). */
    #[Test]
    public function a_verification_that_fails_part_way_leaves_the_link_usable(): void
    {
        $service = $this->service();
        $service->register('anna@example.test', self::PASSWORD, self::SITE, '', $this->now);
        $token = $this->mails[0]['token'];
        $this->updateFails = new \RuntimeException('the database went away');

        try {
            $service->verify($token, self::PASSWORD, $this->now);
            self::fail('the failure reaches the caller');
        } catch (\RuntimeException $e) {
            self::assertSame('the database went away', $e->getMessage());
        }
        self::assertNotNull($this->tokens->peek($token, $this->now), 'the link is not used up');
        self::assertSame([], $this->events);

        $this->updateFails = null;
        self::assertSame(SignUpOutcome::Verified, $service->verify($token, self::PASSWORD, $this->now)->outcome);
    }

    /** Review, platform-user#40: an owner may be given the address meanwhile, and confirmed beside it neither could sign in here. */
    #[Test]
    public function a_link_confirmed_after_an_owner_took_the_address_activates_nothing(): void
    {
        $service = $this->service();
        $service->register('anna@example.test', self::PASSWORD, self::SITE, '', $this->now);
        $this->updateFails = new EmailChangeRefusedException(AccountRefusal::EmailTaken);

        self::assertSame(SignUpOutcome::InvalidLink, $service->verify($this->mails[0]['token'], self::PASSWORD, $this->now)->outcome);
        self::assertSame([], $this->events);

        // A store of the application's own may not ask: the confirmation asks before it.
        $this->updateFails = null;
        $this->rows['o-1'] = new PlatformUser(id: 'o-1', email: 'anna@example.test', passwordHash: 'x', tenantId: 'another', role: UserRole::Owner);
        self::assertSame(SignUpOutcome::InvalidLink, $service->verify($this->mails[0]['token'], self::PASSWORD, $this->now)->outcome);
        self::assertSame([], $this->events);
        unset($this->rows['o-1']);
        self::assertSame(SignUpOutcome::Verified, $service->verify($this->mails[0]['token'], self::PASSWORD, $this->now)->outcome, 'the link was not used up');
    }

    /** Review, platform-user#40: two sign-ups of one address confirmed at once wait for each other, and the database ends one. */
    #[Test]
    public function a_confirmation_the_database_ended_for_another_is_run_again(): void
    {
        $service = $this->service();
        $service->register('anna@example.test', self::PASSWORD, self::SITE, '', $this->now);
        $this->updateFails = new DeadlockException('ended for another');
        $this->updateFailsOnce = true;

        self::assertSame(SignUpOutcome::Verified, $service->verify($this->mails[0]['token'], self::PASSWORD, $this->now)->outcome);
        self::assertCount(1, $this->events);
    }

    /** Review, platform-user#40: the refusal of a listener is about an account of its own, not about the link. */
    #[Test]
    public function a_refusal_a_listener_met_is_not_taken_for_a_bad_link(): void
    {
        $service = $this->service();
        $service->register('anna@example.test', self::PASSWORD, self::SITE, '', $this->now);
        $this->listenerFails = new EmailChangeRefusedException(AccountRefusal::EmailTaken);

        $this->expectExceptionObject($this->listenerFails);
        $service->verify($this->mails[0]['token'], self::PASSWORD, $this->now);
    }

    /** Review, platform-user#40: what a listener did outside the database is not taken back, so it is told once. */
    #[Test]
    public function a_confirmation_the_database_ended_after_the_listeners_ran_is_not_run_again(): void
    {
        $service = $this->service();
        $service->register('anna@example.test', self::PASSWORD, self::SITE, '', $this->now);
        $this->listenerFails = new DeadlockException('ended in a listener');

        try {
            $service->verify($this->mails[0]['token'], self::PASSWORD, $this->now);
            self::fail('the confirmation was not refused');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('after MemberVerified was dispatched', $e->getMessage());
        }
        self::assertCount(1, $this->events);

        $this->listenerFails = null;
        $this->rows = array_map(static fn (PlatformUser $user): PlatformUser => $user->withStatus(UserStatus::Pending), $this->rows);
        self::assertSame(SignUpOutcome::Verified, $service->verify($this->mails[0]['token'], self::PASSWORD, $this->now)->outcome, 'the link was not used up');
    }

    /** A second sign-up of one address refused by the unique key makes nothing and logs nothing: the first mails its link. */
    #[Test]
    public function a_sign_up_that_loses_the_race_for_an_address_backs_out_quietly(): void
    {
        $this->duplicate = true;

        self::assertSame(SignUpOutcome::Accepted, $this->service()->register('anna@example.test', self::PASSWORD, self::SITE, '', $this->now)->outcome);
        self::assertSame([], $this->rows);
        self::assertSame([], $this->mails);
    }

    /** A sign-up overtaken after its update mails no link for a draft it no longer owns (CodeRabbit, platform-user#19). */
    #[Test]
    public function an_overtaken_sign_up_mails_no_dead_link(): void
    {
        $service = $this->service();
        $service->register('anna@example.test', self::PASSWORD, self::SITE, '', $this->now);
        $this->overtaken = true;

        $service->register('anna@example.test', 'second-long-password', self::SITE, '', $this->now);

        self::assertCount(1, $this->mails, 'no link for the overtaken draft');
    }

    /** A replacing sign-up voids only older drafts' links; the time is compared in UTC (CodeRabbit, platform-user#19). */
    #[Test]
    public function links_are_revoked_by_draft_and_timed_in_utc(): void
    {
        $expires = $this->now->modify('+1 hour');
        $old = $this->tokens->issue('u-1', self::SITE, $this->now, $expires, 1);
        $new = $this->tokens->issue('u-1', self::SITE, $this->now, $expires, 2);

        self::assertSame(1, $this->tokens->revokeOlderThan('u-1', 2, $this->now));
        self::assertNull($this->tokens->peek($old, $this->now));
        $sameInstantElsewhere = $this->now->setTimezone(new \DateTimeZone('+02:00'));
        self::assertNotNull($this->tokens->peek($new, $sameInstantElsewhere), 'the same instant in another offset is still before expiry');
    }

    #[Test]
    public function without_a_mailer_sign_up_is_unavailable_and_refused(): void
    {
        $service = $this->service(configured: false);

        self::assertFalse($service->isAvailable());
        $this->expectException(\LogicException::class);
        $service->register('anna@example.test', self::PASSWORD, self::SITE, '', $this->now);
    }

    private function only(): PlatformUser
    {
        self::assertCount(1, $this->rows);

        return array_values($this->rows)[0];
    }

    /** @return list<array<string, mixed>> */
    private function tokenRows(): array
    {
        return array_values($this->orm->getAdapter()->execute('SELECT * FROM platform_user_email_verification')->rows);
    }

    private function service(bool $configured = true, ?PendingSignUpReaper $reaper = null): SignUpService
    {
        $service = new SignUpService();
        $hasher = new PasswordHasher();
        // The cheapest Argon2 cost: the test is about the links, not the hash.
        self::set($hasher, 'memoryKb', 8);
        self::set($hasher, 'timeCost', 1);
        self::set($service, 'users', $this->users());
        self::set($service, 'hasher', $hasher);
        self::set($service, 'tokens', $this->tokens);
        self::set($service, 'orm', $this->orm);
        self::set($service, 'mailer', $this->mailer($configured));
        self::set($service, 'reaper', $reaper ?? new class () extends PendingSignUpReaper {
            public function reap(\DateTimeImmutable $now): int
            {
                return 0;
            }
        });
        self::set($service, 'events', new class ($this->events, $this->listenerFails) implements EventDispatcherInterface {
            /** @param list<object> $events */
            public function __construct(public array &$events, private ?\Throwable &$fails) {}

            /** @param array<string, mixed> $payload */
            public function create(string $eventClass, array $payload): object
            {
                throw new \LogicException('not used');
            }

            public function dispatch(object $event): void
            {
                $this->events[] = $event;
                if ($this->fails !== null) {
                    throw $this->fails;
                }
            }

            public function addPostDispatchHook(callable $hook): void {}
        });
        self::set($service, 'logger', new class ($this->logged) implements LoggerInterface {
            /** @param list<string> $logged */
            public function __construct(public array &$logged) {}

            public function error(string $message, array $context = []): void
            {
                $this->logged[] = $message;
            }

            public function critical(string $message, array $context = []): void {}

            public function warning(string $message, array $context = []): void {}

            public function info(string $message, array $context = []): void {}

            public function notice(string $message, array $context = []): void {}

            public function debug(string $message, array $context = []): void {}
        });
        self::set($service, 'ttlSeconds', 86400);
        self::set($service, 'maxMails', 3);
        self::set($service, 'windowSeconds', 3600);

        return $service;
    }

    private function mailer(bool $configured): SignUpMailerInterface
    {
        return new class ($this->mails, $configured) implements SignUpMailerInterface {
            /** @param list<array{kind: string, email: string, token: string}> $mails */
            public function __construct(public array &$mails, private bool $configured) {}

            public function isConfigured(): bool
            {
                return $this->configured;
            }

            public function sendVerificationLink(PlatformUser $user, string $token, \DateTimeImmutable $expiresAt): void
            {
                $this->mails[] = ['kind' => 'link', 'email' => $user->getEmail(), 'token' => $token];
            }

            public function sendAlreadyRegistered(PlatformUser $user): void
            {
                $this->mails[] = ['kind' => 'notice', 'email' => $user->getEmail(), 'token' => ''];
            }
        };
    }

    private function users(): PlatformUserRepositoryInterface
    {
        return new class ($this->rows, $this->duplicate, $this->overtaken, $this->updateFails, $this->saveFails, $this->updateFailsOnce) implements PlatformUserRepositoryInterface, PlatformUserEmailLookupInterface {
            /** @param array<string, PlatformUser> $rows */
            public function __construct(private array &$rows, private bool &$duplicate, private bool &$overtaken, private ?\Throwable &$updateFails, private ?\Throwable &$saveFails, private bool &$updateFailsOnce) {}

            public function findAllByEmail(string $email): array
            {
                return array_values(array_filter($this->rows, static fn (PlatformUser $u): bool => $u->getEmail() === $email));
            }

            public function findById(string $id): ?PlatformUser
            {
                return $this->rows[$id] ?? null;
            }

            public function findByEmail(string $email, ?string $tenantId = null): ?PlatformUser
            {
                $found = array_values(array_filter(
                    $this->rows,
                    static fn (PlatformUser $u): bool => $u->getEmail() === $email && ($tenantId === null || $u->getTenantId() === $tenantId),
                ));

                return count($found) === 1 ? $found[0] : null;
            }

            public function findAll(?string $tenantId = null, bool $includeDisabled = false): array
            {
                return array_values($this->rows);
            }

            public function save(PlatformUser $user): void
            {
                if ($this->saveFails !== null) {
                    throw $this->saveFails;
                }
                if ($this->duplicate) {
                    throw new ConstraintViolationException('Duplicate entry for key uniq_platform_user_tenant_email', '23000', 1062);
                }
                $this->rows[$user->getId()] = $user;
            }

            public function update(PlatformUser $user): void
            {
                if ($this->updateFails !== null) {
                    $fails = $this->updateFails;
                    $this->updateFails = $this->updateFailsOnce ? null : $fails;
                    throw $fails;
                }
                $this->rows[$user->getId()] = $this->overtaken ? $user->withPasswordHash('the-overtaking-draft') : $user;
                $this->overtaken = false;
            }

            public function delete(string $id): void
            {
                unset($this->rows[$id]);
            }
        };
    }

    private static function set(object $target, string $property, mixed $value): void
    {
        (new \ReflectionProperty($target, $property))->setValue($target, $value);
    }
}
