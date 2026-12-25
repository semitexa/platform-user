<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Domain\Exception;

use Semitexa\Platform\User\Domain\Enum\AccountRefusal;

/** An owner may not act as this user, or not like this; the message says why, for the owner to read. */
final class ActRefusedException extends \DomainException
{
    /** @param array<string, int|string> $params what the sentence names, for whoever says it in other words */
    public function __construct(public readonly AccountRefusal $why, public readonly array $params = [])
    {
        parent::__construct($why->message($params));
    }
}
