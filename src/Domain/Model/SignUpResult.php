<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Domain\Model;

use Semitexa\Platform\User\Domain\Enum\SignUpOutcome;

/** The answer of a sign-up step ({@see \Semitexa\Platform\User\Application\Service\SignUpService}). */
final readonly class SignUpResult
{
    private function __construct(
        public SignUpOutcome $outcome,
        /** Why the password was refused, fit to show beside the field. */
        public ?string $passwordProblem = null,
        /** The account a link made active, as it is stored now, so the page can sign the person in; null when it could not be read. */
        public ?PlatformUser $user = null,
    ) {}

    public static function of(SignUpOutcome $outcome): self
    {
        return new self($outcome);
    }

    public static function passwordRejected(string $problem): self
    {
        return new self(SignUpOutcome::PasswordRejected, $problem);
    }

    public static function verified(?PlatformUser $user): self
    {
        return new self(SignUpOutcome::Verified, user: $user);
    }

    public function succeeded(): bool
    {
        return in_array($this->outcome, [SignUpOutcome::Accepted, SignUpOutcome::Verified], true);
    }
}
