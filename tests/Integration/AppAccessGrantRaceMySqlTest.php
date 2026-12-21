<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Tests\Integration;

require_once __DIR__ . '/../Unit/Pipeline/GateHarness.php';

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Tool\AppAccessSubject;
use Semitexa\Orm\OrmManager;
use Semitexa\Platform\User\Application\Db\MySQL\Repository\PlatformUserRepository;
use Semitexa\Platform\User\Application\Service\AppAccessStore;
use Semitexa\Platform\User\Application\Service\RoleStore;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Exception\AppAccessRefusedException;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Semitexa\Platform\User\Tests\Unit\Pipeline\GateHarness;

/**
 * Review, platform-user#28: a grant to an account or a role deleted between the check and the insert
 * stayed behind it. On the orm:sync'ed tables, under a tenant of its own.
 */
final class AppAccessGrantRaceMySqlTest extends TestCase
{
    private OrmManager $orm;
    private PlatformUserRepository $users;
    private AppAccessStore $store;
    private RoleStore $roles;
    private string $tenant;
    private \Closure $restoreProcessState;

    protected function setUp(): void
    {
        $this->restoreProcessState = GateHarness::processState();
        $this->orm = new OrmManager();
        self::assertSame('mysql', $this->orm->getDriver(), 'bin/semitexa test:run runs on MySQL');
        $this->tenant = 'test-' . bin2hex(random_bytes(6));
        $this->users = new PlatformUserRepository();
        (new \ReflectionProperty($this->users, 'orm'))->setValue($this->users, $this->orm);
        $this->store = $this->store($this->users);
        $this->roles = new RoleStore();
        (new \ReflectionProperty(RoleStore::class, 'orm'))->setValue($this->roles, $this->orm);
        (new \ReflectionProperty(RoleStore::class, 'appAccess'))->setValue($this->roles, $this->store);
    }

    protected function tearDown(): void
    {
        foreach (['platform_user', 'platform_role', 'platform_app_grant', 'platform_app_access_event'] as $table) {
            $this->orm->getAdapter()->execute("DELETE FROM {$table} WHERE tenant_id = :t", ['t' => $this->tenant]);
        }
        $this->orm->shutdown();
        ($this->restoreProcessState)();
    }

    #[Test]
    public function an_account_deleted_after_the_check_is_granted_nothing(): void
    {
        $this->users->save(new PlatformUser(id: '', email: 'gone@example.test', passwordHash: 'x', tenantId: $this->tenant, role: UserRole::Editor));
        $user = $this->users->findByEmail('gone@example.test', $this->tenant);
        self::assertInstanceOf(PlatformUser::class, $user);
        $this->users->delete($user->getId());
        // The check still sees the account, as it did just before the deletion was committed.
        $before = self::createStub(PlatformUserRepositoryInterface::class);
        $before->method('findById')->willReturn($user);

        $refused = null;
        try {
            $this->store($before)->grant(AppAccessSubject::owner(GateHarness::OWNER), $this->tenant, 'notes', AppAccessStore::USER, $user->getId());
        } catch (AppAccessRefusedException $e) {
            $refused = $e->getMessage();
        }

        self::assertSame(['The account was deleted meanwhile; nothing is granted.', [], []], [$refused, $this->store->grants($this->tenant), $this->store->events($this->tenant)]);
    }

    #[Test]
    public function a_grant_to_a_live_account_and_role_is_made_and_goes_with_them(): void
    {
        $owner = AppAccessSubject::owner(GateHarness::OWNER);
        $this->users->save(new PlatformUser(id: '', email: 'here@example.test', passwordHash: 'x', tenantId: $this->tenant, role: UserRole::Editor));
        $user = $this->users->findByEmail('here@example.test', $this->tenant);
        self::assertInstanceOf(PlatformUser::class, $user);
        $role = $this->roles->create($this->tenant, 'editors', []);

        $made = [
            $this->store->grant($owner, $this->tenant, 'notes', AppAccessStore::USER, $user->getId()),
            $this->store->grant($owner, $this->tenant, 'notes', AppAccessStore::ROLE, $role),
        ];
        $this->roles->delete($role);
        $this->store->forgetUser($user->getId());

        self::assertSame(
            [[true, true], [], [
                ['forget', 'user:' . $user->getId(), AppAccessStore::CLEANUP],
                ['forget', 'role:' . $role, AppAccessStore::CLEANUP],
                ['grant', 'role:' . $role, GateHarness::OWNER],
                ['grant', 'user:' . $user->getId(), GateHarness::OWNER],
            ]],
            [$made, $this->store->grants($this->tenant), array_map(static fn (array $e): array => [$e['action'], $e['detail'], $e['actor_id']], $this->store->events($this->tenant))],
        );
    }

    private function store(PlatformUserRepositoryInterface $users): AppAccessStore
    {
        $store = new AppAccessStore();
        (new \ReflectionProperty(AppAccessStore::class, 'orm'))->setValue($store, $this->orm);
        (new \ReflectionProperty(AppAccessStore::class, 'users'))->setValue($store, $users);
        $store->useCatalog(GateHarness::catalog());

        return $store;
    }
}
