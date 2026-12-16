<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Domain\Enum;

/** What an account's security journal records. */
enum SecurityEventKind: string
{
    case SignedIn = 'signed_in';
    case LockedOut = 'locked_out';
    case PasswordChanged = 'password_changed';
    case PasswordReset = 'password_reset';
    case EmailVerified = 'email_verified';
    case SessionEnded = 'session_ended';
    case Disabled = 'disabled';
    case TokenIssued = 'token_issued';
    case TokenRevoked = 'token_revoked';
    case TokenFirstUsed = 'token_first_used';
}
