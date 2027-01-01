<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Domain\Model;

use Semitexa\Platform\User\Domain\Enum\AuthFailure;
use Semitexa\Platform\User\Domain\Enum\ExternalEntryOutcome;

/** The answer of {@see \Semitexa\Platform\User\Application\Service\ExternalAccounts}, with the account it is about. */
final readonly class ExternalEntry
{
    public function __construct(
        public ExternalEntryOutcome $outcome,
        public ?PlatformUser $user = null,
        /** Why the password did not prove it; for the page's log and its limits, as {@see AuthFailure} says. */
        public ?AuthFailure $failure = null,
    ) {}

    /** The account to sign in now, or null: every other outcome signs nobody in. */
    public function letIn(): ?PlatformUser
    {
        return in_array($this->outcome, [ExternalEntryOutcome::SignedIn, ExternalEntryOutcome::Registered, ExternalEntryOutcome::Connected], true) ? $this->user : null;
    }
}
