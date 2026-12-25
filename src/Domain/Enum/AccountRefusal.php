<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Domain\Enum;

/**
 * Why an account is not changed, or nobody works as its user.
 *
 * message() is the sentence for the person who asked, in English. A screen in another language has
 * its own sentence for each case, by its value.
 */
enum AccountRefusal: string
{
    /** UserAdministration: a name, a role or a status. */
    case NotAnAdministrator = 'not_an_administrator';
    case OwnRoleAndStatus = 'own_role_and_status';
    case NotAdministered = 'not_administered';
    case RoleAboveYours = 'role_above_yours';
    case GivesRoleAboveYours = 'gives_role_above_yours';
    case OwnerOfNoSite = 'owner_of_no_site';
    case OwnerOnASite = 'owner_on_a_site';

    /** AccountEmail. */
    case EmailWhileActing = 'email_while_acting';
    case OwnEmail = 'own_email';
    case NotAnEmail = 'not_an_email';
    case EmailNotConfirmed = 'email_not_confirmed';
    case EmailTaken = 'email_taken';

    /** ActingAsUser. */
    case OnlyOwnersAct = 'only_owners_act';
    case NobodyActsAsAnOwner = 'nobody_acts_as_an_owner';
    case UserNotActive = 'user_not_active';
    case UserOfNoSite = 'user_of_no_site';
    case NoReason = 'no_reason';
    /** Names {max}. */
    case LongReason = 'long_reason';
    /** Names {max}. */
    case MinutesNotOffered = 'minutes_not_offered';
    case SignInAgain = 'sign_in_again';
    case NoSuchUser = 'no_such_user';
    case UserMoved = 'user_moved';
    /** Names {days}. */
    case DaysNotOffered = 'days_not_offered';
    /** Names {max}. */
    case AgentWithoutName = 'agent_without_name';
    case NotActingAnyMore = 'not_acting_any_more';

    /** @param array<string, int|string> $params what the sentence names in braces, as its exception carries it */
    public function message(array $params = []): string
    {
        $said = [];
        foreach ($params as $name => $value) {
            $said['{' . $name . '}'] = (string) $value;
        }

        return strtr(match ($this) {
            self::NotAnAdministrator => 'Only an owner or an admin changes users.',
            self::OwnRoleAndStatus => 'Your own role and status are changed by another administrator, or with bin/semitexa.',
            self::NotAdministered => 'You do not administer this user.',
            self::RoleAboveYours => 'This user\'s role is above yours.',
            self::GivesRoleAboveYours => 'You cannot give a role above your own.',
            self::OwnerOfNoSite => 'An account of no site is an owner; to step one down, use bin/semitexa.',
            self::OwnerOnASite => 'An owner belongs to no site: make one with bin/semitexa user:add --role=owner.',
            self::EmailWhileActing => 'An email is not changed while signed in as a user.',
            self::OwnEmail => 'Your own email is changed by another administrator, or with bin/semitexa user:email.',
            self::NotAnEmail => 'This is not an email address.',
            self::EmailNotConfirmed => 'This account has not confirmed its email yet: let them sign up again with the right one.',
            self::EmailTaken => 'Another account that signs in here already has this email.',
            self::OnlyOwnersAct => 'Only an owner signs in as a user.',
            self::NobodyActsAsAnOwner => 'Nobody signs in as an owner.',
            self::UserNotActive => 'This user cannot sign in: the account is not active.',
            self::UserOfNoSite => 'This user belongs to no site.',
            self::NoReason => 'Say why you sign in as this user.',
            self::LongReason => 'The reason is longer than {max} characters.',
            self::MinutesNotOffered => 'Choose a time between 1 and {max} minutes.',
            self::SignInAgain => 'Sign in again first.',
            self::NoSuchUser => 'There is no such user.',
            self::UserMoved => 'This user was moved to another site meanwhile.',
            self::DaysNotOffered => 'Choose {days} days.',
            self::AgentWithoutName => 'Name the agent, in at most {max} characters.',
            self::NotActingAnyMore => 'You are no longer signed in as this user.',
        }, $said);
    }
}
