<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Domain\Contract;

use Semitexa\Platform\User\Domain\Model\PlatformUser;

/**
 * Tells a person that the address of their account was changed, at both addresses: somebody else did it
 * (an admin, or `user:email`), and the old mailbox is the only place its owner would learn that it was not
 * meant. MailEmailChangeMailer is the default; a project binds its own with #[SatisfiesServiceContract].
 */
interface EmailChangeMailerInterface
{
    /**
     * @param PlatformUser $before the account with the address it had
     * @param PlatformUser $now    the account as it is stored
     */
    public function sendAddressChanged(PlatformUser $before, PlatformUser $now): void;
}
