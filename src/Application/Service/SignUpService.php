<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Application\Service;

use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\Config;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Event\EventDispatcherInterface;
use Semitexa\Core\Log\LoggerInterface;
use Semitexa\Orm\Application\Service\Uuid7;
use Semitexa\Orm\Exception\ConstraintViolationException;
use Semitexa\Orm\Exception\StaleAggregateException;
use Semitexa\Orm\OrmManager;
use Semitexa\Platform\User\Application\Db\MySQL\Repository\PlatformUserRepository;
use Semitexa\Platform\User\Domain\Contract\PlatformUserEmailLookupInterface;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;
use Semitexa\Platform\User\Domain\Contract\SignUpMailerInterface;
use Semitexa\Platform\User\Domain\Enum\SignUpOutcome;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Enum\UserStatus;
use Semitexa\Platform\User\Domain\Enum\SecurityEventKind;
use Semitexa\Platform\User\Domain\Event\MemberVerified;
use Semitexa\Platform\User\Domain\Exception\EmailChangeRefusedException;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Semitexa\Platform\User\Domain\Model\SignUpResult;

/**
 * A person makes their own member account on a site: register(), then the
 * mailed link (verify()). Whether a site lets strangers in at all is the
 * site's setting, asked before this is called.
 *
 * The password typed in the form is a draft: the link activates the account
 * only for whoever typed it. They show it with that password typed again, or
 * with the secret their browser was given when it signed up ($browser), which
 * the link is bound to. A stranger who signs up with someone's address, before
 * or after them, holds no link, and the owner of the address, who opens it, has
 * neither the stranger's password nor their browser, so nothing activates for
 * either: the owner signs up again, which replaces the draft and voids every
 * earlier link (Fable, tk-osbase-self-registration). Were the link enough by
 * itself, the stranger would know the password of an account its owner confirmed.
 *
 * register() answers the same for a new address, a pending one, one that has
 * an account and one over its mail limit, and hashes the password on every
 * path so the time does not tell either; the mail is queued. An address that
 * has an account gets a notice without a link.
 *
 * Pending accounts never confirmed are deleted after a week
 * ({@see PendingSignUpReaper}, on the next sign-up), which frees the address.
 */
#[AsService]
final class SignUpService
{
    /** The fewest characters a browser's secret may have: 128 bits of randomness in hex. */
    public const int BROWSER_SECRET_MIN = 32;

    #[InjectAsReadonly]
    protected PlatformUserRepositoryInterface $users;

    #[InjectAsReadonly]
    protected PasswordHasher $hasher;

    #[InjectAsReadonly]
    protected EmailVerificationTokenStore $tokens;

    #[InjectAsReadonly]
    protected SignUpMailerInterface $mailer;

    #[InjectAsReadonly]
    protected EventDispatcherInterface $events;

    #[InjectAsReadonly]
    protected PendingSignUpReaper $reaper;

    #[InjectAsReadonly]
    protected OrmManager $orm;

    #[InjectAsReadonly]
    protected LoggerInterface $logger;

    /** Unset where the service is built by hand (tests): nothing is journaled then. */
    #[InjectAsReadonly]
    protected SecurityJournal $journal;

    /** How long a confirmation link works, in seconds. */
    #[Config(env: 'PLATFORM_USER_VERIFY_TTL_SECONDS', default: 86400)]
    protected int $ttlSeconds;

    /** Mails one address may be sent within the window below, links and notices together. */
    #[Config(env: 'PLATFORM_USER_SIGN_UP_MAX_MAILS', default: 3)]
    protected int $maxMails;

    /** The mail-limit window, in seconds. */
    #[Config(env: 'PLATFORM_USER_SIGN_UP_WINDOW_SECONDS', default: 3600)]
    protected int $windowSeconds;

    /** Whether sign-up can work here at all: without a mailer no link reaches anyone. */
    public function isAvailable(): bool
    {
        return $this->mailer->isConfigured();
    }

    /**
     * For how long the page has the browser keep its secret, in seconds, which the mail says as well: the time
     * to read a mail. For as long as it is kept, whoever sits down at that browser next is taken for who signed
     * up in it, and that may have been a stranger with this person's address.
     */
    public function browserSecretSeconds(): int
    {
        return min(3600, $this->linkLifetimeSeconds());
    }

