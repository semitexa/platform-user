<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Application\Db\MySQL\Repository;

use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Attribute\SatisfiesRepositoryContract;
use Semitexa\Core\Auth\Event\UserDeleted;
use Semitexa\Core\Event\EventDispatcherInterface;
use Semitexa\Orm\Application\Service\Uuid7;
use Semitexa\Orm\OrmManager;
use Semitexa\Orm\Query\Direction;
use Semitexa\Orm\Query\Operator;
use Semitexa\Orm\Repository\DomainRepository;
use Semitexa\Platform\User\Application\Db\MySQL\Model\PlatformUserResourceModel;
use Semitexa\Platform\User\Domain\Contract\FailedLoginCounterInterface;
use Semitexa\Platform\User\Domain\Contract\PlatformUserEmailLookupInterface;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;
use Semitexa\Platform\User\Domain\Enum\AccountRefusal;
use Semitexa\Platform\User\Domain\Enum\UserStatus;
use Semitexa\Platform\User\Domain\Exception\EmailChangeRefusedException;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Semitexa\Platform\User\Domain\Service\SiteAccess;

#[SatisfiesRepositoryContract(of: PlatformUserRepositoryInterface::class)]
final class PlatformUserRepository implements PlatformUserRepositoryInterface, FailedLoginCounterInterface, PlatformUserEmailLookupInterface
{
    #[InjectAsReadonly]
    protected OrmManager $orm;

    #[InjectAsReadonly(optional: true)]
    protected EventDispatcherInterface $events;

    private ?DomainRepository $repository = null;

    public function findById(string $id): ?PlatformUser
    {
        /** @var PlatformUser|null */
        return $this->repository()->findById($id);
    }

    public function findByEmail(string $email, ?string $tenantId = null): ?PlatformUser
    {
        $matches = $this->matching($email, $tenantId);
        // A sign-up not yet confirmed is no account to look up: a stranger's
        // pending row under an owner's address must not make the owner's
        // ambiguous and stop their reset link (Fable, platform-user#19).
        if (count($matches) > 1) {
            $matches = array_values(array_filter($matches, static fn (PlatformUser $u): bool => $u->getStatus() !== UserStatus::Pending));
        }

        // Without a tenant to disambiguate, one email registered against two
        // sites has no single right answer. Refusing beats signing them into
        // whichever row happens to sort first.
        return count($matches) === 1 ? $matches[0] : null;
    }

    public function findAllByEmail(string $email): array
    {
        return $this->matching($email, null);
    }

    /** @return list<PlatformUser> */
    private function matching(string $email, ?string $tenantId, bool $locked = false): array
    {
        $email = self::normalizeEmail($email);
        if ($email === '') {
            return [];
        }

        $query = $this->repository()->query()
            ->where(PlatformUserResourceModel::column('email'), Operator::Equals, $email);

        if ($tenantId !== null) {
            $query->where(PlatformUserResourceModel::column('tenantId'), Operator::Equals, $tenantId);
        }
        if ($locked) {
            $query->forUpdate();
        }

        /** @var list<PlatformUser> */
        return $query
            ->orderBy(PlatformUserResourceModel::column('createdAt'), Direction::Asc)
            ->fetchAllAs(PlatformUser::class, $this->orm()->getMapperRegistry());
    }

    public function findAll(?string $tenantId = null, bool $includeDisabled = false): array
    {
        $query = $this->repository()->query();

        if ($tenantId !== null) {
            $query->where(PlatformUserResourceModel::column('tenantId'), Operator::Equals, $tenantId);
        }

        if (!$includeDisabled) {
            $query->where(PlatformUserResourceModel::column('status'), Operator::Equals, UserStatus::Active->value);
        }

        /** @var list<PlatformUser> $users */
        $users = $query
            ->orderBy(PlatformUserResourceModel::column('email'), Direction::Asc)
            ->fetchAllAs(PlatformUser::class, $this->orm()->getMapperRegistry());

        return $users;
    }

    /** @throws EmailChangeRefusedException another account that signs in where this one does has the address */
    public function save(PlatformUser $user): void
    {
        $this->storeAlone($user, fn () => $this->repository()->insert($user));
    }

