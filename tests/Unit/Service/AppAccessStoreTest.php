<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Tool\AppAccessRule;
use Semitexa\Core\Tool\AppAccessDecision;
use Semitexa\Core\Tool\AppAccessSubject;
use Semitexa\Core\Tool\AppCatalog;
use Semitexa\Core\Tool\AppSiteState;
use Semitexa\Core\Tool\AsApp;
use Semitexa\Core\Tool\ToolAudience;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\OrmManager;
use Semitexa\Platform\User\Application\Service\AppAccessStore;
use Semitexa\Platform\User\Application\Service\RoleStore;
use Semitexa\Platform\User\Application\Service\StoredAppAccess;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Exception\AppAccessRefusedException;
use Semitexa\Platform\User\Domain\Model\PlatformUser;

/** tk-app-access-store: each site's app state and grants, who may write them, and what the rule reads. */
final class AppAccessStoreTest extends TestCase
{
    private const ADMIN_A = '0192f6a0-0000-7000-8000-0000000000a1';
    private const EDITOR_A = '0192f6a0-0000-7000-8000-0000000000a2';
    private const MEMBER_A = '0192f6a0-0000-7000-8000-0000000000a3';
    private const EDITOR_B = '0192f6a0-0000-7000-8000-0000000000b2';
    private const OWNER = '0192f6a0-0000-7000-8000-000000000000';

    private OrmManager $orm;
    private AppAccessStore $store;
    private RoleStore $roles;
    private AppAccessUsers $users;

