<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Domain\Exception;

use Semitexa\Platform\User\Domain\Enum\AccountRefusal;

/** The account's email may not become this one; the message says why, for whoever asked to read. */
final class EmailChangeRefusedException extends \DomainException
{
    public function __construct(public readonly AccountRefusal $why)
    {
        parent::__construct($why->message());
    }
}
