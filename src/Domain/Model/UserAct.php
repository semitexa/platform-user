<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Domain\Model;

/** One time an owner acted as a user: who, as whom, on which site, why and until when. */
final readonly class UserAct
{
    public function __construct(
        /** Shown in lists and ended by; it opens nothing. */
        public string $id,
        public string $actorId,
        public string $targetId,
        public string $tenantId,
        public string $reason,
        public \DateTimeImmutable $startedAt,
        /** The act is over at this moment even when nobody ends it. */
        public \DateTimeImmutable $endsAt,
        public ?\DateTimeImmutable $endedAt = null,
        public ?string $endedReason = null,
        /** An agent's own (ActingAsUser::startForAgent()): no session is in it, and it outlives the owner's. */
        public bool $forAgent = false,
    ) {}

    public function isOver(\DateTimeImmutable $now): bool
    {
        return $this->endedAt !== null || $this->endsAt <= $now;
    }
}
