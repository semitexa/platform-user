<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Domain\Model;

use Semitexa\Auth\Domain\Model\ExternalIdentity;

/** A provider's account that is to be connected to one here, once it is shown to be the same person's. */
final readonly class WaitingExternalSignIn
{
    public function __construct(
        public ExternalIdentity $identity,
        public string $userId,
        public int $since,
        /**
         * The account's credential version when somebody signed in to it in this browser since this began to wait;
         * null while nobody has. A password set after that takes the proof back.
         */
        public ?int $provenUnder = null,
    ) {}
}