    /** How long a confirmation link works, in seconds. */
    private function linkLifetimeSeconds(): int
    {
        return max(60, $this->ttlSeconds ?? 86400);
    }

    /**
     * $browser is a new random secret the caller has just given the browser that
     * signs up, in a cookie no script reads, for browserSecretSeconds() and whatever
     * this answers: the link then opens there without the password. Left out, the
     * link always asks for it, and so it should be unless the browser itself says
     * that the form was sent from the page's own host.
     */
    public function register(
        string $email,
        #[\SensitiveParameter] string $password,
        string $tenantId,
        string $displayName = '',
        ?\DateTimeImmutable $now = null,
        #[\SensitiveParameter] string $browser = '',
    ): SignUpResult {
        if ($browser !== '' && strlen($browser) < self::BROWSER_SECRET_MIN) {
            throw new \InvalidArgumentException('The secret of the browser that signs up is too short to be one.');
        }
        $email = PlatformUserRepository::normalizeEmail($email);
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return SignUpResult::of(SignUpOutcome::InvalidEmail);
        }
        try {
            $this->hasher->assertAcceptable($password);
        } catch (\InvalidArgumentException $e) {
            return SignUpResult::passwordRejected($e->getMessage());
        }
        if (!$this->isAvailable()) {
            throw new \LogicException('Sign-up has no mailer: no confirmation link can be sent.');
        }

        $now ??= new \DateTimeImmutable();
        // Hashed on every path: a known address must not answer faster.
        $hash = $this->hasher->hash($password);

        // What follows only ever mails the address's owner, so a failure here
        // must not reach the caller: logged, without the token.
        // Clearing old sign-ups is housekeeping: its failure (a UserDeleted
        // listener that throws) must not stop this one.
        try {
            $this->reaper->reap($now);
        } catch (\Throwable $e) {
            $this->logger->error('Old sign-ups were not cleared.', ['error' => $e::class . ': ' . $e->getMessage()]);
        }
        try {
            $existing = $this->users->findByEmail($email, $tenantId);
            if ($existing === null && $tenantId !== '') {
                // An address that is the site's owner's (no site of its own) is an
                // account here too: no pending row beside it (Fable, platform-user#19).
                // Switched off as well: beside a member it could be found by its address
                // alone no more, which is how it is let in again and gets a reset link.
                // Only a sign-up nobody has confirmed is no account yet.
                $everywhere = $this->users->findByEmail($email, '');
                $existing = $everywhere?->getStatus() === UserStatus::Pending ? null : $everywhere;
            }
            $new = new PlatformUser(
                id: Uuid7::generate(),
                email: $email,
                passwordHash: $hash,
                displayName: trim($displayName),
                tenantId: $tenantId,
                role: UserRole::Member,
                status: UserStatus::Pending,
                createdAt: $now,
            );
            // An owner bound to another site has an account here too, also when it was given the address
            // after a sign-up that waits here: a new link to that one would be refused. Only with the
            // lookup: without it every account there is would be read, for anyone who signs up.
            if (($existing === null || $existing->getStatus() === UserStatus::Pending) && $this->users instanceof PlatformUserEmailLookupInterface) {
                $existing = AccountEmail::holder($this->users, $existing ?? $new) ?? $existing;
            }
            match ($existing?->getStatus()) {
                null => $this->createPending($new, $now, $browser),
                UserStatus::Pending => $this->replaceDraft($existing, $new, $now, $browser),
                UserStatus::Active => $this->notifyRegistered($existing, $now),
                UserStatus::Disabled => null,
            };
        } catch (\Throwable $e) {
            $this->logger->error('A sign-up was not completed.', ['error' => $e::class . ': ' . $e->getMessage()]);
        }

