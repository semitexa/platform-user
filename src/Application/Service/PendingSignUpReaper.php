<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Application\Service;

use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Orm\Application\Service\Uuid7;
use Semitexa\Orm\OrmManager;
use Semitexa\Orm\Query\Operator;
use Semitexa\Platform\User\Application\Db\MySQL\Model\PlatformUserResourceModel;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;
use Semitexa\Platform\User\Domain\Enum\UserStatus;
use Semitexa\Platform\User\Domain\Model\PlatformUser;

/**
 * Deletes sign-ups never confirmed: a pending account holds nothing but an
 * address and a draft password, and while it exists the address cannot sign
 * up afresh. Deleted through the repository, so UserDeleted is dispatched.
 */
#[AsService]
class PendingSignUpReaper
{
    /** How long a pending account waits for its link before it is deleted. */
    public const PENDING_DAYS = 7;

    #[InjectAsReadonly]
    protected OrmManager $orm;

    #[InjectAsReadonly]
    protected PlatformUserRepositoryInterface $users;

    /** @return int accounts deleted, at most a hundred a call */
    public function reap(\DateTimeImmutable $now): int
    {
        $cutoff = $now->modify('-' . self::PENDING_DAYS . ' days');
        $deleted = 0;
        foreach ($this->stale($cutoff, 100, false) as $candidate) {
            // Read again under a row lock and delete only if still pending: a
            // link resent to an old sign-up may have been confirmed since the
            // list was read, and delete() would reload the now-active account.
            $deleted += (int) $this->orm->getTransactionManager()->run(function () use ($candidate, $cutoff): bool {
                if ($this->stale($cutoff, 1, true, $candidate->getId()) === []) {
                    return false;
                }
                $this->users->delete($candidate->getId());

                return true;
            });
        }

        return $deleted;
    }

    /** @return list<PlatformUser> */
    private function stale(\DateTimeImmutable $cutoff, int $limit, bool $lock, ?string $id = null): array
    {
        $query = $this->orm->repository(PlatformUserResourceModel::class, PlatformUser::class)->query()
            ->where(PlatformUserResourceModel::column('status'), Operator::Equals, UserStatus::Pending->value)
            ->where(PlatformUserResourceModel::column('createdAt'), Operator::LessThan, $cutoff);
        if ($id !== null) {
            // The id column is binary: a UUID is matched by its bytes.
            $key = strlen($id) === 36 && str_contains($id, '-') ? Uuid7::toBytes($id) : $id;
            $query->where(PlatformUserResourceModel::column('id'), Operator::Equals, $key);
        }
        if ($lock) {
            $query->forUpdate();
        }

        /** @var list<PlatformUser> */
        return $query->limit($limit)->fetchAllAs(PlatformUser::class, $this->orm->getMapperRegistry());
    }
}
