<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Tests\Unit\Service;

require_once __DIR__ . '/../Pipeline/GateHarness.php';

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Tenant\DefaultTenantContext;
use Semitexa\Core\Tool\AppAccessSubject;
use Semitexa\Platform\User\Application\Service\AppAccessSubjects;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Tests\Unit\Pipeline\GateForeignPrincipal;
use Semitexa\Platform\User\Tests\Unit\Pipeline\GateHarness;
use Semitexa\Platform\User\Tests\Unit\Pipeline\GateNamingPrincipal;
use Semitexa\Platform\User\Tests\Unit\Pipeline\GatePersonalToken;

/** tk-app-access-gate: who a request's principal is to the app rule. */
final class AppAccessSubjectsTest extends TestCase
{
    #[Test]
    public function nobody_signed_in_is_a_guest(): void
    {
        self::assertSame(['', false, null], self::shape(AppAccessSubjects::of(null, 'site-a', GateHarness::tenant('site-a'))));
    }

    #[Test]
    public function owner_is_owner_on_every_site(): void
    {
        $owner = GateHarness::user(GateHarness::OWNER, UserRole::Owner, '');

        self::assertSame([GateHarness::OWNER, true, null], self::shape(AppAccessSubjects::of($owner, 'site-b', GateHarness::tenant('site-b'))));
        self::assertSame([GateHarness::OWNER, true, null], self::shape(AppAccessSubjects::of($owner, '', new DefaultTenantContext())));
        self::assertSame([GateHarness::OWNER, true, null], self::shape(AppAccessSubjects::of($owner, null, null)), 'a lost site too');
    }

    #[Test]
    public function admin_administers_only_the_site_of_the_request(): void
    {
        $admin = GateHarness::user(GateHarness::ADMIN_A, UserRole::Admin, 'site-a');

        $subject = AppAccessSubjects::of($admin, 'site-a', GateHarness::tenant('site-a'));
        self::assertSame([GateHarness::ADMIN_A, false, 'site-a'], self::shape($subject));
        self::assertTrue($subject->administers('site-a'));
        self::assertFalse($subject->administers('site-b'));

        self::assertSame([GateHarness::ADMIN_A, false, ''], self::shape(AppAccessSubjects::of($admin, '', null)), 'without tenancy the one site is theirs');
    }

    #[Test]
    public function admin_of_another_site_is_an_ordinary_account(): void
    {
        $admin = GateHarness::user(GateHarness::ADMIN_A, UserRole::Admin, 'site-a');

        self::assertSame([GateHarness::ADMIN_A, false, null], self::shape(AppAccessSubjects::of($admin, 'site-b', GateHarness::tenant('site-b'))));
        self::assertSame([GateHarness::ADMIN_A, false, null], self::shape(AppAccessSubjects::of($admin, '', new DefaultTenantContext())), 'the root site is not theirs');
        self::assertSame([GateHarness::ADMIN_A, false, null], self::shape(AppAccessSubjects::of($admin, null, null)), 'a lost site is nobody\'s');
    }

    #[Test]
    public function editor_and_member_are_ordinary_accounts(): void
    {
        foreach ([[GateHarness::EDITOR_A, UserRole::Editor], [GateHarness::MEMBER_A, UserRole::Member]] as [$id, $role]) {
            self::assertSame([$id, false, null], self::shape(AppAccessSubjects::of(GateHarness::user($id, $role, 'site-a'), 'site-a', GateHarness::tenant('site-a'))));
        }
    }

    #[Test]
    public function personal_token_is_its_account_never_owner_or_admin(): void
    {
        // The token of the owner's own account, and it says it is the owner.
        $token = new GatePersonalToken(GateHarness::OWNER);

        self::assertSame([GateHarness::OWNER, false, null], self::shape(AppAccessSubjects::of($token, 'site-a', GateHarness::tenant('site-a'))));
        self::assertSame([GateHarness::OWNER, false, null], self::shape(AppAccessSubjects::of($token, '', null)));
    }

    #[Test]
    public function unknown_principal_is_a_guest(): void
    {
        self::assertSame(['', false, null], self::shape(AppAccessSubjects::of(new GateForeignPrincipal(), '', null)));
    }

    #[Test]
    public function principal_that_names_its_subject_is_believed(): void
    {
        $principal = new GateNamingPrincipal();

        self::assertSame(['', false, 'site-a'], self::shape(AppAccessSubjects::of($principal, 'site-a', GateHarness::tenant('site-a'))));
        self::assertSame(['', false, null], self::shape(AppAccessSubjects::of($principal, null, null)));
        self::assertSame(['site-a', null], $principal->asked, 'it is asked about the site of the request');
    }

    /** @return array{string, bool, ?string} */
    private static function shape(AppAccessSubject $subject): array
    {
        return [$subject->accountId, $subject->owner, $subject->adminOf];
    }
}
