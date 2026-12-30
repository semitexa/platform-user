<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Tests\Unit\Service;

require_once __DIR__ . '/../Pipeline/GateHarness.php';

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Tool\AppAccessSubject;
use Semitexa\Core\Tool\AppCatalog;
use Semitexa\Core\Tool\AsApp;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\OrmManager;
use Semitexa\Platform\User\Application\Service\AppAccessStore;
use Semitexa\Platform\User\Application\Service\AppGroups;
use Semitexa\Platform\User\Application\Service\RoleStore;
use Semitexa\Platform\User\Application\Service\StoredAppAccess;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Exception\AppAccessRefusedException;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Semitexa\Platform\User\Tests\Unit\Pipeline\GateHarness;

/** tk-os-apps-groups: who keeps which group, and that a permission is never handed out through one. */
final class AppGroupsTest extends TestCase
{
    private const string OWNER = '019f0000-0000-7000-8000-000000000001';
    private const string ADMIN_A = '019f0000-0000-7000-8000-000000000002';
    private const string EDITOR_A = '019f0000-0000-7000-8000-000000000003';
    private const string EDITOR_B = '019f0000-0000-7000-8000-000000000004';

    private OrmManager $orm;
    private AppAccessStore $access;
    private RoleStore $roles;
    private AppGroups $groups;
    private AppGroupsUsers $users;
    private AppAccessSubject $owner;
    private AppAccessSubject $admin;

    /** Puts back every static these tests change. */
    private \Closure $restoreProcessState;

