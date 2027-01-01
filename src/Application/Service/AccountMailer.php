<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Application\Service;

use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Mail\Domain\Contract\MailServiceInterface;
use Semitexa\Mail\Domain\Model\MailEnvelope;
use Semitexa\Mail\Domain\Model\MailRecipient;
use Semitexa\Platform\User\Domain\Contract\AccountLanguageInterface;
use Semitexa\Platform\User\Domain\Contract\ProductNameInterface;
use Semitexa\Platform\User\Domain\Model\PlatformUser;

/**
 * What every mail to an account has in common: it is addressed to the account, speaks its language, names the
 * service as its site does, and one that was not sent is an error.
 */
abstract class AccountMailer
{
    #[InjectAsReadonly]
    protected MailServiceInterface $mail;

    /** The product the mail speaks for; unset where built by hand, then it names none. */
    #[InjectAsReadonly(optional: true)]
    protected ProductNameInterface $productName;

    /** The language the account chose; unset without a shell that keeps one, then the mail speaks the other. */
    #[InjectAsReadonly(optional: true)]
    protected AccountLanguageInterface $languages;

    /**
     * @param string $key    of the text, without `mail.`; `{{at}}` in it is " at <service>", or nothing where the site names none
     * @param array<string, string|int> $params
     * @param string $otherwise the language for an account that chose none; '' is the request's
     */
    protected function say(PlatformUser $user, string $key, #[\SensitiveParameter] array $params = [], string $otherwise = ''): string
    {
        $language = $this->languageOf($user) ?: $otherwise;
        $name = isset($this->productName) ? ProductName::clean($this->productName->of(self::site($user))) : '';
        $at = $name === '' ? '' : AccountMailText::say('mail.at', ['service' => $name], $language);

        return AccountMailText::say('mail.' . $key, ['at' => $at] + $params, $language);
    }

    /** @throws \RuntimeException the mail was not taken, without what it says: it may carry a live link */
    protected function send(PlatformUser $user, string $mailKey, string $subject, #[\SensitiveParameter] string $text, bool $sensitive = false): void
    {
        $envelope = new MailEnvelope();
        // A live link is erased from the stored row once the mail is sent.
        $envelope->sensitive = $sensitive;
        $envelope->mailKey = 'platform-user.' . $mailKey;
        $envelope->tenantId = self::site($user);
        $envelope->to = [new MailRecipient($user->getEmail(), $user->getDisplayName() !== '' ? $user->getDisplayName() : null)];
        $envelope->subject = $subject;
        $envelope->textBody = $text;

        // MailService answers a failure (no mailer config, a queue that is down) with a status, not an
        // exception: thrown here, the service that asked logs it.
        $result = $this->mail->send($envelope);
        if (!$result->succeeded()) {
            throw new \RuntimeException(sprintf('The mail %s was not sent: %s %s', $envelope->mailKey, (string) $result->errorCode, (string) $result->errorMessage));
        }
    }

    private function languageOf(PlatformUser $user): string
    {
        try {
            return isset($this->languages) ? trim($this->languages->of($user)) : '';
        } catch (\Throwable) {
            return ''; // a mail never fails over its language
        }
    }

    private static function site(PlatformUser $user): ?string
    {
        return $user->getTenantId() !== '' ? $user->getTenantId() : null;
    }
}
