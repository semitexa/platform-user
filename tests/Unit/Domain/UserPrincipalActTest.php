<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Tests\Unit\Domain;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Platform\User\Auth\UserPrincipal;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Semitexa\Platform\User\Domain\Model\UserAct;

final class UserPrincipalActTest extends TestCase
{
    /** The user is who the request is for; the act says an owner is behind it. */
    #[Test]
    public function an_owner_acting_as_a_user_is_that_user_with_the_act_beside(): void
    {
        $user = new PlatformUser(id: 'u1', email: 'member@clinic.test', passwordHash: 'h', tenantId: 'clinic');
        $now = new \DateTimeImmutable('2026-12-23 09:00:00');
        $act = new UserAct('a1', 'owner', 'u1', 'clinic', 'support', $now, $now->modify('+1 hour'));

        $acted = new UserPrincipal($user, $act);
        self::assertTrue($acted->isActedAs());
        self::assertSame('a1', $acted->act?->id);
        self::assertSame(['u1', 'clinic', false], [$acted->getId(), $acted->getTenantId(), $acted->isOwner()]);
        self::assertFalse((new UserPrincipal($user))->isActedAs());
    }
}
