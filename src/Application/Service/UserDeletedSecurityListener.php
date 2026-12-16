<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Application\Service;

use Semitexa\Core\Attribute\AsEventListener;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Auth\Event\UserDeleted;
use Semitexa\Core\Event\EventExecution;

/**
 * An account that is gone takes its sign-ins and its security journal with
 * it: the rows held its id, its site, the browsers it used and when. Sync,
 * in the deleting transaction, so both go or neither does (CodeRabbit on
 * platform-user#20: nothing else removed them but a purge by age).
 */
#[AsEventListener(event: UserDeleted::class, execution: EventExecution::Sync)]
final class UserDeletedSecurityListener
{
    #[InjectAsReadonly]
    protected SignInRegistry $signIns;

    #[InjectAsReadonly]
    protected SecurityJournal $journal;

    public function handle(UserDeleted $event): void
    {
        if ($event->userId === '') {
            return;
        }
        $this->signIns->forget($event->userId);
        $this->journal->forget($event->userId);
    }
}