        return SignUpResult::of(SignUpOutcome::Accepted);
    }

    /**
     * A new link for a pending account, the draft kept; the same answer for any address. It always asks for the
     * password: whoever asks for a link need not be who typed the draft.
     */
    public function resend(string $email, string $tenantId, ?\DateTimeImmutable $now = null): SignUpResult
    {
        $now ??= new \DateTimeImmutable();
        try {
            $user = $this->users->findByEmail(PlatformUserRepository::normalizeEmail($email), $tenantId);
            if ($user !== null && $user->getStatus() === UserStatus::Pending) {
                $this->sendLink($user, $now);
            }
        } catch (\Throwable $e) {
            $this->logger->error('A sign-up link was not resent.', ['error' => $e::class . ': ' . $e->getMessage()]);
        }

        return SignUpResult::of(SignUpOutcome::Accepted);
    }

    /** Whether the link can still confirm an account of this site; it is not used up. */
    public function isLive(#[\SensitiveParameter] string $token, ?string $site = null, ?\DateTimeImmutable $now = null): bool
    {
        return $this->waiting($token, $now ?? new \DateTimeImmutable(), $site) !== null;
    }

    /** Whether the link was mailed to who signed up in the browser that shows this secret: verify() needs no password then. */
    public static function isOfBrowser(#[\SensitiveParameter] string $token, #[\SensitiveParameter] string $browser): bool
    {
        return strlen($browser) >= self::BROWSER_SECRET_MIN && EmailVerificationTokenStore::isFor($token, $browser);
    }

    /**
     * The link, with the password signed up with or from the browser that signed
     * up ($browser, the secret it was given then): the account becomes active and
     * comes with the answer. A password that was typed is checked in that browser
     * too. A wrong password, or none where it is needed, leaves the link working;
     * anything else about the link is one answer.
     *
     * $site is the site confirming it, when the caller knows: a link of an
     * account of another site is no link here. Without it, a site that
     * received the confirmation page after another one closed could activate
     * that site's pending member (review, semitexa-os#58).
     */
    public function verify(
        #[\SensitiveParameter] string $token,
        #[\SensitiveParameter] string $password,
        ?\DateTimeImmutable $now = null,
        ?string $site = null,
        #[\SensitiveParameter] string $browser = '',
    ): SignUpResult {
        $now ??= new \DateTimeImmutable();
        $user = $this->waiting($token, $now, $site);
        if ($user === null) {
            return SignUpResult::of(SignUpOutcome::InvalidLink);
        }
        if (!($password === '' ? self::isOfBrowser($token, $browser) : $user->verifyPassword($password))) {
            return SignUpResult::of(SignUpOutcome::PasswordMismatch);
        }
        $active = $user->withStatus(UserStatus::Active);
        // An owner was given the address since the sign-up: beside it neither could sign in here.
        if (AccountEmail::holder($this->users, $active) !== null) {
            return SignUpResult::of(SignUpOutcome::InvalidLink);
        }
        // One transaction: the link used up, the account active, its other
        // links void and MemberVerified's synchronous listeners run, or none
        // of it, so a failure part-way leaves the link to try again. The claim
        // is one UPDATE: of two requests racing on the link one wins. Run again
        // when the database ends it for another account of the address stored
        // at once; never after the listeners ran, who are told once: what one
        // of them did outside the database is not taken back.
        $told = false;
        try {
            $verified = $this->orm->getTransactionManager()->runWithRetry(function () use ($token, $user, $active, $now, &$told): bool {
                if ($told) {
                    throw new \RuntimeException('The database ended a confirmation after MemberVerified was dispatched: nothing of it was stored, and the link can be used again.');
                }
                if ($this->tokens->claim($token, $now) === null) {
                    return false;
                }
                try {
                    $this->users->update($active);
                } catch (EmailChangeRefusedException $e) {
                    // An owner was given the address in between. Said as a stale write, here, since
                    // a listener below may meet such a refusal of its own: that one is not the link's.
                    throw new StaleAggregateException('An owner was given the address of this sign-up.', previous: $e);
                }
                $this->tokens->revokeAll($user->getId(), $now);
                $told = true;
                $this->events->dispatch(new MemberVerified($user->getId(), $user->getTenantId()));

                return true;
            });
        } catch (StaleAggregateException) {
            // A later sign-up replaced the draft, or the account was reaped,
            // between the read and the write: the older write is refused. Or an
            // owner was given the address in between.
            return SignUpResult::of(SignUpOutcome::InvalidLink);
        }

        if ($verified === true && isset($this->journal)) {
            // After the transaction: a journal that cannot be written changes nothing of it.
            $this->journal->record($user->getId(), $user->getTenantId(), SecurityEventKind::EmailVerified, '', $now);
        }

        return $verified === true ? SignUpResult::verified($this->stored($user->getId())) : SignUpResult::of(SignUpOutcome::InvalidLink);
    }

    /** The pending account a live link confirms, with the draft it was mailed for; null for any other link. */
    private function waiting(#[\SensitiveParameter] string $token, \DateTimeImmutable $now, ?string $site): ?PlatformUser
    {
        $live = $this->tokens->peek($token, $now);
        $user = $live === null ? null : $this->users->findById($live['user_id']);

        return $live === null || $user === null || $user->getStatus() !== UserStatus::Pending
            || $live['credential_version'] !== $user->getCredentialVersion()
            || ($site !== null && $user->getTenantId() !== $site) ? null : $user;
    }

    /** The account as it is after the listeners of MemberVerified; the confirmation stands if it cannot be read. */
    private function stored(string $userId): ?PlatformUser
    {
        try {
            return $this->users->findById($userId);
        } catch (\Throwable $e) {
            $this->logger->error('A confirmed account was not read back.', ['error' => $e::class . ': ' . $e->getMessage()]);

            return null;
        }
    }

    private function createPending(PlatformUser $user, \DateTimeImmutable $now, #[\SensitiveParameter] string $browser): void
    {
        try {
            $this->users->save($user);
        } catch (ConstraintViolationException|EmailChangeRefusedException) {
            // uniq_platform_user_tenant_email: another sign-up of this address
            // on this site saved first and mails its own link. Or an owner was
            // given the address meanwhile.
            return;
        }
        $this->sendLink($user, $now, $browser);
    }

    /**
     * The latest sign-up of a pending address wins: its name, its password, its
     * link; earlier links are void. Over the mail limit nothing changes: replacing
     * the draft without mailing a link would void the last one sent.
     */
    private function replaceDraft(PlatformUser $pending, PlatformUser $new, \DateTimeImmutable $now, #[\SensitiveParameter] string $browser): void
    {
        if ($this->overMailLimit($pending, $now)) {
            return;
        }
        $user = $pending->withDisplayName($new->getDisplayName())->withPasswordHash($new->getPasswordHash());
        $this->users->update($user);
        $this->tokens->revokeOlderThan($user->getId(), $user->getCredentialVersion(), $now);
        // A sign-up that overtook this one since the update owns the draft
        // now: a link for this one could never confirm it, and would spend
        // the address's mail limit (CodeRabbit, platform-user#19).
        if ($this->users->findById($user->getId())?->getCredentialVersion() !== $user->getCredentialVersion()) {
            return;
        }
        $this->sendLink($user, $now, $browser);
    }

    private function notifyRegistered(PlatformUser $user, \DateTimeImmutable $now): void
    {
        if ($this->overMailLimit($user, $now)) {
            return;
        }
        $this->tokens->recordNotice($user->getId(), $user->getTenantId(), $now);
        $this->mailer->sendAlreadyRegistered($user);
    }

    private function sendLink(PlatformUser $user, \DateTimeImmutable $now, #[\SensitiveParameter] string $browser = ''): void
    {
        if ($this->overMailLimit($user, $now)) {
            return;
        }
        $expiresAt = $now->modify('+' . $this->linkLifetimeSeconds() . ' seconds');
        $token = $this->tokens->issue($user->getId(), $user->getTenantId(), $now, $expiresAt, $user->getCredentialVersion(), $browser);
        $this->mailer->sendVerificationLink($user, $token, $expiresAt);
    }

    /** Count, then send: the limit bounds mail to one inbox, it is not a lock. */
    private function overMailLimit(PlatformUser $user, \DateTimeImmutable $now): bool
    {
        $since = $now->modify('-' . max(1, $this->windowSeconds ?? 3600) . ' seconds');
        $this->tokens->purgeExpiredBefore($since);

        return $this->tokens->countIssuedSince($user->getId(), $since) >= max(1, $this->maxMails ?? 3);
    }
}
