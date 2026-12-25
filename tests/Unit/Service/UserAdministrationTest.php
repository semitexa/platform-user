<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Platform\User\Application\Service\UserAdministration;
use Semitexa\Platform\User\Auth\UserPrincipal;
use Semitexa\Platform\User\Domain\Enum\AccountRefusal;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Model\PlatformUser;

/**
 * One rule set for every screen that administers users: what a person sees
 * and what they may change is decided by who they are, never by the request.
 */
final class UserAdministrationTest extends TestCase
{
    #[Test]
    public function an_owner_sees_every_user_and_an_admin_only_their_sites_non_owners(): void
    {
        $owner = self::as('o', '', UserRole::Owner);
        $admin = self::as('a', 'museum', UserRole::Admin);

        self::assertTrue(UserAdministration::maySee($owner, 'admin', 'clinic'));
        self::assertTrue(UserAdministration::maySee($owner, 'owner', ''));
        self::assertTrue(UserAdministration::maySee($admin, 'member', 'museum'));
        self::assertFalse(UserAdministration::maySee($admin, 'member', 'clinic'));
        self::assertFalse(UserAdministration::maySee($admin, 'owner', 'museum'));
        self::assertFalse(UserAdministration::maySee(null, 'member', 'museum'));
    }

    #[Test]
    public function only_an_owner_or_an_admin_manages_users(): void
    {
        self::assertTrue(UserAdministration::mayManage(self::as('o', '', UserRole::Owner)));
        self::assertTrue(UserAdministration::mayManage(self::as('a', 'museum', UserRole::Admin)));
        self::assertFalse(UserAdministration::mayManage(self::as('e', 'museum', UserRole::Editor)));
        self::assertFalse(UserAdministration::mayManage(self::as('m', 'museum', UserRole::Member)));
        self::assertFalse(UserAdministration::mayManage(null));
    }

    #[Test]
    public function nobody_changes_their_own_role_or_status_but_may_rename_themselves(): void
    {
        $admin = self::as('a', 'museum', UserRole::Admin);
        $self = ['id' => 'a', 'role' => 'admin', 'status' => 'active', 'tenantId' => 'museum'];

        self::assertSame(['role' => AccountRefusal::OwnRoleAndStatus], UserAdministration::whyNot($admin, $self, 'editor', null));
        self::assertSame(['role' => 'Your own role and status are changed by another administrator, or with bin/semitexa.'], UserAdministration::refusal($admin, $self, null, 'disabled'));
        self::assertSame([], UserAdministration::refusal($admin, $self, 'admin', 'active'));
    }

    #[Test]
    public function an_admin_neither_raises_above_their_rank_nor_reaches_another_site(): void
    {
        $admin = self::as('a', 'museum', UserRole::Admin);
        $member = ['id' => 'm', 'role' => 'member', 'status' => 'active', 'tenantId' => 'museum'];

        self::assertSame([], UserAdministration::refusal($admin, $member, 'editor', 'disabled'));
        self::assertSame(['role' => 'You cannot give a role above your own.'], UserAdministration::refusal($admin, $member, 'owner', null));
        self::assertSame(
            ['role' => 'You do not administer this user.'],
            UserAdministration::refusal($admin, ['tenantId' => 'clinic'] + $member, 'editor', null),
        );
        self::assertSame(['role' => 'Only an owner or an admin changes users.'], UserAdministration::refusal(self::as('e', 'museum', UserRole::Editor), $member, 'editor', null));
        self::assertSame(['role' => AccountRefusal::NotAnAdministrator], UserAdministration::whyNot(null, $member, null, null));
    }

    #[Test]
    public function an_owner_belongs_to_no_site(): void
    {
        $owner = self::as('o', '', UserRole::Owner);

        self::assertSame(
            ['role' => 'An owner belongs to no site: make one with bin/semitexa user:add --role=owner.'],
            UserAdministration::refusal($owner, ['id' => 'm', 'role' => 'member', 'status' => 'active', 'tenantId' => 'cloud'], 'owner', null),
        );
        self::assertSame([], UserAdministration::refusal($owner, ['id' => 'm', 'role' => 'member', 'status' => 'active', 'tenantId' => 'cloud'], 'admin', 'disabled'));
        self::assertSame(['role' => 'An account of no site is an owner; to step one down, use bin/semitexa.'], UserAdministration::refusal($owner, ['id' => 'p', 'role' => 'owner', 'status' => 'active', 'tenantId' => ''], 'admin', null));
        // One that stayed bound to a site is above that site's admin, who does not see it at all.
        self::assertSame(['role' => 'You do not administer this user.'], UserAdministration::refusal(self::as('a', 'museum', UserRole::Admin), ['id' => 'p', 'role' => 'owner', 'status' => 'active', 'tenantId' => 'museum'], null, 'disabled'));
    }

    private static function as(string $id, string $site, UserRole $role): UserPrincipal
    {
        return new UserPrincipal(new PlatformUser(id: $id, email: $id . '@example.test', passwordHash: 'x', tenantId: $site, role: $role));
    }
}
