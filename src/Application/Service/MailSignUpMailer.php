<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Application\Service;

use Semitexa\Core\Attribute\Config;
use Semitexa\Core\Attribute\SatisfiesServiceContract;
use Semitexa\Platform\User\Domain\Contract\SignUpMailerInterface;
use Semitexa\Platform\User\Domain\Model\PlatformUser;

/**
 * Sign-up mails through semitexa/mail, queued (the default send mode), so the
 * form answers in the same time whether a mail went or not. In the language
 * the account chose, where it has chosen one, else the one the request speaks.
 * `PLATFORM_USER_VERIFY_URL` is the confirmation page with `{token}` in it;
 * `PLATFORM_USER_SIGN_IN_URL` is where an existing account is pointed.
 */
#[SatisfiesServiceContract(of: SignUpMailerInterface::class)]
final class MailSignUpMailer extends AccountMailer implements SignUpMailerInterface
{
    #[Config(env: 'PLATFORM_USER_VERIFY_URL', default: '')]
    protected string $verifyUrl;

    #[Config(env: 'PLATFORM_USER_SIGN_IN_URL', default: '')]
    protected string $signInUrl;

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

        $body = EmailVerificationTokenStore::isBound($token) ? 'sign-up.body-same-browser' : 'sign-up.body';
        $this->send(
            $user,
            'sign-up',
            $this->say($user, 'sign-up.subject'),
            $this->say($user, $body, ['hours' => $hours, 'link' => $link]),
            sensitive: true,
        );
    }

    public function sendAlreadyRegistered(PlatformUser $user): void
    {
        $where = ($this->signInUrl ?? '') !== '' ? $this->say($user, 'already-registered.where', ['link' => $this->signInUrl]) : '';
        $this->send(
            $user,
            'already-registered',
            $this->say($user, 'already-registered.subject'),
            $this->say($user, 'already-registered.body', ['where' => $where]),
        );
    }
}
