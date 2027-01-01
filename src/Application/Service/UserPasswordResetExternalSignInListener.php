<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Application\Service;

use Semitexa\Core\Attribute\AsEventListener;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Auth\Event\UserPasswordReset;
use Semitexa\Core\Event\EventExecution;

/**
 * A reset password ends what was connected under the old one: whoever had that may have connected an account of their own.
 * That it signs nobody in already, the account itself says ({@see ExternalAccounts}); this takes the rows away.
 */
#[AsEventListener(event: UserPasswordReset::class, execution: EventExecution::Sync)]
final class UserPasswordResetExternalSignInListener
{
    #[InjectAsReadonly]
    protected ExternalAccounts $external;

    public function handle(UserPasswordReset $event): void
    {
        if ($event->userId !== '') {
            $this->external->endAllOf($event->userId);
        }
    }
}
