<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Application\Service;

use Semitexa\Auth\Domain\Exception\ExternalSignInException;
use Semitexa\Auth\Domain\Model\ExternalIdentity;
use Semitexa\Core\Session\Attribute\SessionSegment;
use Semitexa\Platform\User\Domain\Model\WaitingExternalSignIn;

/**
 * What this browser's session has waiting for a proof, the last one only. Written and read by
 * {@see ExternalAccounts}.
 *
 * @internal
 */
#[SessionSegment('external-sign-in-waiting')]
final class WaitingExternalSignInSegment
{
    /** @var array<string, int|string|null> */
    private array $waiting = [];

    public static function of(WaitingExternalSignIn $waiting): self
    {
        $segment = new self();
        $segment->waiting = [
            'provider' => $waiting->identity->provider,
            'issuer' => $waiting->identity->issuer,
            'subject' => $waiting->identity->subject,
            'email' => $waiting->identity->email,
            'name' => $waiting->identity->name,
            'userId' => $waiting->userId,
            'since' => $waiting->since,
            'provenUnder' => $waiting->provenUnder,
        ];

        return $segment;
    }

    public function waiting(): ?WaitingExternalSignIn
    {
        $of = $this->waiting;
        $text = static fn (string $key): string => is_string($of[$key] ?? null) ? $of[$key] : '';
        if ($text('userId') === '') {
            return null;
        }
        try {
            // Verified when it was put here: an identity is not made without that.
            $identity = new ExternalIdentity($text('provider'), $text('issuer'), $text('subject'), $text('email'), true, $text('name'));
        } catch (ExternalSignInException) {
            return null;
        }

        return new WaitingExternalSignIn($identity, $text('userId'), (int) ($of['since'] ?? 0), is_int($of['provenUnder'] ?? null) ? $of['provenUnder'] : null);
    }

    /** @return array<string, int|string|null> session storage */
    public function getWaiting(): array
    {
        return $this->waiting;
    }

    /** @param array<string, int|string|null> $waiting session storage */
    public function setWaiting(array $waiting): void
    {
        $this->waiting = $waiting;
    }
}
