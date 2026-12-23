<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Application\Service;

use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\Config;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Auth\Event\UserPasswordReset;
use Semitexa\Core\Event\EventDispatcherInterface;
use Semitexa\Core\Log\FallbackErrorLogger;
use Semitexa\Core\Log\LoggerInterface;
use Semitexa\Orm\Exception\StaleAggregateException;
use Semitexa\Platform\User\Application\Db\MySQL\Repository\PlatformUserRepository;
use Semitexa\Platform\User\Domain\Contract\PasswordResetMailerInterface;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;
use Semitexa\Platform\User\Domain\Enum\SecurityEventKind;
use Semitexa\Platform\User\Domain\Model\PasswordResetResult;
use Semitexa\Platform\User\Domain\Model\PlatformUser;

/**
 * "Forgot password" behind the platform.forgot-password and
 * platform.reset-password components: a single-use link that expires, sent by
 * the PasswordResetMailerInterface bound (MailPasswordResetMailer by default).
 *
 * request() answers nothing: an unknown address, a disabled account and an
 * account over its request limit look exactly like a sent link, or the form
 * becomes a way to find out which addresses have accounts. reset() checks the
 * new password before it uses the link up, so a refused password leaves the
 * link working for the next try.
 */
#[AsService]
final class PasswordResetService
{
    #[InjectAsReadonly]
    protected PlatformUserRepositoryInterface $users;

    #[InjectAsReadonly]
    protected PasswordHasher $hasher;

    #[InjectAsReadonly]
    protected PasswordResetTokenStore $tokens;

    #[InjectAsReadonly]
    protected PasswordResetMailerInterface $mailer;

    #[InjectAsReadonly]
    protected LoggerInterface $logger;

    /** Unset where the service is built by hand (tests): nothing is journaled or ended then. */
    #[InjectAsReadonly]
    protected SecurityJournal $journal;

    #[InjectAsReadonly]
    protected SignInRegistry $signIns;

    /** Told of the reset, so what the old password set up ends too (personal access tokens). */
    #[InjectAsReadonly(optional: true)]
    protected EventDispatcherInterface $events;

    /** How long a reset link works, in seconds. */
    #[Config(env: 'PLATFORM_USER_RESET_TTL_SECONDS', default: 3600)]
    protected int $ttlSeconds;

    /** Links one account may be sent within the window below. */
    #[Config(env: 'PLATFORM_USER_RESET_MAX_REQUESTS', default: 3)]
    protected int $maxRequests;

    /** The request-limit window, in seconds. */
    #[Config(env: 'PLATFORM_USER_RESET_WINDOW_SECONDS', default: 900)]
    protected int $windowSeconds;

    public function request(string $email, ?string $tenantId = null, ?\DateTimeImmutable $now = null): void
    {
        if ($this->mailer instanceof UnconfiguredPasswordResetMailer
            || ($this->mailer instanceof MailPasswordResetMailer && !$this->mailer->isConfigured())) {
            throw UnconfiguredPasswordResetMailer::refusal();
        }

        $now ??= new \DateTimeImmutable();
        $user = $this->users->findByEmail(PlatformUserRepository::normalizeEmail($email), $tenantId);
        if ($user === null || !$user->getStatus()->canAuthenticate()) {
            return;
        }

        // Only a real account gets this far, so a failure here must not reach
        // the caller: a mail server that is down would answer 500 for real
        // addresses and success for unknown ones. Logged, without the token.
        try {
            $this->issueAndSend($user, $now);
        } catch (\Throwable $e) {
            $this->logger->error('Password reset link was not sent.', [
                'user_id' => $user->getId(),
                'error' => $e::class . ': ' . $e->getMessage(),
            ]);
        }
    }

    private function issueAndSend(PlatformUser $user, \DateTimeImmutable $now): void
    {
        $window = max(1, $this->windowSeconds ?? 900);
        $ttl = max(60, $this->ttlSeconds ?? 3600);
        // Links that expired before the window began no longer count towards
        // the limit and can open nothing: nothing needs them any more.
        $this->tokens->purgeExpiredBefore($now->modify("-{$window} seconds"));

        // Count, then issue: two requests in the same instant can both pass.
        // The limit bounds mail to one inbox, it is not a lock; per-client
        // throttling belongs in front of the form.
        if ($this->tokens->countIssuedSince($user->getId(), $now->modify("-{$window} seconds")) >= max(1, $this->maxRequests ?? 3)) {
            return;
        }

        $expiresAt = $now->modify("+{$ttl} seconds");
        $token = $this->tokens->issue($user->getId(), $user->getTenantId(), $now, $expiresAt, $user->getCredentialVersion());
        // The address may have changed since it was read. AccountEmail changes it, then ends the
        // links: this one was there to be ended, or the new address is seen here.
        if ($this->users->findById($user->getId())?->getEmail() !== $user->getEmail()) {
            // This one alone: a link sent to the new address meanwhile stays good.
            $this->tokens->claim($token, $now);

            return;
        }
        $this->mailer->sendResetLink($user, $token, $expiresAt);
    }

