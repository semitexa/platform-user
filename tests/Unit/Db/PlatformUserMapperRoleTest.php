<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Tests\Unit\Db;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Platform\User\Application\Db\MySQL\Mapper\PlatformUserMapper;
use Semitexa\Platform\User\Application\Db\MySQL\Model\PlatformUserResourceModel;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Model\PlatformUser;

final class PlatformUserMapperRoleTest extends TestCase
{
    /**
     * The fallback is the least privileged reading: before members existed it
     * was an editor, which opens every content surface of the console.
     */
    #[Test]
    public function a_stored_role_the_enum_does_not_know_reads_as_a_member(): void
    {
        self::assertSame(UserRole::Member, $this->read('superuser')->getRole());
        self::assertFalse($this->read('superuser')->getRole()->isStaff());
    }

    #[Test]
    public function a_stored_member_reads_as_a_member_and_staff_roles_as_themselves(): void
    {
        foreach (UserRole::cases() as $role) {
            self::assertSame($role, $this->read($role->value)->getRole());
        }
        self::assertSame(['owner', 'admin', 'editor'], array_values(array_map(
            static fn (UserRole $r): string => $r->value,
            array_filter(UserRole::cases(), static fn (UserRole $r): bool => $r->isStaff()),
        )));
    }

    private function read(string $role): PlatformUser
    {
        $user = (new PlatformUserMapper())->toDomain(new PlatformUserResourceModel(
            id: 'u-1',
            email: 'a@example.test',
            passwordHash: 'x',
            displayName: 'A',
            tenantId: 't-1',
            role: $role,
            status: 'active',
            createdAt: new \DateTimeImmutable('2026-12-15'),
            updatedAt: null,
            lastLoginAt: null,
            failedAttempts: 0,
            lockedUntil: null,
        ));
        self::assertInstanceOf(PlatformUser::class, $user);

        return $user;
    }
}
