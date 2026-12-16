<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Domain\Model;

use Semitexa\Platform\User\Domain\Enum\SecurityEventKind;

/** One entry of an account's security journal, as the account reads it. */
final readonly class SecurityEvent
{
    /** @param array<string, scalar|null> $detail */
    public function __construct(
        public SecurityEventKind $kind,
        public \DateTimeImmutable $at,
        public string $client,
        public array $detail,
    ) {}
}
