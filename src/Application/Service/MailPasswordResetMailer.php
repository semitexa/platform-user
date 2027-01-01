<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Application\Service;

use Semitexa\Core\Attribute\Config;
use Semitexa\Core\Attribute\SatisfiesServiceContract;
use Semitexa\Platform\User\Domain\Contract\PasswordResetMailerInterface;
use Semitexa\Platform\User\Domain\Model\PlatformUser;

/**
 * The reset link by mail (semitexa/mail), once PLATFORM_USER_RESET_URL says
 * where the link points: a URL with `{token}` in it, such as
 * `https://example.com/reset-password?token={token}`. The site's address comes
 * from there, never from the request's Host header, which the asker controls.
 * Without it, PasswordResetService refuses every request, as before. In the language the
 * account chose, else the one the request speaks.
 *
 * One address for every site: a multi-site install whose sites live on
 * different hosts binds its own PasswordResetMailerInterface.
 */
#[SatisfiesServiceContract(of: PasswordResetMailerInterface::class)]
final class MailPasswordResetMailer extends AccountMailer implements PasswordResetMailerInterface
{
    #[Config(env: 'PLATFORM_USER_RESET_URL', default: '')]
    protected string $resetUrl;

    public function isConfigured(): bool
    {
        return self::validTemplate($this->resetUrl ?? '');
    }

    public function sendResetLink(
        PlatformUser $user,
        #[\SensitiveParameter] string $token,
        \DateTimeImmutable $expiresAt,
    ): void {
        if (!$this->isConfigured()) {
            throw UnconfiguredPasswordResetMailer::refusal();
        }
        $link = str_replace('{token}', rawurlencode($token), $this->resetUrl);
        $minutes = max(1, intdiv($expiresAt->getTimestamp() - time() + 59, 60));

        $this->send(
            $user,
            'password-reset',
            $this->say($user, 'password-reset.subject'),
            $this->say($user, 'password-reset.body', ['minutes' => $minutes, 'link' => $link]),
            sensitive: true,
        );
    }

    /** An absolute http(s) URL with `{token}` in it. */
    public static function validTemplate(string $template): bool
    {
        return str_contains($template, '{token}')
            && preg_match('#^https?://[^/?\#\s]+#i', $template) === 1;
    }
}