    protected function setUp(): void
    {
        StoredAppAccess::clear();
        $this->orm = new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true));
        foreach ([
            'CREATE TABLE platform_role (id VARCHAR(36) PRIMARY KEY, tenant_id VARCHAR(64) NOT NULL, name VARCHAR(64) NOT NULL, permissions TEXT NOT NULL, created_at DATETIME NOT NULL, UNIQUE (tenant_id, name))',
            'CREATE TABLE platform_user_role (id VARCHAR(36) PRIMARY KEY, user_id VARCHAR(36) NOT NULL, role_id VARCHAR(36) NOT NULL, created_at DATETIME NOT NULL, UNIQUE (user_id, role_id))',
            'CREATE TABLE platform_app_site (id VARCHAR(36) PRIMARY KEY, tenant_id VARCHAR(64) NOT NULL, app VARCHAR(128) NOT NULL, state VARCHAR(16) NOT NULL, updated_by VARCHAR(36) NOT NULL, updated_at DATETIME NOT NULL, UNIQUE (tenant_id, app))',
            'CREATE TABLE platform_app_grant (id VARCHAR(36) PRIMARY KEY, tenant_id VARCHAR(64) NOT NULL, app VARCHAR(128) NOT NULL, subject_type VARCHAR(8) NOT NULL, subject_id VARCHAR(36) NOT NULL, created_by VARCHAR(36) NOT NULL, created_at DATETIME NOT NULL, UNIQUE (tenant_id, app, subject_type, subject_id))',
            'CREATE TABLE platform_app_access_event (id VARCHAR(36) PRIMARY KEY, tenant_id VARCHAR(64) NOT NULL, app VARCHAR(128) NOT NULL, action VARCHAR(16) NOT NULL, detail VARCHAR(64) NOT NULL, actor_id VARCHAR(36) NOT NULL, occurred_at DATETIME NOT NULL, seq BIGINT NOT NULL)',
        ] as $ddl) {
            $this->orm->getAdapter()->execute($ddl);
        }
        $this->users = new AppAccessUsers();
        foreach ([
            new PlatformUser(id: self::ADMIN_A, email: 'admin@a.test', passwordHash: 'x', tenantId: 'site-a', role: UserRole::Admin),
            new PlatformUser(id: self::EDITOR_A, email: 'editor@a.test', passwordHash: 'x', tenantId: 'site-a', role: UserRole::Editor),
            new PlatformUser(id: self::MEMBER_A, email: 'member@a.test', passwordHash: 'x', tenantId: 'site-a', role: UserRole::Member),
            new PlatformUser(id: self::EDITOR_B, email: 'editor@b.test', passwordHash: 'x', tenantId: 'site-b', role: UserRole::Editor),
            new PlatformUser(id: self::OWNER, email: 'owner@install.test', passwordHash: 'x', tenantId: '', role: UserRole::Owner),
        ] as $user) {
            $this->users->save($user);
        }
        $this->store = new AppAccessStore();
        (new \ReflectionProperty(AppAccessStore::class, 'orm'))->setValue($this->store, $this->orm);
        (new \ReflectionProperty(AppAccessStore::class, 'users'))->setValue($this->store, $this->users);
        $this->store->useCatalog(new AppCatalog(classes: [StoreNotesApp::class, StoreReadingApp::class, StoreTerminalApp::class, StoreSettingsApp::class]));
        $this->roles = new RoleStore();
        (new \ReflectionProperty(RoleStore::class, 'orm'))->setValue($this->roles, $this->orm);
        (new \ReflectionProperty(RoleStore::class, 'appAccess'))->setValue($this->roles, $this->store);
    }

    protected function tearDown(): void
    {
        StoredAppAccess::clear();
        $this->orm->shutdown();
    }

    #[Test]
    public function only_the_owner_sets_a_site_s_state_and_every_change_names_its_actor(): void
    {
        $owner = AppAccessSubject::owner(self::OWNER);

        self::assertTrue($this->store->setState($owner, 'site-a', 'notes', AppSiteState::Restricted));
        self::assertFalse($this->store->setState($owner, 'site-a', 'notes', AppSiteState::Restricted), 'said already');
        self::assertTrue($this->store->setState($owner, 'site-a', 'notes', AppSiteState::Off));
        self::assertSame(['notes' => AppSiteState::Off], $this->store->states('site-a'));
        self::assertSame([], $this->store->states('site-b'));
        self::assertSame(
            'Only the owner of this install turns an app on, off or restricted on a site.',
            $this->refusal(fn () => $this->store->setState(AppAccessSubject::adminOf(self::ADMIN_A, 'site-a'), 'site-a', 'notes', AppSiteState::On)),
        );
        self::assertTrue($this->store->setState($owner, 'site-a', 'notes', null), 'back to the module rule');
        self::assertSame([], $this->store->states('site-a'));
        self::assertSame(
            [['notes', 'state', '', self::OWNER], ['notes', 'state', 'off', self::OWNER], ['notes', 'state', 'restricted', self::OWNER]],
            array_map(static fn (array $e): array => [$e['app'], $e['action'], $e['detail'], $e['actor_id']], $this->store->events('site-a')),
        );
    }

    #[Test]
    public function a_site_s_admin_grants_on_their_site_only(): void
    {
        $admin = AppAccessSubject::adminOf(self::ADMIN_A, 'site-a');

        self::assertTrue($this->store->grant($admin, 'site-a', 'notes', AppAccessStore::USER, self::EDITOR_A));
        self::assertFalse($this->store->grant($admin, 'site-a', 'notes', AppAccessStore::USER, self::EDITOR_A), 'granted already');
        self::assertSame(
            'Only the owner of this install or an admin of this site grants its apps.',
            $this->refusal(fn () => $this->store->grant($admin, 'site-b', 'notes', AppAccessStore::USER, self::EDITOR_B)),
        );
        self::assertSame(
            'Only the owner of this install or an admin of this site grants its apps.',
            $this->refusal(fn () => $this->store->grant(AppAccessSubject::account(self::EDITOR_A), 'site-a', 'notes', AppAccessStore::USER, self::EDITOR_A)),
            'nobody grants to themselves',
        );
        self::assertTrue($this->store->revoke($admin, 'site-a', 'notes', AppAccessStore::USER, self::EDITOR_A));
        self::assertFalse($this->store->revoke($admin, 'site-a', 'notes', AppAccessStore::USER, self::EDITOR_A));
        self::assertSame(
            [['revoke', 'user:' . self::EDITOR_A, self::ADMIN_A], ['grant', 'user:' . self::EDITOR_A, self::ADMIN_A]],
            array_map(static fn (array $e): array => [$e['action'], $e['detail'], $e['actor_id']], $this->store->events('site-a')),
        );
    }

    #[Test]
    public function a_grant_goes_only_where_it_can_count(): void
    {
        $owner = AppAccessSubject::owner(self::OWNER);

        self::assertSame(
            [
                "There is no app 'nope' in this install. app:list shows them.",
                "The app 'terminal' is the install owner's only: no site manages it.",
                "The app 'settings' is essential: no site manages it.",
                'No account of this site to grant it to (the owner opens every app already).',
                'No account of this site to grant it to (the owner opens every app already).',
                "The app 'notes' is for the site's staff; a member is not given it.",
                'No group of this site, nor a shared one, to grant it to. role:list shows them.',
                "A grant goes to a 'user' or a 'role', not 'team'.",
            ],
            [
                $this->refusal(fn () => $this->store->grant($owner, 'site-a', 'nope', AppAccessStore::USER, self::EDITOR_A)),
                $this->refusal(fn () => $this->store->grant($owner, 'site-a', 'terminal', AppAccessStore::USER, self::EDITOR_A)),
                $this->refusal(fn () => $this->store->setState($owner, 'site-a', 'settings', AppSiteState::Off)),
                $this->refusal(fn () => $this->store->grant($owner, 'site-a', 'notes', AppAccessStore::USER, self::EDITOR_B)),
                $this->refusal(fn () => $this->store->grant($owner, 'site-a', 'notes', AppAccessStore::USER, self::OWNER)),
                $this->refusal(fn () => $this->store->grant($owner, 'site-a', 'notes', AppAccessStore::USER, self::MEMBER_A)),
                $this->refusal(fn () => $this->store->grant($owner, 'site-a', 'notes', AppAccessStore::ROLE, $this->roles->create('site-b', 'curators', []))),
                $this->refusal(fn () => $this->store->grant($owner, 'site-a', 'notes', 'team', 'x')),
            ],
        );
        self::assertTrue($this->store->grant($owner, 'site-a', 'reading', AppAccessStore::USER, self::MEMBER_A), 'an app for members goes to a member');
        self::assertSame([], $this->store->grants('site-b'));
        self::assertSame(['reading'], array_column($this->store->grants('site-a'), 'app'));
    }

    #[Test]
    public function the_rule_reads_grants_to_a_person_and_to_their_groups_on_that_site_only(): void
    {
        $owner = AppAccessSubject::owner(self::OWNER);
        $rule = new AppAccessRule($this->access());
        $notes = new AsApp(name: 'notes', title: 'Notes', entry: '/os/app/notes');
        $this->store->setState($owner, 'site-a', 'notes', AppSiteState::Restricted);
        $this->store->setState($owner, 'site-b', 'notes', AppSiteState::Restricted);
        $shared = $this->roles->create('', 'writers', []);
        $this->roles->assign(self::EDITOR_A, $shared);
        $this->roles->assign(self::EDITOR_B, $shared);
        StoredAppAccess::clear();

        self::assertSame(AppAccessDecision::Refused, $rule->decide($notes, AppAccessSubject::account(self::EDITOR_A), 'site-a'));
        $this->store->grant($owner, 'site-a', 'notes', AppAccessStore::ROLE, $shared);
        self::assertSame(
            [AppAccessDecision::Granted, AppAccessDecision::Refused],
            [
                $rule->decide($notes, AppAccessSubject::account(self::EDITOR_A), 'site-a'),
                $rule->decide($notes, AppAccessSubject::account(self::EDITOR_B), 'site-b'),
            ],
            'a shared group grants only where a grant names the site',
        );

        $this->roles->delete($shared);
        self::assertSame([], $this->store->grants('site-a'), 'the group took its grants with it');
        self::assertSame(AppAccessDecision::Refused, $rule->decide($notes, AppAccessSubject::account(self::EDITOR_A), 'site-a'));
    }

    #[Test]
    public function a_revoke_is_seen_by_the_next_read_and_a_deleted_account_takes_its_grants(): void
    {
        $owner = AppAccessSubject::owner(self::OWNER);
        $access = $this->access();
        $this->store->setState($owner, 'site-a', 'notes', AppSiteState::Restricted);
        $this->store->grant($owner, 'site-a', 'notes', AppAccessStore::USER, self::EDITOR_A);

        self::assertTrue($access->granted('notes', 'site-a', self::EDITOR_A));
        $this->store->revoke($owner, 'site-a', 'notes', AppAccessStore::USER, self::EDITOR_A);
        self::assertFalse($access->granted('notes', 'site-a', self::EDITOR_A));

        $this->store->grant($owner, 'site-a', 'notes', AppAccessStore::USER, self::EDITOR_A);
        $this->store->forgetUser(self::EDITOR_A);
        self::assertSame([], $this->store->grants('site-a'));
        self::assertFalse($access->granted('notes', 'site-a', self::EDITOR_A));
    }

    #[Test]
    public function tables_not_there_yet_read_as_the_module_rule_and_other_failures_refuse(): void
    {
        $this->orm->getAdapter()->execute('DROP TABLE platform_app_site');
        $this->orm->getAdapter()->execute('DROP TABLE platform_app_grant');
        $access = $this->access();
        $notes = new AsApp(name: 'notes', title: 'Notes', entry: '/os/app/notes');

        self::assertNull($access->siteState('notes', 'site-a'));
        self::assertFalse($access->granted('notes', 'site-a', self::EDITOR_A));
        self::assertSame(AppAccessDecision::Unmanaged, (new AppAccessRule($access))->decide($notes, AppAccessSubject::account(self::EDITOR_A), 'site-a'));
        $this->store->forgetUser(self::EDITOR_A);

        StoredAppAccess::clear();
        $this->orm->getAdapter()->execute('CREATE TABLE platform_app_site (id VARCHAR(36) PRIMARY KEY, tenant_id VARCHAR(64) NOT NULL, app VARCHAR(128) NOT NULL)');
        self::assertSame(AppAccessDecision::Refused, (new AppAccessRule($access))->decide($notes, AppAccessSubject::account(self::EDITOR_A), 'site-a'), 'a table that is there but cannot be read refuses');
    }

    #[Test]
    public function an_install_with_this_package_binds_the_store_the_rule_reads(): void
    {
        $ref = new \ReflectionClass(StoredAppAccess::class);
        $binding = $ref->getAttributes(\Semitexa\Core\Attribute\SatisfiesServiceContract::class);

        self::assertCount(1, $binding, 'a missing binding reads as no store, the module rule on every site');
        self::assertSame(\Semitexa\Core\Tool\AppAccessInterface::class, $binding[0]->newInstance()->of);
        self::assertTrue($ref->implementsInterface(\Semitexa\Core\Tool\AppAccessInterface::class));
    }

    private function access(): StoredAppAccess
    {
        $access = new StoredAppAccess();
        (new \ReflectionProperty(StoredAppAccess::class, 'store'))->setValue($access, $this->store);

        return $access;
    }

    private function refusal(\Closure $change): string
    {
        try {
            $change();
        } catch (AppAccessRefusedException $e) {
            return $e->getMessage();
        }

        return '(not refused)';
    }
}

#[AsApp(name: 'notes', title: 'Notes', entry: '/os/app/notes')]
final class StoreNotesApp
{
}

#[AsApp(name: 'reading', title: 'Reading', entry: '/os/app/reading', audience: ToolAudience::Members)]
final class StoreReadingApp
{
}

#[AsApp(name: 'terminal', title: 'Terminal', entry: '/os/app/terminal', operatorOnly: true)]
final class StoreTerminalApp
{
}

#[AsApp(name: 'settings', title: 'Settings', entry: '/os/app/settings', essential: true)]
final class StoreSettingsApp
{
}

final class AppAccessUsers implements PlatformUserRepositoryInterface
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
