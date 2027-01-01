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
    /** Its address was changed: from, to, and by whom (AccountEmail). */
    case EmailChanged = 'email_changed';
    case SessionEnded = 'session_ended';
    case Disabled = 'disabled';
    case TokenIssued = 'token_issued';
    case TokenRevoked = 'token_revoked';
    case TokenFirstUsed = 'token_first_used';
    /** On the owner's own journal: they signed in as a user (ActingAsUser). */
    case ActedAsUser = 'acted_as_user';
    /** On the user's journal: an owner signed in as them. */
    case OwnerSignedInAs = 'owner_signed_in_as';
    /** On the owner's own journal: they let an agent of theirs work as a user. */
    case AgentConnected = 'agent_connected_as_user';
    /** On the user's journal: an owner let an agent work as them. */
    case OwnerConnectedAgent = 'owner_connected_an_agent';
    /** They changed how this server reaches an AI provider: `did` (added, changed, key_changed, used, removed), `name` and `provider`, never the key. */
    case ModelConnection = 'model_connection';
    /** An account of an outside provider signs them in from now on, or no more: `provider`, `name` and `address`. */
    case ExternalSignInConnected = 'external_sign_in_connected';
    case ExternalSignInDisconnected = 'external_sign_in_disconnected';
}