    public function reset(
        #[\SensitiveParameter] string $token,
        #[\SensitiveParameter] string $newPassword,
        ?\DateTimeImmutable $now = null,
        string $client = '',
    ): PasswordResetResult {
        try {
            $this->hasher->assertAcceptable($newPassword);
        } catch (\InvalidArgumentException $e) {
            return PasswordResetResult::passwordRejected($e->getMessage());
        }

        $now ??= new \DateTimeImmutable();
        // The account is read before the link is used up. An email change (AccountEmail) stores the
        // address and ends the links together: committed before the claim, it ended this link;
        // after it, the row is newer than the one read here, and the write below is refused.
        $link = $this->tokens->peek($token, $now);
        $user = $link === null ? null : $this->users->findById($link['user_id']);
        $claimed = $this->tokens->claim($token, $now);
        if ($claimed === null) {
            return PasswordResetResult::invalidToken();
        }
        if ($user === null || !$user->getStatus()->canAuthenticate()) {
            return PasswordResetResult::invalidToken();
        }
        // A password set since the link was sent — changed in the console, by
        // user:password, or by another link — voids it: only the reset flow
        // revoked links, so an attacker's live link outlived a change meant
        // to lock them out.
        if ($claimed['credential_version'] !== $user->getCredentialVersion()) {
            return PasswordResetResult::invalidToken();
        }

        // withPasswordHash() also clears the lockout and the operator-issued
        // flag: the owner proved they hold the mailbox and chose this password.
        try {
            $changed = $user->withPasswordHash($this->hasher->hash($newPassword));
            $this->users->update($changed);
        } catch (StaleAggregateException) {
            // Another write to the account (a password set elsewhere) landed
            // since the read: row_version refuses this one, so two password
            // writes never share a credential version, and the sweep below
            // bounded by the version read never spares a session of the
            // other write's password.
            return PasswordResetResult::invalidToken();
        }
        // Told first, right after the password is saved: nothing below that can fail may stand
        // between the reset and ending what the old password set up (review, platform-user#25).
        $tokensEnded = self::tellOfReset($this->events ?? null, $user);
        // Any other link sent before this reset would change the password back to whatever
        // its holder picks. Only the versions this write superseded: a link sent for the new
        // version (requested while this reset was finishing) stays good (review, platform-user#25).
        $this->tokens->revokeOlderThan($user->getId(), $changed->getCredentialVersion(), $now);
        // The new credential version already refuses every session; ending
        // them says so in the account's list and journal.
        $ended = 0;
        if (isset($this->signIns)) {
            try {
                // $user is the account before this write: only its version and older end.
                $ended = $this->signIns->endAll($user->getId(), SignInRegistry::ENDED_PASSWORD, $now, $user->getCredentialVersion());
            } catch (\Throwable $e) {
                // Bookkeeping: the version bump is what refuses them, so the reset stands.
                FallbackErrorLogger::log('Sign-ins could not be marked ended after a password reset; the new password version refuses them', [
                    'user' => $user->getId(),
                    'error' => $e->getMessage(),
                ]);
            }
        }
        if (isset($this->journal)) {
            // A failed handoff is in the account's own journal, not only in a log line: the
            // tokens the old password set up may still work (Fable review, platform-user#25).
            $this->journal->record($user->getId(), $user->getTenantId(), SecurityEventKind::PasswordReset, $client, $now, ['sessions_ended' => $ended] + ($tokensEnded ? [] : ['tokens_ended' => false]));
        }

        return PasswordResetResult::reset();
    }

    /**
     * Dispatches UserPasswordReset for an account whose password was just set without the old
     * one. The password stands either way; a listener that fails is logged loudly, since what it
     * ends (personal access tokens) then outlives the reset until someone revokes it.
     *
     * @return bool whether every listener ran
     */
    public static function tellOfReset(?EventDispatcherInterface $events, PlatformUser $user): bool
    {
        if ($events === null) {
            return true;
        }
        try {
            $events->dispatch(new UserPasswordReset($user->getId(), $user->getTenantId()));

            return true;
        } catch (\Throwable $e) {
            FallbackErrorLogger::log('A password was reset but what the old one set up could not all be ended (personal access tokens may still be live)', [
                'user' => $user->getId(),
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }
}
