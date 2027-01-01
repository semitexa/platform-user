<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Application\Service;

use Semitexa\Core\Attribute\AsEventListener;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Auth\Event\UserDeleted;
use Semitexa\Core\Event\EventExecution;

/**
 * An account that is gone takes with it what signed in to it: the rows hold the address and the name its owner has
 * at a provider. In the deleting transaction, so both go or neither does.
 */
#[AsEventListener(event: UserDeleted::class, execution: EventExecution::Sync)]
final class UserDeletedExternalSignInListener
{
    #[InjectAsReadonly]
    protected ExternalAccounts $external;

    public function handle(UserDeleted $event): void
    {
        if ($event->userId !== '') {
            $this->external->endAllOf($event->userId);
        }
    }
}
