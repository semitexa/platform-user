<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Domain\Contract;

use Semitexa\Platform\User\Domain\Model\PlatformUser;

/**
 * The language a person chose for themselves, as a locale ('uk', 'en-GB'); '' where they chose none.
 *
 * A mail to an account is read by its owner, who need not be who sent the request it comes from: an admin
 * changes an address, a stranger signs up with somebody else's. Nothing in this package binds it: the shell
 * that keeps the choice does (semitexa/os). Unbound, or with '', the mails speak the language of the request,
 * or the site's own where the owner of the account did not ask for the mail.
 */
interface AccountLanguageInterface
{
    public function of(PlatformUser $user): string;
}
