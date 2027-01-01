<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Domain\Event;

use Semitexa\Core\Attribute\AsEvent;

/**
 * A person who signed up followed their link and confirmed their password, or
 * came through an outside provider that has verified their address: the
 * account is active now. Dispatched once per account, so a product can
 * provision what a new member needs.
 */
#[AsEvent]
final readonly class MemberVerified
{
    public function __construct(
        public string $userId,
        public string $tenantId,
    ) {}
}
