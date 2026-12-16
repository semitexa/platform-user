<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Application\Service\Uuid7;
use Semitexa\Orm\Exception\ConstraintViolationException;
use Semitexa\Orm\OrmManager;
use Semitexa\Platform\User\Application\Db\MySQL\Repository\PlatformUserRepository;
use Semitexa\Platform\User\Application\Service\PendingSignUpReaper;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Enum\UserStatus;
use Semitexa\Platform\User\Domain\Model\PlatformUser;

/**
 * A sign-up never confirmed is deleted after a week, freeing the address; a
 * younger pending account and an active one stay (tk-osbase-self-registration).
 * On the orm:sync'ed platform_user table, under a tenant of its own; skipped
 * without MySQL.
 */
final class PendingSignUpReaperMySqlTest extends TestCase
{
    private OrmManager $orm;
    private PlatformUserRepository $users;
    private string $tenant;

    protected function setUp(): void
    {
        try {
            $this->orm = new OrmManager();
            $why = $this->orm->getDriver() !== 'mysql' ? 'not MySQL' : null;
            $this->orm->getAdapter()->query('SELECT status, created_at FROM platform_user LIMIT 0');
        } catch (\Throwable $e) {
            $why = 'MySQL or the synced platform_user table unavailable: ' . $e->getMessage();
        }
        if ($why !== null) {
            if (isset($this->orm)) {
                $this->orm->shutdown();
            }
            self::markTestSkipped($why);
        }

        $this->users = new PlatformUserRepository();
        (new \ReflectionProperty($this->users, 'orm'))->setValue($this->users, $this->orm);
        $this->tenant = 'test-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        if (isset($this->users)) {
            $this->orm->getAdapter()->execute('DELETE FROM platform_user WHERE tenant_id LIKE :t', ['t' => $this->tenant . '%']);
            $this->orm->shutdown();
        }
    }

    #[Test]
    public function a_week_old_sign_up_is_deleted_and_nothing_else(): void
    {
        $now = new \DateTimeImmutable('2026-12-16 12:00:00');
        $old = $this->add('old@example.test', UserStatus::Pending, $now->modify('-8 days'));
        $young = $this->add('young@example.test', UserStatus::Pending, $now->modify('-6 days'));
        $active = $this->add('active@example.test', UserStatus::Active, $now->modify('-30 days'));

        $reaper = new PendingSignUpReaper();
        (new \ReflectionProperty($reaper, 'orm'))->setValue($reaper, $this->orm);
        (new \ReflectionProperty($reaper, 'users'))->setValue($reaper, $this->users);

        self::assertGreaterThanOrEqual(1, $reaper->reap($now));
        self::assertNull($this->users->findById($old));
        self::assertNotNull($this->users->findById($young));
        self::assertNotNull($this->users->findById($active));
    }

    /** A stranger's pending row under an address does not hide its account from a lookup with no site (Fable, platform-user#19). */
    #[Test]
    public function a_pending_sign_up_does_not_make_an_address_ambiguous(): void
    {
        $email = 'shared-' . bin2hex(random_bytes(4)) . '@example.test';
        $account = $this->add($email, UserStatus::Active, new \DateTimeImmutable());
        $this->add($email, UserStatus::Pending, new \DateTimeImmutable(), $this->tenant . '-other');

        self::assertSame($account, $this->users->findByEmail($email)?->getId());
        $this->add($email, UserStatus::Active, new \DateTimeImmutable(), $this->tenant . '-third');
        self::assertNull($this->users->findByEmail($email), 'two accounts are still ambiguous');
    }

    /** Two sign-ups of one address on one site: the unique key refuses the second row with the exception SignUpService backs out on. */
    #[Test]
    public function the_unique_key_refuses_a_second_row_for_an_address_on_a_site(): void
    {
        $email = 'twice-' . bin2hex(random_bytes(4)) . '@example.test';
        $this->add($email, UserStatus::Pending, new \DateTimeImmutable());

        $this->expectException(ConstraintViolationException::class);
        $this->add($email, UserStatus::Pending, new \DateTimeImmutable());
    }

    private function add(string $email, UserStatus $status, \DateTimeImmutable $createdAt, ?string $tenant = null): string
    {
        $id = Uuid7::generate();
        $this->users->save(new PlatformUser(
            id: $id,
            email: $email,
            passwordHash: 'x',
            tenantId: $tenant ?? $this->tenant,
            role: UserRole::Member,
            status: $status,
            createdAt: $createdAt,
        ));

        return $id;
    }
}
