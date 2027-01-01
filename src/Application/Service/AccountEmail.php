<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Application\Service;

use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Log\FallbackErrorLogger;
use Semitexa\Orm\Exception\ConstraintViolationException;
use Semitexa\Orm\Exception\StaleAggregateException;
use Semitexa\Orm\OrmManager;
use Semitexa\Platform\User\Application\Db\MySQL\Repository\PlatformUserRepository;
use Semitexa\Platform\User\Auth\UserPrincipal;
use Semitexa\Platform\User\Domain\Contract\EmailChangeMailerInterface;
use Semitexa\Platform\User\Domain\Contract\PlatformUserEmailLookupInterface;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;
use Semitexa\Platform\User\Domain\Enum\AccountRefusal;
use Semitexa\Platform\User\Domain\Enum\SecurityEventKind;
use Semitexa\Platform\User\Domain\Enum\UserStatus;
use Semitexa\Platform\User\Domain\Exception\EmailChangeRefusedException;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Semitexa\Platform\User\Domain\Service\SiteAccess;

/**
 * Changes the address an account signs in with: one set of checks for the OS Users app and for
 * `user:email`. The change, the end of the password-reset links mailed to the old address and the
 * entry in the account's journal (from, to, by whom) are stored together or not at all. The
 * password, the sessions and the tokens stay: the account is the same one. Its owner is told by
 * mail, at both addresses.
 */
#[AsService]
final class AccountEmail
{
    /** What the journal says instead of an account's id when the change came from the console. */
    public const BY_CONSOLE = 'console';

    #[InjectAsReadonly]
    protected OrmManager $orm;

    #[InjectAsReadonly]
    protected PlatformUserRepositoryInterface $users;

    #[InjectAsReadonly]
    protected PasswordResetTokenStore $resets;

    #[InjectAsReadonly]
    protected SecurityJournal $journal;

    /** Unset where the service is built by hand (tests): nobody is written to then. */
    #[InjectAsReadonly(optional: true)]
    protected EmailChangeMailerInterface $mailer;

    /** {@see whyNot()} as a sentence, in English. */
    public static function refusal(?UserPrincipal $actor, PlatformUser $user): ?string
    {
        return self::whyNot($actor, $user)?->message();
    }

    /**
     * Why $actor may not change this account's email; null when they may. Someone else's only: who
     * holds an open session could otherwise move the account to their own address and reset its
     * password. Never while acting as a user: it would take the account from them.
     */
    public static function whyNot(?UserPrincipal $actor, PlatformUser $user): ?AccountRefusal
    {
        return self::whyNotAdministered($actor, $user, $user) ?? match (true) {
            $actor?->isActedAs() === true => AccountRefusal::EmailWhileActing,
            $actor?->getId() === $user->getId() => AccountRefusal::OwnEmail,
            default => null,
        };
    }

    /** Why $actor may not turn the account as stored into $wanted, its email aside. */
    private static function whyNotAdministered(?UserPrincipal $actor, PlatformUser $stored, PlatformUser $wanted): ?AccountRefusal
    {
        $refusal = UserAdministration::whyNot(
            $actor,
            ['id' => $stored->getId(), 'role' => $stored->getRole()->value, 'status' => $stored->getStatus()->value, 'tenantId' => $stored->getTenantId()],
            $wanted->getRole()->value,
            $wanted->getStatus()->value,
        );

        return array_values($refusal)[0] ?? null;
    }

