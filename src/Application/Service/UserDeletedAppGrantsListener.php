<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Application\Service;

use Semitexa\Core\Attribute\AsEventListener;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Auth\Event\UserDeleted;
use Semitexa\Core\Event\EventExecution;

/**
 * An account that is gone takes its app grants with it: a new account must never inherit an old
 * one's grant. Sync, in the deleting transaction, so both go or neither does.
 */
#[AsEventListener(event: UserDeleted::class, execution: EventExecution::Sync)]
final class UserDeletedAppGrantsListener
{
    #[InjectAsReadonly]
    protected AppAccessStore $appAccess;

    public function handle(UserDeleted $event): void
    {
        $this->appAccess->forgetUser($event->userId);
    }
}
