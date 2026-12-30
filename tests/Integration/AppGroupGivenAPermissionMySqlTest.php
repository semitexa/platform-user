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
use Semitexa\Platform\User\Application\Service\AppGroups;
use Semitexa\Platform\User\Application\Service\RoleStore;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Exception\AppAccessRefusedException;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Semitexa\Platform\User\Tests\Unit\Pipeline\GateHarness;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;

/**
 * An admin puts somebody in a group while the owner gives that group a permission. The admin's
 * question is asked of the row as the owner leaves it, so nobody gets the permission from an admin.
 * On the orm:sync'ed tables, under a tenant of its own.
 */
final class AppGroupGivenAPermissionMySqlTest extends TestCase
{
    #[Test]
    public function an_admin_who_was_asked_while_the_group_was_given_a_permission_keeps_it_no_more(): void
    {
        $tenant = 'test-' . bin2hex(random_bytes(6));
        $failure = null;
        $restoreProcessState = GateHarness::processState();
        try {
            Coroutine\run(static function () use ($tenant, &$failure): void {
                $orm = new OrmManager();
                try {
                    self::assertSame('mysql', $orm->getDriver(), 'bin/semitexa test:run runs on MySQL');
                    self::race($orm, $tenant);
                } catch (\Throwable $e) {
                    $failure = $e;
                } finally {
                    $orm->getAdapter()->execute('DELETE a FROM platform_user_role a JOIN platform_role r ON r.id = a.role_id WHERE r.tenant_id = :t', ['t' => $tenant]);
                    foreach (['platform_user', 'platform_role', 'platform_app_access_event'] as $table) {
                        $orm->getAdapter()->execute("DELETE FROM {$table} WHERE tenant_id = :t", ['t' => $tenant]);
                    }
                    $orm->shutdown();
                }
            });
        } finally {
            $restoreProcessState();
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    private static function race(OrmManager $orm, string $tenant): void
    {
        $users = self::with(new PlatformUserRepository(), ['orm' => $orm]);
        $access = self::with(new AppAccessStore(), ['orm' => $orm, 'users' => $users]);
        $roles = self::with(new RoleStore(), ['orm' => $orm, 'appAccess' => $access]);
        $groups = self::with(new AppGroups(), ['orm' => $orm, 'roles' => $roles, 'access' => $access, 'users' => $users]);
        $users->save(new PlatformUser(id: '', email: 'editor@example.test', passwordHash: 'x', tenantId: $tenant, role: UserRole::Editor));
        $editor = $users->findByEmail('editor@example.test', $tenant)?->getId() ?? '';
        $admin = AppAccessSubject::adminOf('019f0000-0000-7000-8000-000000000002', $tenant);
        $group = $groups->create($admin, $tenant, 'accounting');

        $given = new Channel(1);
        $said = new Channel(1);
        Coroutine::create(static function () use ($orm, $roles, $group, $given): void {
            $orm->getTransactionManager()->run(static function () use ($roles, $group, $given): void {
                $roles->changePermissions($group, ['orders.manage'], []);
                $given->push(true);
                Coroutine::sleep(0.3); // the admin's question is waiting for this row by now
            });
        });
        self::assertTrue($given->pop(10));
        Coroutine::create(static function () use ($groups, $admin, $tenant, $group, $editor, $said): void {
            try {
                $said->push($groups->addMember($admin, $tenant, $group, $editor) ? 'put in' : 'was in');
            } catch (AppAccessRefusedException $e) {
                $said->push($e->getMessage());
            }
        });

        self::assertSame('There is no such group for you to keep.', $said->pop(20));
        self::assertSame([], $roles->rolesOf($editor));
    }

    /**
     * @template T of object
     * @param T $service
     * @param array<string, object> $parts
     * @return T
     */
    private static function with(object $service, array $parts): object
    {
        foreach ($parts as $name => $part) {
            (new \ReflectionProperty($service, $name))->setValue($service, $part);
        }

        return $service;
    }
}
