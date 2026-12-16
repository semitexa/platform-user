<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Application\Service;

use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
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
        /** @var list<PlatformUser> $stale */
        $stale = $this->orm->repository(PlatformUserResourceModel::class, PlatformUser::class)->query()
            ->where(PlatformUserResourceModel::column('status'), Operator::Equals, UserStatus::Pending->value)
            ->where(PlatformUserResourceModel::column('createdAt'), Operator::LessThan, $now->modify('-' . self::PENDING_DAYS . ' days'))
            ->limit(100)
            ->fetchAllAs(PlatformUser::class, $this->orm->getMapperRegistry());
        foreach ($stale as $user) {
            $this->users->delete($user->getId());
        }

        return count($stale);
    }
}
