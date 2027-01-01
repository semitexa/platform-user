<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Application\Service;

use Semitexa\Core\Attribute\Config;
use Semitexa\Core\Attribute\SatisfiesServiceContract;
use Semitexa\Locale\Context\LocaleContextStore;
use Semitexa\Platform\User\Domain\Contract\EmailChangeMailerInterface;
use Semitexa\Platform\User\Domain\Model\PlatformUser;

/**
 * Both mails carry no link that does anything. The old mailbox is told where the account went only as far as
 * its owner needs to recognise it: it may be somebody else's by now. In the language the account chose, else
 * the site's own: the request is that of whoever made the change.
 */
#[SatisfiesServiceContract(of: EmailChangeMailerInterface::class)]
final class MailEmailChangeMailer extends AccountMailer implements EmailChangeMailerInterface
{
    #[Config(env: 'PLATFORM_USER_SIGN_IN_URL', default: '')]
    protected string $signInUrl;

    public function sendAddressChanged(PlatformUser $before, PlatformUser $now): void
    {
        $site = LocaleContextStore::getDefaultLocale();
        $where = ($this->signInUrl ?? '') !== '' ? $this->say($now, 'already-registered.where', ['link' => $this->signInUrl], $site) : '';
        $failure = null;
        foreach ([
            [$before, 'email-changed.body-old', ['address' => self::masked($now->getEmail())]],
            [$now, 'email-changed.body-new', ['where' => $where]],
        ] as [$to, $body, $params]) {
            try {
                $this->send($to, 'email-changed', $this->say($to, 'email-changed.subject', [], $site), $this->say($to, $body, $params, $site));
            } catch (\Throwable $e) {
                $failure ??= $e; // one mailbox that cannot be written to does not keep the other from being told
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /** 'a***@clinic.test' */
    private static function masked(string $email): string
    {
        [$name, $domain] = explode('@', $email, 2) + [1 => ''];

        return mb_substr($name, 0, 1) . '***@' . $domain;
    }
}
