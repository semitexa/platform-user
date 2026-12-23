<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Application\Service;

use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Log\FallbackErrorLogger;
use Semitexa\Orm\Exception\ConstraintViolationException;
use Semitexa\Orm\OrmManager;
use Semitexa\Platform\User\Application\Db\MySQL\Repository\PlatformUserRepository;
use Semitexa\Platform\User\Auth\UserPrincipal;
use Semitexa\Platform\User\Domain\Contract\PlatformUserEmailLookupInterface;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;
use Semitexa\Platform\User\Domain\Enum\SecurityEventKind;
use Semitexa\Platform\User\Domain\Enum\UserStatus;
use Semitexa\Platform\User\Domain\Exception\EmailChangeRefusedException;
use Semitexa\Platform\User\Domain\Model\PlatformUser;

/**
 * Changes the address an account signs in with: one set of checks for the OS Users app and for
 * `user:email`. The change, the end of the password-reset links mailed to the old address and the
 * entry in the account's journal (from, to, by whom) are stored together or not at all. The
 * password, the sessions and the tokens stay: the account is the same one.
 */
#[AsService]
final class AccountEmail
{
    /** What the journal says instead of an account's id when the change came from the console. */
    public const BY_CONSOLE = 'console';

    private const TAKEN = 'Another account that signs in here already has this email.';

    #[InjectAsReadonly]
    protected OrmManager $orm;

    #[InjectAsReadonly]
    protected PlatformUserRepositoryInterface $users;

    #[InjectAsReadonly]
    protected PasswordResetTokenStore $resets;

    #[InjectAsReadonly]
    protected SecurityJournal $journal;

    /**
     * Why $actor may not change this account's email; null when they may. Someone else's only: who
     * holds an open session could otherwise move the account to their own address and reset its
     * password. Never while acting as a user: it would take the account from them.
     */
    public static function refusal(?UserPrincipal $actor, PlatformUser $user): ?string
    {
        $refusal = UserAdministration::refusal(
            $actor,
            ['id' => $user->getId(), 'role' => $user->getRole()->value, 'status' => $user->getStatus()->value, 'tenantId' => $user->getTenantId()],
            null,
            null,
        );

        return match (true) {
            $refusal !== [] => array_values($refusal)[0],
            $actor?->isActedAs() === true => 'An email is not changed while signed in as a user.',
            $actor?->getId() === $user->getId() => 'Your own email is changed by another administrator, or with bin/semitexa user:email.',
            default => null,
        };
    }

    /**
     * @param PlatformUser $user as read; a name, role or status changed on it is stored with the email, in one write
     * @param ?UserPrincipal $by who changes it, already allowed to ({@see refusal()}); null for the console
     * @return PlatformUser as stored now, to be changed further
     * @throws EmailChangeRefusedException the address cannot be used
     */
    public function change(PlatformUser $user, string $email, ?UserPrincipal $by, \DateTimeImmutable $now): PlatformUser
    {
        $email = PlatformUserRepository::normalizeEmail($email);
        if ($email === '' || strlen($email) > 255 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new EmailChangeRefusedException('This is not an email address.');
        }
        if ($email === $user->getEmail()) {
            $this->users->update($user);

            return $this->stored($user);
        }
        // Its link went to the old address and would confirm the new one unread.
        if ($user->getStatus() === UserStatus::Pending) {
            throw new EmailChangeRefusedException('This account has not confirmed its email yet: let them sign up again with the right one.');
        }
        if ($this->isTaken($email, $user->getTenantId())) {
            throw new EmailChangeRefusedException(self::TAKEN);
        }

        $changed = $user->withEmail($email);
        try {
            $stored = $this->orm->getTransactionManager()->run(function () use ($user, $changed, $by, $now): PlatformUser {
                $this->users->update($changed);
                $this->resets->revokeAll($user->getId(), $now);
                if (!$this->journal->recordWhileTheAccountExists($user->getId(), $user->getTenantId(), SecurityEventKind::EmailChanged, '', $now, [
                    'from' => $user->getEmail(),
                    'to' => $changed->getEmail(),
                    'by' => $by?->getId() ?? self::BY_CONSOLE,
                ])) {
                    throw new \RuntimeException('The email change could not be recorded; nothing was changed.');
                }

                return $this->stored($user);
            });
        } catch (ConstraintViolationException) {
            // Taken between the question and the write: the unique index (site, email) answered.
            throw new EmailChangeRefusedException(self::TAKEN);
        }
        // Once more: under READ COMMITTED a request that read the old address can add its link after
        // the links were ended above and before the commit, and still see the old address there.
        try {
            $this->resets->revokeAll($user->getId(), $now);
        } catch (\Throwable $e) {
            FallbackErrorLogger::log('Reset links sent while an email was being changed could not be ended', ['user' => $user->getId(), 'error' => $e->getMessage()]);
        }

        return $stored;
    }

    private function stored(PlatformUser $user): PlatformUser
    {
        return $this->users->findById($user->getId()) ?? throw new \RuntimeException('The account is gone.');
    }

    /**
     * Whether an account that signs in where this one does has the address: one of its site, or one
     * of no site (an owner), which signs in everywhere. Two such accounts have no single right
     * answer at sign-in, so neither would be let in ({@see UserAuthenticator::attemptAt()}).
     */
    private function isTaken(string $email, string $tenantId): bool
    {
        if ($this->users->findByEmail($email, $tenantId) !== null || $this->users->findByEmail($email, '') !== null) {
            return true;
        }

        return $tenantId === '' && ($this->users instanceof PlatformUserEmailLookupInterface
            ? $this->users->findAllByEmail($email) !== []
            : $this->users->findByEmail($email) !== null);
    }
}
