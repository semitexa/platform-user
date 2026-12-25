<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Tests\Unit\Domain;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Platform\User\Domain\Enum\AccountRefusal;

/** The values are what other packages word their own sentences by, the sentences what a person has read so far. */
final class AccountRefusalTest extends TestCase
{
    #[Test]
    public function each_refusal_keeps_its_value_and_its_sentence(): void
    {
        self::assertSame([
            'not_an_administrator' => 'Only an owner or an admin changes users.',
            'own_role_and_status' => 'Your own role and status are changed by another administrator, or with bin/semitexa.',
            'not_administered' => 'You do not administer this user.',
            'role_above_yours' => 'This user\'s role is above yours.',
            'gives_role_above_yours' => 'You cannot give a role above your own.',
            'owner_of_no_site' => 'An account of no site is an owner; to step one down, use bin/semitexa.',
            'owner_on_a_site' => 'An owner belongs to no site: make one with bin/semitexa user:add --role=owner.',
            'email_while_acting' => 'An email is not changed while signed in as a user.',
            'own_email' => 'Your own email is changed by another administrator, or with bin/semitexa user:email.',
            'not_an_email' => 'This is not an email address.',
            'email_not_confirmed' => 'This account has not confirmed its email yet: let them sign up again with the right one.',
            'email_taken' => 'Another account that signs in here already has this email.',
            'only_owners_act' => 'Only an owner signs in as a user.',
            'nobody_acts_as_an_owner' => 'Nobody signs in as an owner.',
            'user_not_active' => 'This user cannot sign in: the account is not active.',
            'user_of_no_site' => 'This user belongs to no site.',
            'no_reason' => 'Say why you sign in as this user.',
            'long_reason' => 'The reason is longer than 9 characters.',
            'minutes_not_offered' => 'Choose a time between 1 and 9 minutes.',
            'sign_in_again' => 'Sign in again first.',
            'no_such_user' => 'There is no such user.',
            'user_moved' => 'This user was moved to another site meanwhile.',
            'days_not_offered' => 'Choose 7, 30 days.',
            'agent_without_name' => 'Name the agent, in at most 9 characters.',
            'not_acting_any_more' => 'You are no longer signed in as this user.',
        ], array_combine(
            array_column(AccountRefusal::cases(), 'value'),
            array_map(static fn (AccountRefusal $why): string => $why->message(['max' => 9, 'days' => '7, 30']), AccountRefusal::cases()),
        ));
    }
}
