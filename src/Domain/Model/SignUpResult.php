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
    ) {}

    public static function of(SignUpOutcome $outcome): self
    {
        return new self($outcome);
    }

    public static function passwordRejected(string $problem): self
    {
        return new self(SignUpOutcome::PasswordRejected, $problem);
    }

    public function succeeded(): bool
    {
        return in_array($this->outcome, [SignUpOutcome::Accepted, SignUpOutcome::Verified], true);
    }
}
