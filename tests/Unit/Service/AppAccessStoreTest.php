<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Tests\Unit\Service;

require_once __DIR__ . '/../Pipeline/GateHarness.php';

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Lifecycle\CurrentRequestStore;
use Semitexa\Core\Request;
use Semitexa\Core\Tenant\DefaultTenantContext;
use Semitexa\Core\Tenant\TenantContextInterface;
use Semitexa\Core\Tenant\TenantContextStoreInterface;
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
    private const EDITOR_ROOT = '0192f6a0-0000-7000-8000-0000000000c2';

    private OrmManager $orm;
    private AppAccessStore $store;
    private RoleStore $roles;
    private AppAccessUsers $users;

    /** Puts back every static these tests change (review, platform-user#28). */
    private \Closure $restoreProcessState;

    protected function setUp(): void
    {
        $this->restoreProcessState = \Semitexa\Platform\User\Tests\Unit\Pipeline\GateHarness::processState();
        StoredAppAccess::clear();
        CurrentRequestStore::clear();
        // Each test is a worker that has not read the tables yet.
        (new \ReflectionProperty(StoredAppAccess::class, 'tablesSeen'))->setValue(null, false);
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
        CurrentRequestStore::clear();
        $this->orm->shutdown();
        ($this->restoreProcessState)();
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
    public function the_owner_alone_sees_what_every_site_says_about_an_app(): void
    {
        $owner = AppAccessSubject::owner(self::OWNER);
        $this->store->setState($owner, 'site-b', 'notes', AppSiteState::Off);
        $this->store->setState($owner, 'site-a', 'notes', AppSiteState::Restricted);
        $this->store->setState($owner, 'site-a', 'reading', AppSiteState::On);

        self::assertSame(['site-a' => AppSiteState::Restricted, 'site-b' => AppSiteState::Off], $this->store->sites($owner, 'notes'));
        self::assertSame(
            'Only the owner of this install sees what every site says about an app.',
            $this->refusal(fn () => $this->store->sites(AppAccessSubject::adminOf(self::ADMIN_A, 'site-a'), 'notes')),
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
        self::assertSame([['notes', 'forget', 'role:' . $shared, AppAccessStore::CLEANUP]], self::changes($this->store->events('site-a', 1)), 'and the history says so');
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
        self::assertSame([['notes', 'forget', 'user:' . self::EDITOR_A, AppAccessStore::CLEANUP]], self::changes($this->store->events('site-a', 1)), 'the history records the grant the deletion took');
    }

    /** Review, platform-user#28: without tenancy every account's site is the one site, as the reads count it. */
    #[Test]
    public function without_tenancy_an_account_of_any_site_is_granted_on_the_one_site(): void
    {
        $owner = AppAccessSubject::owner(self::OWNER);
        $refused = null;
        try {
            $this->store->grant($owner, '', 'notes', AppAccessStore::USER, self::OWNER);
        } catch (AppAccessRefusedException $e) {
            $refused = $e->getMessage();
        }

        self::assertSame(
            [true, ['notes'], 'No account of this site to grant it to (the owner opens every app already).'],
            [$this->store->grant($owner, '', 'notes', AppAccessStore::USER, self::EDITOR_A), $this->store->appsGrantedTo('', self::EDITOR_A), $refused],
        );
    }

    /** Review, platform-user#28: an account deleted between the check and the insert is left with no grant. */
    #[Test]
    public function an_account_deleted_after_the_check_is_granted_nothing(): void
    {
        $users = new class ($this->users->findById(self::EDITOR_A), $this->orm) extends AppAccessUsers {
            public function __construct(private ?PlatformUser $user, private OrmManager $orm)
            {
            }

            /** Gone once the grant is written: the deletion came after the check, before the insert. */
            public function findById(string $id): ?PlatformUser
            {
                return $this->orm->getAdapter()->execute('SELECT id FROM platform_app_grant')->fetchAll() === [] ? $this->user : null;
            }
        };
        (new \ReflectionProperty(AppAccessStore::class, 'users'))->setValue($this->store, $users);

        $refused = null;
        try {
            $this->store->grant(AppAccessSubject::owner(self::OWNER), 'site-a', 'notes', AppAccessStore::USER, self::EDITOR_A);
        } catch (AppAccessRefusedException $e) {
            $refused = $e->getMessage();
        }

        self::assertSame(
            ['No account of this site to grant it to (the owner opens every app already).', [], []],
            [$refused, $this->store->grants('site-a'), $this->store->events('site-a')],
        );
    }

    /** Review, platform-user#28: a role is never gone while its grants stay. */
    #[Test]
    public function a_role_whose_grants_cannot_be_removed_is_not_deleted(): void
    {
        $role = $this->roles->create('site-a', 'editors', []);
        $this->roles->assign(self::EDITOR_A, $role);
        $this->store->grant(AppAccessSubject::owner(self::OWNER), 'site-a', 'notes', AppAccessStore::ROLE, $role);
        $this->orm->getAdapter()->execute("CREATE TRIGGER keep_grants BEFORE DELETE ON platform_app_grant BEGIN SELECT RAISE(ABORT, 'grants are locked'); END");

        $failed = '';
        try {
            $this->roles->delete($role);
        } catch (\Throwable $e) {
            $failed = $e->getMessage();
        }

        self::assertStringContainsString('grants are locked', $failed);
        self::assertSame(
            [$role, [['notes', 'role', $role]], ['notes']],
            [
                $this->roles->find('site-a', 'editors')['id'] ?? null,
                array_map(static fn (array $g): array => [$g['app'], $g['subject_type'], $g['subject_id']], $this->store->grants('site-a')),
                $this->store->appsGrantedTo('site-a', self::EDITOR_A),
            ],
        );
    }

    /**
     * @param list<array{app: string, action: string, detail: string, actor_id: string, occurred_at: string}> $events
     * @return list<list<string>>
     */
    private static function changes(array $events): array
    {
        return array_map(static fn (array $e): array => [$e['app'], $e['action'], $e['detail'], $e['actor_id']], $events);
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
    public function a_site_b_account_holding_a_shared_role_granted_on_site_a_is_refused_on_site_a(): void
    {
        $owner = AppAccessSubject::owner(self::OWNER);
        $rule = new AppAccessRule($this->access());
        $notes = new AsApp(name: 'notes', title: 'Notes', entry: '/os/app/notes');
        $this->store->setState($owner, 'site-a', 'notes', AppSiteState::Restricted);
        $shared = $this->roles->create('', 'writers', []);
        foreach ([self::EDITOR_A, self::EDITOR_B, self::OWNER] as $holder) {
            $this->roles->assign($holder, $shared);
        }
        $this->store->grant($owner, 'site-a', 'notes', AppAccessStore::ROLE, $shared);

        self::assertSame(
            [['notes'], [], [], []],
            [
                $this->store->appsGrantedTo('site-a', self::EDITOR_A),
                $this->store->appsGrantedTo('site-a', self::EDITOR_B),
                $this->store->appsGrantedTo('site-a', self::OWNER),
                $this->store->appsGrantedTo('site-a', '0192f6a0-0000-7000-8000-00000000dead'),
            ],
            'the group counts for its holders of that site only; the owner needs no grant, an unknown account has none',
        );
        self::assertSame(
            [AppAccessDecision::Granted, AppAccessDecision::Refused],
            [
                $rule->decide($notes, AppAccessSubject::account(self::EDITOR_A), 'site-a'),
                $rule->decide($notes, AppAccessSubject::account(self::EDITOR_B), 'site-a'),
            ],
        );
    }

    #[Test]
    public function on_the_root_site_of_a_tenancy_install_a_grant_counts_for_no_account(): void
    {
        $owner = AppAccessSubject::owner(self::OWNER);
        $this->users->save(new PlatformUser(id: self::EDITOR_ROOT, email: 'editor@root.test', passwordHash: 'x', tenantId: '', role: UserRole::Editor));
        $shared = $this->roles->create('', 'writers', []);
        $this->roles->assign(self::EDITOR_ROOT, $shared);
        $this->roles->assign(self::EDITOR_B, $shared);
        $this->store->grant($owner, '', 'notes', AppAccessStore::ROLE, $shared);
        $this->store->grant($owner, '', 'notes', AppAccessStore::USER, self::EDITOR_ROOT);

        self::assertSame(
            [['notes'], ['notes']],
            [$this->store->appsGrantedTo('', self::EDITOR_ROOT), $this->store->appsGrantedTo('', self::EDITOR_B)],
            'without tenancy the one site is every account\'s own',
        );

        $this->tenancy(new DefaultTenantContext());
        self::assertSame(
            [[], [], []],
            [
                $this->store->appsGrantedTo('', self::EDITOR_ROOT),
                $this->store->appsGrantedTo('', self::EDITOR_B),
                $this->store->appsGrantedTo('site-b', self::EDITOR_B),
            ],
            'with tenancy the root site is no account\'s own, and its grants are not site B\'s',
        );
        $this->store->grant($owner, 'site-b', 'notes', AppAccessStore::ROLE, $shared);
        self::assertSame(['notes'], $this->store->appsGrantedTo('site-b', self::EDITOR_B), 'an account still counts on its own site');
    }

    #[Test]
    public function a_revoke_written_directly_with_sql_is_seen_by_the_next_request(): void
    {
        $access = $this->access();
        $this->store->grant(AppAccessSubject::owner(self::OWNER), 'site-a', 'notes', AppAccessStore::USER, self::EDITOR_A);
        $this->store->setState(AppAccessSubject::owner(self::OWNER), 'site-a', 'notes', AppSiteState::Restricted);

        CurrentRequestStore::set($first = new Request('GET', '/os', [], [], [], [], []));
        self::assertTrue($access->granted('notes', 'site-a', self::EDITOR_A));
        self::assertSame(AppSiteState::Restricted, $access->siteState('notes', 'site-a'));
        $this->orm->getAdapter()->execute('DELETE FROM platform_app_grant');
        $this->orm->getAdapter()->execute("UPDATE platform_app_site SET state = 'off'");
        self::assertTrue($access->granted('notes', 'site-a', self::EDITOR_A), 'one request reads once');
        self::assertSame(AppSiteState::Restricted, $access->siteState('notes', 'site-a'), 'one request reads once');

        CurrentRequestStore::set(new Request('GET', '/os', [], [], [], [], []));
        self::assertFalse($access->granted('notes', 'site-a', self::EDITOR_A));
        self::assertSame(AppSiteState::Off, $access->siteState('notes', 'site-a'));
        self::assertSame('GET', $first->method, 'the first request is still alive: the memo went with the request, not with its memory');
    }

    #[Test]
    public function with_no_current_request_nothing_is_memoised(): void
    {
        $access = $this->access();
        $this->store->grant(AppAccessSubject::owner(self::OWNER), 'site-a', 'notes', AppAccessStore::USER, self::EDITOR_A);
        $this->store->setState(AppAccessSubject::owner(self::OWNER), 'site-a', 'notes', AppSiteState::Restricted);

        self::assertNull(CurrentRequestStore::get());
        self::assertTrue($access->granted('notes', 'site-a', self::EDITOR_A));
        self::assertSame(AppSiteState::Restricted, $access->siteState('notes', 'site-a'));
        $this->orm->getAdapter()->execute('DELETE FROM platform_app_grant');
        $this->orm->getAdapter()->execute("UPDATE platform_app_site SET state = 'off'");

        self::assertFalse($access->granted('notes', 'site-a', self::EDITOR_A), 'a console command or a queue worker sees the revoke at once');
        self::assertSame(AppSiteState::Off, $access->siteState('notes', 'site-a'));
    }

    #[Test]
    public function a_missing_table_after_a_successful_read_throws_so_the_rule_refuses(): void
    {
        $access = $this->access();
        $notes = new AsApp(name: 'notes', title: 'Notes', entry: '/os/app/notes');
        $this->store->setState(AppAccessSubject::owner(self::OWNER), 'site-a', 'notes', AppSiteState::Off);
        self::assertSame(AppSiteState::Off, $access->siteState('notes', 'site-a'));

        $this->orm->getAdapter()->execute('DROP TABLE platform_app_site');
        $this->orm->getAdapter()->execute('DROP TABLE platform_app_grant');

        self::assertSame(
            [AppAccessDecision::Refused, AppAccessDecision::Refused],
            [
                (new AppAccessRule($access))->decide($notes, AppAccessSubject::account(self::EDITOR_A), 'site-a'),
                (new AppAccessRule($access))->decideForSite($notes, 'site-a'),
            ],
            'an app the site turned off does not come back with the module rule',
        );
        $thrown = [];
        foreach ([fn () => $access->siteState('notes', 'site-a'), fn () => $access->granted('notes', 'site-a', self::EDITOR_A)] as $read) {
            try {
                $read();
                $thrown[] = false;
            } catch (\Throwable $e) {
                $thrown[] = StoredAppAccess::isMissingTable($e);
            }
        }
        self::assertSame([true, true], $thrown);
    }

    #[Test]
    public function revoke_and_taking_a_state_back_work_for_an_app_no_site_manages_any_more(): void
    {
        $owner = AppAccessSubject::owner(self::OWNER);
        $admin = AppAccessSubject::adminOf(self::ADMIN_A, 'site-a');
        $seed = function () use ($owner): void {
            $this->store->useCatalog(new AppCatalog(classes: [StoreNotesApp::class]));
            $this->store->setState($owner, 'site-a', 'notes', AppSiteState::Off);
            $this->store->grant($owner, 'site-a', 'notes', AppAccessStore::USER, self::EDITOR_A);
        };

        foreach ([
            "There is no app 'notes' in this install. app:list shows them." => StoreReadingApp::class,
            "The app 'notes' is essential: no site manages it." => StoreEssentialNotesApp::class,
            "The app 'notes' is the install owner's only: no site manages it." => StoreOperatorNotesApp::class,
        ] as $why => $class) {
            $seed();
            $this->store->useCatalog(new AppCatalog(classes: [$class]));

            self::assertSame(
                [
                    'Only the owner of this install or an admin of this site grants its apps.',
                    'Only the owner of this install or an admin of this site grants its apps.',
                    'Only the owner of this install turns an app on, off or restricted on a site.',
                ],
                [
                    $this->refusal(fn () => $this->store->revoke(AppAccessSubject::account(self::EDITOR_A), 'site-a', 'notes', AppAccessStore::USER, self::EDITOR_A)),
                    $this->refusal(fn () => $this->store->revoke(AppAccessSubject::adminOf(self::EDITOR_B, 'site-b'), 'site-a', 'notes', AppAccessStore::USER, self::EDITOR_A)),
                    $this->refusal(fn () => $this->store->setState($admin, 'site-a', 'notes', null)),
                ],
                $why . ': who may write is still checked',
            );
            self::assertSame($why, $this->refusal(fn () => $this->store->setState($owner, 'site-a', 'notes', AppSiteState::On)), 'a new word is still refused');
            self::assertSame($why, $this->refusal(fn () => $this->store->grant($owner, 'site-a', 'notes', AppAccessStore::USER, self::EDITOR_A)), 'a new grant is still refused');
            self::assertSame(['notes' => AppSiteState::Off], $this->store->states('site-a'), $why);

            self::assertTrue($this->store->revoke($admin, 'site-a', 'notes', AppAccessStore::USER, self::EDITOR_A), $why);
            self::assertTrue($this->store->setState($owner, 'site-a', 'notes', null), $why);
            self::assertFalse($this->store->setState($owner, 'site-a', 'notes', null), $why . ': nothing left to take back');
            self::assertSame([[], []], [$this->store->states('site-a'), $this->store->grants('site-a')], $why);
        }
        self::assertSame(
            [['state', ''], ['revoke', 'user:' . self::EDITOR_A]],
            array_map(static fn (array $e): array => [$e['action'], $e['detail']], array_slice($this->store->events('site-a'), 0, 2)),
            'taking back is recorded once, not for the call that found nothing',
        );
        self::assertCount(12, $this->store->events('site-a'));
    }

    #[Test]
    public function an_unknown_stored_state_throws_so_the_rule_refuses_and_the_owner_can_replace_it(): void
    {
        $owner = AppAccessSubject::owner(self::OWNER);
        $notes = new AsApp(name: 'notes', title: 'Notes', entry: '/os/app/notes');
        $this->orm->getAdapter()->execute("INSERT INTO platform_app_site (id, tenant_id, app, state, updated_by, updated_at) VALUES ('s1', 'site-a', 'notes', 'paused', 'x', '2026-12-21 00:00:00')");

        try {
            $this->store->states('site-a');
            self::fail('an unknown state read as no state');
        } catch (\UnexpectedValueException $e) {
            self::assertSame("Site 'site-a' keeps an unknown state 'paused' for the app 'notes'.", $e->getMessage());
        }
        self::assertSame(AppAccessDecision::Refused, (new AppAccessRule($this->access()))->decide($notes, AppAccessSubject::account(self::EDITOR_A), 'site-a'));
        self::assertSame([], $this->store->states('site-b'), 'another site reads its own rows');

        self::assertTrue($this->store->setState($owner, 'site-a', 'notes', AppSiteState::On), 'the owner writes over a word this code cannot read');
        self::assertSame(['notes' => AppSiteState::On], $this->store->states('site-a'));
        self::assertSame(
            [['state', 'on', self::OWNER]],
            array_map(static fn (array $e): array => [$e['action'], $e['detail'], $e['actor_id']], $this->store->events('site-a')),
        );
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

    private function tenancy(TenantContextInterface $context): void
    {
        (new \ReflectionProperty(AppAccessStore::class, 'tenants'))->setValue($this->store, new class ($context) implements TenantContextStoreInterface {
            public function __construct(private TenantContextInterface $context) {}
            public function get(): TenantContextInterface { return $this->context; }
            public function tryGet(): ?TenantContextInterface { return $this->context; }
            public function set(TenantContextInterface $context): void {}
            public function clear(): void {}
        });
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

#[AsApp(name: 'notes', title: 'Notes', entry: '/os/app/notes', essential: true)]
final class StoreEssentialNotesApp
{
}

#[AsApp(name: 'notes', title: 'Notes', entry: '/os/app/notes', operatorOnly: true)]
final class StoreOperatorNotesApp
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

class AppAccessUsers implements PlatformUserRepositoryInterface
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
