<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Domain\Model;

/** A live session of an account, as its own list shows it. */
final readonly class SignIn
{
    public function __construct(
        /** The random id the list ends it by; never the session's handle. */
        public string $id,
        public \DateTimeImmutable $startedAt,
        public \DateTimeImmutable $lastSeenAt,
        public string $client,
        /** The session the list is shown in. */
        public bool $current,
    ) {}
}
