<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Application\Service;

use Semitexa\Core\Attribute\AsEventListener;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Auth\Event\UserDisabled;
use Semitexa\Core\Event\EventExecution;

/**
 * Switched off, an account loses what signs in to it through a provider, as it loses its tokens: let in again, its owner
 * connects theirs anew, and nobody else's is left. That it signs nobody in already, the account itself says
 * ({@see ExternalAccounts}); this takes the rows away.
 */
#[AsEventListener(event: UserDisabled::class, execution: EventExecution::Sync)]
final class UserDisabledExternalSignInListener
{
    #[InjectAsReadonly]
    protected ExternalAccounts $external;

    public function handle(UserDisabled $event): void
    {
        if ($event->userId !== '') {
            $this->external->endAllOf($event->userId);
        }
    }
}
