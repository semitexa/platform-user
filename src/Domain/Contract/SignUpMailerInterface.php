<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Domain\Contract;

use Semitexa\Platform\User\Domain\Model\PlatformUser;

/**
 * The mails of self sign-up. Bound by MailSignUpMailer by default; a project
 * binds its own with #[SatisfiesServiceContract] for its own wording.
 */
interface SignUpMailerInterface
{
    /** Whether a mail can be sent at all: registration cannot be opened without it. */
    public function isConfigured(): bool;

    /**
     * The link that confirms the address of a pending account. In the browser the person signed up in it asks for
     * nothing more, when the page gave it a secret ({@see \Semitexa\Platform\User\Application\Service\SignUpService::register()});
     * elsewhere it asks for the password signed up with. The text has to say so.
     */
    public function sendVerificationLink(
        PlatformUser $user,
        #[\SensitiveParameter] string $token,
        \DateTimeImmutable $expiresAt,
    ): void;

    /** Someone signed up with an address that already has an account: no link, a pointer to sign in or reset. */
    public function sendAlreadyRegistered(PlatformUser $user): void;
}
