<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Domain\Enum;

/**
 * What SignInRegistry::check() found. Unavailable is not None: when the
 * sessions table cannot be read the request is refused, but the session is
 * kept, so one database blip does not sign everybody out for good.
 */
enum SignInState
{
    case Live;
    case None;
    case Unavailable;
}
