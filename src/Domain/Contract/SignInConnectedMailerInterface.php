<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Domain\Contract;

use Semitexa\Auth\Domain\Model\ExternalIdentity;
use Semitexa\Platform\User\Domain\Model\PlatformUser;

/**
 * Tells a person that their account can be signed in to through an outside provider from now on: whoever
 * has their password could have connected one of their own. MailSignInConnectedMailer is the default; a
 * project binds its own with #[SatisfiesServiceContract].
 */
interface SignInConnectedMailerInterface
{
    /** @param string $provider as people know it: 'GitHub' */
    public function sendConnected(PlatformUser $user, string $provider, ExternalIdentity $identity): void;
}