    /** @throws EmailChangeRefusedException it was given an address, made an owner or let in, and another account that signs in where it does has the address */
    public function update(PlatformUser $user): void
    {
        $write = fn () => $this->repository()->update($user);
        // Switched off it signs in nowhere: it is judged when it is let in again.
        $user->signsInAnew() && $user->getStatus() !== UserStatus::Disabled ? $this->storeAlone($user, $write) : $write();
    }

    /**
     * Two accounts that one site takes for one address have no right answer at sign-in, so neither
     * is let in. The unique index tells apart only those of one site, not an owner from a site's
     * account, so every write that may make such a pair is judged here, whoever makes it.
     *
     * First the write, then the question, in one transaction, and the question locks: it sees what
     * is committed now, and waits for a writer of the same address that has not ended. Of two that
     * wait for each other the database ends one, which is run again and finds the other's account.
     * Asked before the write, both found the address free.
     */
    private function storeAlone(PlatformUser $user, \Closure $write): void
    {
        $this->orm()->getTransactionManager()->runWithRetry(function () use ($user, $write): void {
            $write();
            foreach ($this->matching($user->getEmail(), null, locked: true) as $other) {
                // Of its own site there is only itself: that is the unique index's to say.
                if ($other->getTenantId() !== $user->getTenantId() && SiteAccess::blocks($other, $user)) {
                    throw new EmailChangeRefusedException(AccountRefusal::EmailTaken);
                }
            }
        });
    }

    public function reserveLoginAttempt(PlatformUser $user, int $maxAttempts): bool
    {
        // Atomic statements, none reading the row first: from the row as
        // read, fifty guesses sent at once all started from the same count and
        // were all checked. Portable: no reliance on how a dialect orders the
        // assignments of one UPDATE.
        $adapter = $this->orm()->getQueryAdapter();
        $now = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
        $id = $this->rowId($user);

        // A lockout that ran out starts the count again: one more miss after
        // it used to lock again for the full window, so one request every
        // fifteen minutes kept anybody locked out for good.
        $adapter->execute(
            'UPDATE platform_user SET failed_attempts = 0, locked_until = NULL WHERE id = :id AND locked_until IS NOT NULL AND locked_until <= :now',
            ['id' => $id, 'now' => $now],
        );

        return $adapter->execute(
            'UPDATE platform_user SET failed_attempts = failed_attempts + 1 WHERE id = :id AND locked_until IS NULL AND failed_attempts < :max',
            ['id' => $id, 'max' => max(1, $maxAttempts)],
        )->rowCount === 1;
    }

    public function lockIfExhausted(PlatformUser $user, int $maxAttempts, int $lockSeconds): ?PlatformUser
    {
        $this->orm()->getQueryAdapter()->execute(
            'UPDATE platform_user SET locked_until = :until WHERE id = :id AND failed_attempts >= :max AND locked_until IS NULL',
            [
                'id' => $this->rowId($user),
                'until' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->add(new \DateInterval('PT' . max(1, $lockSeconds) . 'S'))->format('Y-m-d H:i:s'),
                'max' => max(1, $maxAttempts),
            ],
        );

        return $this->findById($user->getId());
    }

    private function rowId(PlatformUser $user): string
    {
        return strlen($user->getId()) === 36 && str_contains($user->getId(), '-') ? Uuid7::toBytes($user->getId()) : $user->getId();
    }

    public function delete(string $id): void
    {
        $user = $this->findById($id);
        if ($user === null) {
            return;
        }

        // One transaction (the caller's, when there is one): a Sync listener
        // removes what it keeps for the user with the row (settings, feature
        // flag overrides), and a listener that throws keeps the row too.
        // Outside one, the row was gone and the settings stayed.
        $this->orm()->getTransactionManager()->run(function () use ($user): void {
            $this->repository()->delete($user);
            if (isset($this->events)) {
                $this->events->dispatch(new UserDeleted($user->getId(), $user->getTenantId()));
            }
        });
    }

    /**
     * Addresses are compared, stored and indexed in one shape, so "Admin@x.ua"
     * and "admin@x.ua" can never become two accounts.
     */
    public static function normalizeEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    private function repository(): DomainRepository
    {
        return $this->repository ??= $this->orm()->repository(
            PlatformUserResourceModel::class,
            PlatformUser::class,
        );
    }

    private function orm(): OrmManager
    {
        return $this->orm ?? throw new \RuntimeException('OrmManager not injected into ' . self::class . '.');
    }
}
