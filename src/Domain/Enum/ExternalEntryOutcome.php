<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Domain\Enum;

/** What came of somebody an outside provider vouches for ({@see \Semitexa\Platform\User\Application\Service\ExternalAccounts}). */
enum ExternalEntryOutcome: string
{
    /** Let them in: it is their account, connected before. */
    case SignedIn = 'signed-in';

    /** Let them in: an account was made for them, without a password. */
    case Registered = 'registered';

    /** Connected now, and proven to be theirs: let them in. */
    case Connected = 'connected';

    /** An account has this address. It is connected once they show that it is theirs: send them to the page that asks. */
    case ToConfirm = 'to-confirm';

    /** The proof is missing or wrong; what waits still does. */
    case NotProven = 'not-proven';

    /** Nothing waits for a proof here any more: to be begun again. */
    case Expired = 'expired';

    /** Nobody here has this address, and the site takes no sign-ups. */
    case NoAccount = 'no-account';

    /** The account is switched off, or several answer and none can be told to be theirs. */
    case NotLetIn = 'not-let-in';

    /** It is connected to another account here. */
    case Taken = 'taken';

    /** Another request did the same at the same moment: signing in again finds what it made. */
    case TryAgain = 'try-again';
}
