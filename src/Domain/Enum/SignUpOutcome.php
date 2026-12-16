<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Domain\Enum;

/** What a sign-up step did. */
enum SignUpOutcome: string
{
    /**
     * The form was taken. Said the same for a new address, a pending one, one
     * that already has an account and one over its mail limit: the answer must
     * not tell anyone which addresses have accounts.
     */
    case Accepted = 'accepted';

    /** The address is not one a mail can go to. */
    case InvalidEmail = 'invalid_email';

    /** The password was refused by the password rule. */
    case PasswordRejected = 'password_rejected';

    /** The link was followed with the password it was made for: the account is active. */
    case Verified = 'verified';

    /**
     * Unknown, expired, used or superseded by a later sign-up, or its account
     * is gone or no longer pending. Told apart nowhere.
     */
    case InvalidLink = 'invalid_link';

    /** The link is live but the password is not the one signed up with; the link still works. */
    case PasswordMismatch = 'password_mismatch';
}
