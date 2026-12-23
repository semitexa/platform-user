<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Domain\Model;

use Semitexa\Platform\User\Domain\Enum\SignInState;

/** What ActingAsUser found: the act with both its accounts as stored now, only when it is Live. */
final readonly class ActCheck
{
    private function __construct(
        public SignInState $state,
        public ?UserAct $act = null,
        public ?PlatformUser $actor = null,
        public ?PlatformUser $target = null,
    ) {}

    public static function live(UserAct $act, PlatformUser $actor, PlatformUser $target): self
    {
        return new self(SignInState::Live, $act, $actor, $target);
    }

    public static function none(): self
    {
        return new self(SignInState::None);
    }

    public static function unavailable(): self
    {
        return new self(SignInState::Unavailable);
    }
}