    /**
     * @param PlatformUser $user as read; a name or role changed on it is stored with the email, in one write, and nothing else may be
     * @param ?UserPrincipal $by who changes it, refused by {@see refusal()} and UserAdministration's rule for the other edits; null for the console
     * @return PlatformUser as stored now, to be changed further
     * @throws EmailChangeRefusedException the address cannot be used, or $by may not change it
     * @throws StaleAggregateException the account was changed since $user was read, or more than a name and a role was changed on $user
     */
    public function change(PlatformUser $user, string $email, ?UserPrincipal $by, \DateTimeImmutable $now): PlatformUser
    {
        $email = PlatformUserRepository::normalizeEmail($email);
        if ($email === '' || strlen($email) > 255 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new EmailChangeRefusedException(AccountRefusal::NotAnEmail);
        }
        // Judged by the account as stored: $user may already carry the role or status asked for.
        $stored = $this->stored($user);
        if ($user->getRowVersion() !== $stored->getRowVersion()) {
            throw new StaleAggregateException('The account was changed since it was read.');
        }
        // Each of these has a path of its own that asks and ends what it must (sessions, a sign-up
        // link, tokens); set on $user it would be stored here as an edit, with none of that done.
        $kept = static fn (PlatformUser $of): array => [
            $of->getEmail(), $of->getStatus(), $of->getTenantId(), $of->getPasswordHash(), $of->getCredentialVersion(), $of->isPasswordIssuedByOperator(),
        ];
        if ($kept($user) !== $kept($stored)) {
            throw new StaleAggregateException('Only a name and a role may be changed on the account together with its email.');
        }
        // Built from the row, so nothing else $user carries is written either.
        // An account with no name is called by its address, and is stored so: that name follows the address.
        $name = $user->getDisplayName();
        $user = $stored->withDisplayName($name === $stored->getEmail() ? '' : $name)->withRole($user->getRole());
        $refusal = $by === null ? null : self::whyNotAdministered($by, $stored, $user);
        if ($refusal !== null) {
            throw new EmailChangeRefusedException($refusal);
        }
        if ($email === $user->getEmail()) {
            $this->users->update($user);

            return $this->stored($user);
        }
        $refusal = $by === null ? null : self::whyNot($by, $stored);
        if ($refusal !== null) {
            throw new EmailChangeRefusedException($refusal);
        }
        // Its link went to the old address and would confirm the new one unread.
        if ($stored->getStatus() === UserStatus::Pending) {
            throw new EmailChangeRefusedException(AccountRefusal::EmailNotConfirmed);
        }
        $changed = $user->withEmail($email);
        // One that cannot sign in is in the way here too: beside it a reset link asked for by the
        // address alone would be for either of two accounts, and is not sent.
        if (self::holder($this->users, $changed, inAnyState: true) !== null) {
            throw new EmailChangeRefusedException(AccountRefusal::EmailTaken);
        }

        try {
            return $this->orm->getTransactionManager()->runWithRetry(function () use ($user, $changed, $by, $now): PlatformUser {
                $this->users->update($changed);
                // One a request adds meanwhile opens nothing: it is for the old address (SingleUseTokenStore::isFor()).
                $this->resets->revokeAll($user->getId(), $now);
                if (!$this->journal->recordWhileTheAccountExists($user->getId(), $user->getTenantId(), SecurityEventKind::EmailChanged, '', $now, [
                    'from' => $user->getEmail(),
                    'to' => $changed->getEmail(),
                    'by' => $by?->getId() ?? self::BY_CONSOLE,
                ])) {
                    throw new \RuntimeException('The email change could not be recorded; nothing was changed.');
                }
                $this->orm->getTransactionManager()->afterCommit(fn () => $this->tell($user, $changed->getEmail()));

                return $this->stored($user);
            });
        } catch (ConstraintViolationException) {
            // Taken between the question and the write: the unique index (site, email) answered.
            throw new EmailChangeRefusedException(AccountRefusal::EmailTaken);
        }
    }

    /**
     * Once it is stored for good, whoever's transaction this was part of. An account switched off or not confirmed
     * yet is told nothing: "sign in with this address" would be untrue. One locked by guesses for some minutes is:
     * whoever guesses could otherwise keep its owner from hearing of the change. The change stands whatever comes
     * of the mail.
     */
    private function tell(PlatformUser $before, string $email): void
    {
        if (!isset($this->mailer)) {
            return;
        }
        try {
            $now = $this->users->findById($before->getId());
            if ($now !== null && $now->getEmail() === $email && $now->getStatus()->canAuthenticate()) {
                $this->mailer->sendAddressChanged($before, $now);
            }
        } catch (\Throwable $e) {
            FallbackErrorLogger::log('The address of an account was changed, and its owner could not be told by mail', [
                'user' => $before->getId(),
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function stored(PlatformUser $user): PlatformUser
    {
        return $this->users->findById($user->getId()) ?? throw new \RuntimeException('The account is gone.');
    }

    /**
     * The other account that has $user's address and signs in where $user does. Two such accounts
     * have no single right answer at sign-in, so neither would be let in
     * ({@see UserAuthenticator::attemptAt()}). For a good answer before the write: what decides,
     * also when both are written at once, is the store ({@see PlatformUserRepository}).
     *
     * @param bool $inAnyState one that cannot sign in now is asked about too
     */
    public static function holder(PlatformUserRepositoryInterface $users, PlatformUser $user, bool $inAnyState = false): ?PlatformUser
    {
        foreach (self::having($users, $user->getEmail()) as $other) {
            if ($other->getId() !== $user->getId() && ($inAnyState ? SiteAccess::meet($other, $user) : SiteAccess::blocks($other, $user))) {
                return $other;
            }
        }

        return null;
    }

    /**
     * Every account with the address, of whatever site and state. Not findByEmail(): on any site it answers
     * null for an address several sites have, too.
     *
     * @return list<PlatformUser>
     */
    public static function having(PlatformUserRepositoryInterface $users, string $email): array
    {
        $email = PlatformUserRepository::normalizeEmail($email);

        return $users instanceof PlatformUserEmailLookupInterface
            ? $users->findAllByEmail($email)
            : array_values(array_filter($users->findAll(null, true), static fn (PlatformUser $of): bool => PlatformUserRepository::normalizeEmail($of->getEmail()) === $email));
    }
}