    protected function setUp(): void
    {
        $this->restoreProcessState = GateHarness::processState();
        StoredAppAccess::clear();
        $this->orm = new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true));
        foreach ([
            'CREATE TABLE platform_role (id VARCHAR(36) PRIMARY KEY, tenant_id VARCHAR(64) NOT NULL, name VARCHAR(64) NOT NULL, permissions TEXT NOT NULL, created_at DATETIME NOT NULL, UNIQUE (tenant_id, name))',
            'CREATE TABLE platform_user_role (id VARCHAR(36) PRIMARY KEY, user_id VARCHAR(36) NOT NULL, role_id VARCHAR(36) NOT NULL, created_at DATETIME NOT NULL, UNIQUE (user_id, role_id))',
            'CREATE TABLE platform_app_grant (id VARCHAR(36) PRIMARY KEY, tenant_id VARCHAR(64) NOT NULL, app VARCHAR(128) NOT NULL, subject_type VARCHAR(8) NOT NULL, subject_id VARCHAR(36) NOT NULL, created_by VARCHAR(36) NOT NULL, created_at DATETIME NOT NULL, UNIQUE (tenant_id, app, subject_type, subject_id))',
            'CREATE TABLE platform_app_access_event (id VARCHAR(36) PRIMARY KEY, tenant_id VARCHAR(64) NOT NULL, app VARCHAR(128) NOT NULL, action VARCHAR(16) NOT NULL, detail VARCHAR(64) NOT NULL, actor_id VARCHAR(36) NOT NULL, occurred_at DATETIME NOT NULL, seq BIGINT NOT NULL)',
        ] as $ddl) {
            $this->orm->getAdapter()->execute($ddl);
        }
        $this->users = $users = new AppGroupsUsers();
        foreach ([[self::OWNER, 'owner@install.test', '', UserRole::Owner], [self::ADMIN_A, 'admin@a.test', 'site-a', UserRole::Admin], [self::EDITOR_A, 'editor@a.test', 'site-a', UserRole::Editor], [self::EDITOR_B, 'editor@b.test', 'site-b', UserRole::Editor]] as [$id, $email, $site, $role]) {
            $users->save(new PlatformUser(id: $id, email: $email, passwordHash: 'x', tenantId: $site, role: $role));
        }
        $this->access = self::with(new AppAccessStore(), ['orm' => $this->orm, 'users' => $users]);
        $this->access->useCatalog(new AppCatalog(classes: [GroupedNotesApp::class]));
        $this->roles = self::with(new RoleStore(), ['orm' => $this->orm, 'appAccess' => $this->access]);
        $this->groups = self::with(new AppGroups(), ['orm' => $this->orm, 'roles' => $this->roles, 'access' => $this->access, 'users' => $users]);
        $this->owner = AppAccessSubject::owner(self::OWNER);
        $this->admin = AppAccessSubject::adminOf(self::ADMIN_A, 'site-a');
    }

    protected function tearDown(): void
    {
        StoredAppAccess::clear();
        $this->orm->shutdown();
        ($this->restoreProcessState)();
    }

    #[Test]
    public function an_admin_keeps_the_groups_of_their_site_that_permit_nothing(): void
    {
        $own = $this->groups->create($this->admin, 'site-a', 'accounting');
        $permits = $this->roles->create('site-a', 'cashiers', ['orders.manage']);
        $shared = $this->groups->create($this->owner, 'site-a', 'auditors', shared: true);
        $elsewhere = $this->roles->create('site-b', 'accounting', []);

        self::assertSame(['accounting'], array_column($this->groups->all($this->admin, 'site-a'), 'name'));
        self::assertSame(['auditors', 'accounting', 'cashiers'], array_column($this->groups->all($this->owner, 'site-a'), 'name'), 'the owner keeps the shared one and the one that permits something too');
        foreach ([$permits, $shared, $elsewhere, 'no-such-id', ''] as $id) {
            self::assertNull($this->groups->find($this->admin, 'site-a', $id));
            $this->refused('There is no such group for you to keep.', fn () => $this->groups->rename($this->admin, 'site-a', $id, 'mine'));
            $this->refused('There is no such group for you to keep.', fn () => $this->groups->members($this->admin, 'site-a', $id));
            $this->refused('There is no such group for you to keep.', fn () => $this->groups->addMember($this->admin, 'site-a', $id, self::ADMIN_A));
            $this->refused('There is no such group for you to keep.', fn () => $this->groups->removeMember($this->admin, 'site-a', $id, self::EDITOR_A));
        }
        self::assertSame([], $this->roles->rolesOf(self::ADMIN_A), 'nobody put themselves in a group that permits something');
        self::assertSame(['id' => $own, 'name' => 'accounting', 'shared' => false, 'permissions' => [], 'members' => 0], $this->groups->find($this->admin, 'site-a', $own));
    }

    #[Test]
    public function a_group_that_is_given_a_permission_is_an_admin_s_no_more(): void
    {
        $id = $this->groups->create($this->admin, 'site-a', 'accounting');
        $this->roles->changePermissions($id, ['orders.manage'], []);

        self::assertSame([], $this->groups->all($this->admin, 'site-a'));
        $this->refused('There is no such group for you to keep.', fn () => $this->groups->addMember($this->admin, 'site-a', $id, self::EDITOR_A));
        self::assertTrue($this->groups->addMember($this->owner, 'site-a', $id, self::EDITOR_A));
        self::assertSame(['orders.manage'], $this->groups->find($this->owner, 'site-a', $id)['permissions'] ?? null, 'and no change of a group writes what it permits');
    }

    #[Test]
    public function nobody_else_keeps_groups(): void
    {
        $id = $this->groups->create($this->owner, 'site-a', 'accounting');
        foreach ([AppAccessSubject::account(self::EDITOR_A), AppAccessSubject::adminOf(self::ADMIN_A, 'site-b'), AppAccessSubject::guest()] as $actor) {
            foreach ([
                fn () => $this->groups->all($actor, 'site-a'),
                fn () => $this->groups->find($actor, 'site-a', $id),
                fn () => $this->groups->members($actor, 'site-a', $id),
                fn () => $this->groups->create($actor, 'site-a', 'mine'),
                fn () => $this->groups->rename($actor, 'site-a', $id, 'mine'),
                fn () => $this->groups->addMember($actor, 'site-a', $id, self::EDITOR_A),
                fn () => $this->groups->removeMember($actor, 'site-a', $id, self::EDITOR_A),
            ] as $ask) {
                $this->refused('Only the owner of this install or an admin of this site keeps its groups.', $ask);
            }
        }
        $this->refused('Only the owner of this install makes a group for every site.', fn () => $this->groups->create($this->admin, 'site-a', 'auditors', shared: true));
    }

    #[Test]
    public function only_an_account_of_the_site_is_put_in_and_named(): void
    {
        $id = $this->groups->create($this->admin, 'site-a', 'accounting');
        foreach ([self::EDITOR_B, self::OWNER, 'no-such-id', ''] as $account) {
            $this->refused('No account of this site to put in it (the owner opens every app already).', fn () => $this->groups->addMember($this->admin, 'site-a', $id, $account));
        }
        self::assertTrue($this->groups->addMember($this->admin, 'site-a', $id, self::EDITOR_A));
        self::assertFalse($this->groups->addMember($this->admin, 'site-a', $id, self::EDITOR_A), 'in it already');
        $this->roles->assign(self::EDITOR_B, $id); // from the shell, which asks nothing about sites
        self::assertSame(['editor@a.test'], array_map(static fn (PlatformUser $u): string => $u->getEmail(), $this->groups->members($this->admin, 'site-a', $id)));
        self::assertSame(2, $this->groups->find($this->admin, 'site-a', $id)['members'] ?? null);
        self::assertTrue($this->groups->removeMember($this->admin, 'site-a', $id, self::EDITOR_A));
        self::assertFalse($this->groups->removeMember($this->admin, 'site-a', $id, self::EDITOR_A));
    }

    /** Of a shared group the first may all be of other sites: the limit counts who is named, not who was looked at (review, platform-user#45). */
    #[Test]
    public function the_limit_of_members_counts_those_of_the_site(): void
    {
        $id = $this->groups->create($this->owner, 'site-a', 'auditors', shared: true);
        $put = function (string $site, int $first, int $last) use ($id): void {
            for ($n = $first; $n <= $last; $n++) {
                $account = sprintf('019f0000-0000-7000-8000-%012d', $n);
                $this->users->save(new PlatformUser(id: $account, email: "{$n}@{$site}.test", passwordHash: 'x', tenantId: $site, role: UserRole::Editor));
                $this->orm->getAdapter()->execute(
                    'INSERT INTO platform_user_role (id, user_id, role_id, created_at) VALUES (:id, :user, :role, :at)',
                    ['id' => sprintf('assignment-%06d', $n), 'user' => $account, 'role' => $id, 'at' => '2026-12-30 08:00:00'],
                );
            }
        };
        $named = fn (): array => array_map(static fn (PlatformUser $user): string => $user->getEmail(), $this->groups->members($this->owner, 'site-a', $id));

        $put('site-b', 1000, 999 + AppGroups::MOST_MEMBERS);
        self::assertSame([], $named());
        $put('site-a', 2000, 2000);
        self::assertSame(['2000@site-a.test'], $named(), 'behind two hundred of another site');

        $put('site-a', 2001, 2000 + AppGroups::MOST_MEMBERS);
        self::assertCount(AppGroups::MOST_MEMBERS, $named(), 'and one more is there');
        self::assertSame(1 + 2 * AppGroups::MOST_MEMBERS, $this->groups->find($this->owner, 'site-a', $id)['members'] ?? null);
    }

    #[Test]
    public function an_app_granted_to_a_group_opens_to_whoever_is_put_in_it_under_any_name(): void
    {
        $id = $this->groups->create($this->admin, 'site-a', 'accounting');
        $this->access->grant($this->admin, 'site-a', 'notes', AppAccessStore::ROLE, $id);
        self::assertSame([], $this->access->appsGrantedTo('site-a', self::EDITOR_A));

        $this->groups->addMember($this->admin, 'site-a', $id, self::EDITOR_A);
        self::assertTrue($this->groups->rename($this->admin, 'site-a', $id, 'finance'));
        self::assertFalse($this->groups->rename($this->admin, 'site-a', $id, 'finance'), 'its name already');
        self::assertSame(['notes'], $this->access->appsGrantedTo('site-a', self::EDITOR_A));

        $this->groups->removeMember($this->admin, 'site-a', $id, self::EDITOR_A);
        self::assertSame([], $this->access->appsGrantedTo('site-a', self::EDITOR_A));
        self::assertSame(
            [['member-remove', 'user:' . self::EDITOR_A], ['group-rename', 'finance'], ['member-add', 'user:' . self::EDITOR_A], ['group-create', 'accounting']],
            array_map(static fn (array $e): array => [$e['action'], $e['detail']], $this->access->events('site-a', 50, 'group:' . $id)),
        );
        self::assertSame([self::ADMIN_A], array_values(array_unique(array_column($this->access->events('site-a'), 'actor_id'))));
    }

    #[Test]
    public function two_groups_of_a_site_are_told_apart_by_name(): void
    {
        $this->groups->create($this->owner, 'site-a', 'auditors', shared: true);
        $id = $this->groups->create($this->admin, 'site-a', 'accounting');
        foreach (['auditors', 'accounting'] as $taken) {
            $this->refused(sprintf("There is a group '%s' already.", $taken), fn () => $this->groups->create($this->admin, 'site-a', $taken));
        }
        $this->refused("There is a group 'auditors' already.", fn () => $this->groups->rename($this->admin, 'site-a', $id, 'auditors'));
        try {
            $this->groups->rename($this->admin, 'site-a', $id, 'Two words');
            self::fail('a name the store does not take');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('is not a role name', $e->getMessage());
        }
        self::assertSame('accounting', $this->groups->find($this->admin, 'site-a', $id)['name'] ?? null);
    }

    private function refused(string $message, \Closure $ask): void
    {
        $said = null;
        try {
            $ask();
        } catch (AppAccessRefusedException $e) {
            $said = $e->getMessage();
        }
        self::assertSame($message, $said);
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

#[AsApp(name: 'notes', title: 'Notes', entry: '/os/app/notes')]
final class GroupedNotesApp
{
}

final class AppGroupsUsers implements PlatformUserRepositoryInterface
{
    /** @var array<string, PlatformUser> */
    private array $rows = [];

    public function findById(string $id): ?PlatformUser
    {
        return $this->rows[$id] ?? null;
    }

    public function findByEmail(string $email, ?string $tenantId = null): ?PlatformUser
    {
        foreach ($this->rows as $user) {
            if ($user->getEmail() === $email && ($tenantId === null || $user->getTenantId() === $tenantId)) {
                return $user;
            }
        }

        return null;
    }

    public function findAll(?string $tenantId = null, bool $includeDisabled = false): array
    {
        return array_values($this->rows);
    }

    public function save(PlatformUser $user): void
    {
        $this->rows[$user->getId()] = $user;
    }

    public function update(PlatformUser $user): void
    {
        $this->rows[$user->getId()] = $user;
    }

    public function delete(string $id): void
    {
        unset($this->rows[$id]);
    }
}
