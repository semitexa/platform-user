<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Application\Service;

use Semitexa\Core\Attribute\Config;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Attribute\SatisfiesServiceContract;
use Semitexa\Mail\Domain\Contract\MailServiceInterface;
use Semitexa\Mail\Domain\Model\MailEnvelope;
use Semitexa\Mail\Domain\Model\MailRecipient;
use Semitexa\Platform\User\Domain\Contract\ProductNameInterface;
use Semitexa\Platform\User\Domain\Contract\SignUpMailerInterface;
use Semitexa\Platform\User\Domain\Model\PlatformUser;

/**
 * Sign-up mails through semitexa/mail, queued (the default send mode), so the
 * form answers in the same time whether a mail went or not.
 * `PLATFORM_USER_VERIFY_URL` is the confirmation page with `{token}` in it;
 * `PLATFORM_USER_SIGN_IN_URL` is where an existing account is pointed.
 */
#[SatisfiesServiceContract(of: SignUpMailerInterface::class)]
final class MailSignUpMailer implements SignUpMailerInterface
{
    #[InjectAsReadonly]
    protected MailServiceInterface $mail;

    #[Config(env: 'PLATFORM_USER_VERIFY_URL', default: '')]
    protected string $verifyUrl;

    #[Config(env: 'PLATFORM_USER_SIGN_IN_URL', default: '')]
    protected string $signInUrl;

    /** The product the mail speaks for; unset where built by hand, then it names none. */
    #[InjectAsReadonly(optional: true)]
    protected ProductNameInterface $productName;

    /** ' at <name>' when the account's site names its product, '' when it does not. */
    private function atProduct(PlatformUser $user): string
    {
        $name = isset($this->productName) ? EnvProductName::clean($this->productName->of($user->getTenantId() !== '' ? $user->getTenantId() : null)) : '';

        return $name === '' ? '' : ' at ' . $name;
    }

    public function isConfigured(): bool
    {
        return MailPasswordResetMailer::validTemplate($this->verifyUrl ?? '');
    }

    public function sendVerificationLink(
        PlatformUser $user,
        #[\SensitiveParameter] string $token,
        \DateTimeImmutable $expiresAt,
    ): void {
        if (!$this->isConfigured()) {
            throw new \LogicException('Sign-up has no confirmation page: set PLATFORM_USER_VERIFY_URL to an absolute URL with {token} in it.');
        }
        $link = str_replace('{token}', rawurlencode($token), $this->verifyUrl);
        $hours = max(1, intdiv($expiresAt->getTimestamp() - time() + 3599, 3600));

        $at = $this->atProduct($user);
        $envelope = $this->envelope($user, 'platform-user.sign-up', "Confirm your account{$at}");
        // The live link: erased from the stored row once the mail is sent.
        $envelope->sensitive = true;
        $envelope->textBody = "Someone signed up{$at} with this address.\n\n"
            . "To confirm it, open this link within {$hours} hours and enter the password you chose:\n{$link}\n\n"
            . "If it was not you, ignore this message: no account is made without it.\n";
        $this->send($envelope);
    }

    public function sendAlreadyRegistered(PlatformUser $user): void
    {
        $where = ($this->signInUrl ?? '') !== '' ? "\n\nSign in here: {$this->signInUrl}" : '';
        $at = $this->atProduct($user);
        $envelope = $this->envelope($user, 'platform-user.already-registered', "You already have an account{$at}");
        $envelope->textBody = "Someone tried to sign up{$at} with this address, which already has an account.\n"
            . "If it was you, sign in, or ask for a new password on the sign-in page if you forgot it.{$where}\n\n"
            . "If it was not you, ignore this message: nothing changed.\n";
        $this->send($envelope);
    }

    private function envelope(PlatformUser $user, string $key, string $subject): MailEnvelope
    {
        $envelope = new MailEnvelope();
        $envelope->mailKey = $key;
        $envelope->tenantId = $user->getTenantId() !== '' ? $user->getTenantId() : null;
        $envelope->to = [new MailRecipient($user->getEmail(), $user->getDisplayName() !== '' ? $user->getDisplayName() : null)];
        $envelope->subject = $subject;

        return $envelope;
    }

    private function send(MailEnvelope $envelope): void
    {
        $result = $this->mail->send($envelope);
        if (!$result->succeeded()) {
            throw new \RuntimeException(sprintf('The sign-up mail was not sent: %s %s', (string) $result->errorCode, (string) $result->errorMessage));
        }
    }
}
