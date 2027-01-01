<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Application\Service;

use Semitexa\Auth\Domain\Model\ExternalIdentity;
use Semitexa\Core\Attribute\SatisfiesServiceContract;
use Semitexa\Platform\User\Domain\Contract\SignInConnectedMailerInterface;
use Semitexa\Platform\User\Domain\Model\PlatformUser;

/** One mail to the account's address, in the language it chose, else that of the page where it was connected. */
#[SatisfiesServiceContract(of: SignInConnectedMailerInterface::class)]
final class MailSignInConnectedMailer extends AccountMailer implements SignInConnectedMailerInterface
{
    public function sendConnected(PlatformUser $user, string $provider, ExternalIdentity $identity): void
    {
        // Not the name it goes by there: whoever connected it chose that, and it would be read here as this site's words.
        $params = ['provider' => $provider, 'who' => $identity->email];

        $this->send($user, 'sign-in-connected', $this->say($user, 'sign-in-connected.subject', $params), $this->say($user, 'sign-in-connected.body', $params));
    }
}
