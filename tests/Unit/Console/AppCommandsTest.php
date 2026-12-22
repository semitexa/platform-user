<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Tests\Unit\Console;

require_once __DIR__ . '/../Pipeline/GateHarness.php';

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Lifecycle\CurrentRequestStore;
use Semitexa\Core\Tool\AppAccessDecision;
use Semitexa\Core\Tenant\TenantDirectoryInterface;
use Semitexa\Core\Tool\AppAccessSubject;
use Semitexa\Core\Tool\AppCatalog;
use Semitexa\Core\Tool\AppSiteState;
use Semitexa\Core\Tool\AsApp;
use Semitexa\Core\Tool\ToolAudience;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\OrmManager;
use Semitexa\Platform\User\Application\Service\AppConsole;
use Semitexa\Platform\User\Application\Console\Command\AppAccessCommand;
use Semitexa\Platform\User\Application\Console\Command\AppGrantCommand;
use Semitexa\Platform\User\Application\Console\Command\AppListCommand;
use Semitexa\Platform\User\Application\Console\Command\AppRevokeCommand;
use Semitexa\Platform\User\Application\Console\Command\AppSiteCommand;
use Semitexa\Platform\User\Application\Service\AppAccessStore;
use Semitexa\Platform\User\Application\Service\CurrentAppAccess;
use Semitexa\Platform\User\Application\Service\RoleStore;
use Semitexa\Platform\User\Application\Service\StoredAppAccess;
use Semitexa\Platform\User\Auth\UserPrincipal;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Semitexa\Platform\User\Tests\Unit\Pipeline\GateHarness;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * tk-app-access-console: app:list, app:site, app:grant, app:revoke and app:access through
 * Symfony's own tester, on the store's own tables (SQLite in memory) and the rule every door asks.
 *
 * Whether the install has tenancy is each test's own switch, and no tenant context is bound: no
 * ambient TENANT_* or TENANCY_* value is read.
 */
final class AppCommandsTest extends TestCase
{
    private const ADMIN_A = '0192f6a0-0000-7000-8000-0000000000a1';
    private const EDITOR_A = '0192f6a0-0000-7000-8000-0000000000a2';
    private const MEMBER_A = '0192f6a0-0000-7000-8000-0000000000a3';
    private const EDITOR_B = '0192f6a0-0000-7000-8000-0000000000b2';
    private const OWNER = '0192f6a0-0000-7000-8000-000000000000';

    private const UNCHECKED = "site 'site-a' was not checked against the install's sites";

    private OrmManager $orm;
    private AppAccessStore $store;
    private RoleStore $roles;
    private AppConsoleUsers $users;
    private bool $tenancy = true;
    private ?TenantDirectoryInterface $directory = null;

    /** Puts back every static these tests change (review, platform-user#28). */
    private \Closure $restoreProcessState;

    protected function setUp(): void
    {
        $this->restoreProcessState = GateHarness::processState();
        StoredAppAccess::clear();
        CurrentRequestStore::clear();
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
        $this->users = new AppConsoleUsers();
        foreach ([
            new PlatformUser(id: self::ADMIN_A, email: 'admin@a.test', passwordHash: 'x', tenantId: 'site-a', role: UserRole::Admin),
            new PlatformUser(id: self::EDITOR_A, email: 'editor@a.test', passwordHash: 'x', tenantId: 'site-a', role: UserRole::Editor),
            new PlatformUser(id: self::MEMBER_A, email: 'member@a.test', passwordHash: 'x', tenantId: 'site-a', role: UserRole::Member),
            new PlatformUser(id: self::EDITOR_B, email: 'editor@b.test', passwordHash: 'x', tenantId: 'site-b', role: UserRole::Editor),
            new PlatformUser(id: self::OWNER, email: 'owner@install.test', passwordHash: 'x', tenantId: '', role: UserRole::Owner),
        ] as $user) {
            $this->users->save($user);
        }
        $this->useApps([ConsoleNotesApp::class, ConsoleReadingApp::class, ConsoleTerminalApp::class, ConsoleSettingsApp::class]);
        $this->roles = new RoleStore();
        (new \ReflectionProperty(RoleStore::class, 'orm'))->setValue($this->roles, $this->orm);
        (new \ReflectionProperty(RoleStore::class, 'appAccess'))->setValue($this->roles, $this->store);
    }

    protected function tearDown(): void
    {
        CurrentAppAccess::useCatalog(null);
        StoredAppAccess::clear();
        CurrentRequestStore::clear();
        $this->orm->shutdown();
        ($this->restoreProcessState)();
    }

    #[Test]
    public function app_list_names_every_catalog_app_with_its_ceilings(): void
    {
        [$status, $answer] = $this->json(new AppListCommand(), []);

        self::assertSame(AppConsole::DONE, $status);
        self::assertSame([
            'ok' => true,
            'tenant' => null,
            'tenant_checked' => true,
            'apps' => [
                ['name' => 'notes', 'title' => 'Notes', 'class' => ConsoleNotesApp::class, 'entry' => '/os/app/notes', 'audience' => 'staff', 'operator_only' => false, 'essential' => false, 'allowed' => true, 'managed' => true],
                ['name' => 'reading', 'title' => 'Reading', 'class' => ConsoleReadingApp::class, 'entry' => '/os/app/reading', 'audience' => 'members', 'operator_only' => false, 'essential' => false, 'allowed' => true, 'managed' => true],
                ['name' => 'settings', 'title' => 'Settings', 'class' => ConsoleSettingsApp::class, 'entry' => '/os/app/settings', 'audience' => 'staff', 'operator_only' => false, 'essential' => true, 'allowed' => true, 'managed' => false],
                ['name' => 'terminal', 'title' => 'Terminal', 'class' => ConsoleTerminalApp::class, 'entry' => '/os/app/terminal', 'audience' => 'staff', 'operator_only' => true, 'essential' => false, 'allowed' => true, 'managed' => false],
            ],
            'problems' => [],
            'notices' => [],
        ], $answer);
        self::assertStringContainsString('"problems": {}', $this->exec(new AppListCommand(), ['--json' => true])->getDisplay(), 'problems is an object, empty or not');
    }

    #[Test]
    public function app_list_with_a_tenant_adds_that_sites_state_and_grant_count(): void
    {
        $owner = AppAccessSubject::owner(self::OWNER);
        $this->store->setState($owner, 'site-a', 'notes', AppSiteState::Restricted);
        $this->store->grant($owner, 'site-a', 'notes', AppAccessStore::USER, self::EDITOR_A);
        $this->store->setState($owner, 'site-b', 'reading', AppSiteState::Off);

        [$status, $answer] = $this->json(new AppListCommand(), ['--tenant' => 'site-a']);

        self::assertSame(AppConsole::DONE, $status);
        self::assertSame(['site-a', false, [self::UNCHECKED]], [$answer['tenant'], $answer['tenant_checked'], $answer['notices']]);
        self::assertSame(
            ['notes' => ['restricted', 1], 'reading' => [null, 0], 'settings' => [null, 0], 'terminal' => [null, 0]],
            array_column(array_map(static fn (array $app): array => ['name' => $app['name'], 'site' => [$app['state'], $app['grants']]], $answer['apps']), 'site', 'name'),
            'site B\'s word is not site A\'s',
        );
        $text = $this->exec(new AppListCommand(), ['--tenant' => 'site-a'])->getDisplay();
        self::assertStringContainsString('restricted, 1 grant(s)', $text);
        self::assertStringContainsString(self::UNCHECKED, $text);
    }

    #[Test]
    public function app_list_fails_when_the_catalog_has_problems(): void
    {
        $this->useApps([ConsoleNotesApp::class, ConsoleNotesTwinApp::class, ConsoleReadingApp::class]);

        [$status, $answer] = $this->json(new AppListCommand(), []);

        self::assertSame(AppConsole::REFUSED, $status);
        self::assertFalse($answer['ok']);
        self::assertSame(['reading'], array_column($answer['apps'], 'name'), 'neither twin is listed');
        $problem = sprintf("The app name 'notes' is taken by %s and %s; one name, one app, so none of them opens.", ConsoleNotesApp::class, ConsoleNotesTwinApp::class);
        self::assertSame([ConsoleNotesApp::class => $problem, ConsoleNotesTwinApp::class => $problem], $answer['problems']);
    }

    #[Test]
    public function app_site_sets_a_state_and_clear_takes_it_back(): void
    {
        [$status, $answer] = $this->json(new AppSiteCommand(), ['--tenant' => 'site-a', '--app' => 'notes', '--state' => 'off']);

        self::assertSame(AppConsole::DONE, $status);
        self::assertSame(
            ['ok' => true, 'tenant' => 'site-a', 'tenant_checked' => false, 'app' => 'notes', 'state' => 'off', 'changed' => true, 'actor' => 'cli', 'notices' => [self::UNCHECKED]],
            $answer,
        );
        self::assertSame(['notes' => AppSiteState::Off], $this->store->states('site-a'));

        [$status, $again] = $this->json(new AppSiteCommand(), ['--tenant' => 'site-a', '--app' => 'notes', '--state' => 'off']);
        self::assertSame([AppConsole::DONE, false], [$status, $again['changed']], 'said already: nothing changed, and that is no failure');

        [, $restricted] = $this->json(new AppSiteCommand(), ['--tenant' => 'site-a', '--app' => 'notes', '--state' => 'restricted']);
        self::assertSame(['restricted', true], [$restricted['state'], $restricted['changed']]);
        self::assertSame(['notes' => AppSiteState::Restricted], $this->store->states('site-a'));

        [$status, $cleared] = $this->json(new AppSiteCommand(), ['--tenant' => 'site-a', '--app' => 'notes', '--clear' => true]);
        self::assertSame([AppConsole::DONE, null, true], [$status, $cleared['state'], $cleared['changed']]);
        self::assertSame([], $this->store->states('site-a'));

        $text = $this->exec(new AppSiteCommand(), ['--tenant' => 'site-a', '--app' => 'notes', '--state' => 'on'])->getDisplay();
        self::assertStringContainsString("notes on site 'site-a': on (by cli).", $text);
    }

    #[Test]
    public function app_site_refuses_what_no_site_manages_and_a_state_it_does_not_know(): void
    {
        $cases = [
            'essential' => [['--app' => 'settings', '--state' => 'off'], 'refused', "The app 'settings' is essential: no site manages it."],
            'operator only' => [['--app' => 'terminal', '--state' => 'on'], 'refused', "The app 'terminal' is the install owner's only: no site manages it."],
            'no such app' => [['--app' => 'nope', '--state' => 'on'], 'refused', "There is no app 'nope' in this install. app:list shows them."],
            'unknown state' => [['--app' => 'notes', '--state' => 'default'], 'invalid', "--state is on, off or restricted, not 'default'; --clear takes the site's word back."],
            'state and clear' => [['--app' => 'notes', '--state' => 'on', '--clear' => true], 'invalid', "Say one of --state=on|off|restricted, or --clear to take the site's word back."],
            'neither' => [['--app' => 'notes'], 'invalid', "Say one of --state=on|off|restricted, or --clear to take the site's word back."],
            'no app' => [['--state' => 'on'], 'invalid', '--app=<name> is required. app:list shows the apps.'],
        ];
        foreach ($cases as $case => [$options, $kind, $message]) {
            [$status, $answer] = $this->json(new AppSiteCommand(), ['--tenant' => 'site-a'] + $options);
            self::assertSame([AppConsole::REFUSED, ['ok' => false, 'kind' => $kind, 'error' => $message]], [$status, $answer], $case);
        }
        self::assertSame([], $this->store->states('site-a'), 'nothing refused was stored');
        self::assertSame([], $this->store->events('site-a'));
    }

    #[Test]
    public function app_grant_goes_to_a_user_by_address_and_to_a_group_by_name(): void
    {
        $own = $this->roles->create('site-a', 'editors', []);
        $shared = $this->roles->create('', 'editors', []);
        $partners = $this->roles->create('', 'partners', []);

        [$status, $user] = $this->json(new AppGrantCommand(), ['--tenant' => 'site-a', '--app' => 'notes', '--user' => ' Editor@A.test ']);
        self::assertSame(AppConsole::DONE, $status);
        self::assertSame(
            ['ok' => true, 'tenant' => 'site-a', 'tenant_checked' => false, 'app' => 'notes', 'action' => 'grant', 'subject' => ['type' => 'user', 'id' => self::EDITOR_A, 'name' => 'editor@a.test'], 'changed' => true, 'actor' => 'cli', 'notices' => [self::UNCHECKED]],
            $user,
        );
        [, $role] = $this->json(new AppGrantCommand(), ['--tenant' => 'site-a', '--app' => 'notes', '--role' => 'editors']);
        self::assertSame(['type' => 'role', 'id' => $own, 'name' => 'editors'], $role['subject'], 'the site\'s own group before the shared one of that name');
        [, $role] = $this->json(new AppGrantCommand(), ['--tenant' => 'site-a', '--app' => 'notes', '--role' => 'editors', '--shared' => true]);
        self::assertSame(['type' => 'role', 'id' => $shared, 'name' => 'editors'], $role['subject']);
        [, $role] = $this->json(new AppGrantCommand(), ['--tenant' => 'site-a', '--app' => 'notes', '--role' => 'partners']);
        self::assertSame(['type' => 'role', 'id' => $partners, 'name' => 'partners'], $role['subject'], 'a shared group when the site has none of that name');

        [$status, $again] = $this->json(new AppGrantCommand(), ['--tenant' => 'site-a', '--app' => 'notes', '--user' => 'editor@a.test']);
        self::assertSame([AppConsole::DONE, false], [$status, $again['changed']], 'granted already');
        self::assertSame(
            [['role', $partners], ['role', $own], ['role', $shared], ['user', self::EDITOR_A]],
            self::sorted(array_map(static fn (array $g): array => [$g['subject_type'], $g['subject_id']], $this->store->grants('site-a', 'notes')), [['role', $partners], ['role', $own], ['role', $shared], ['user', self::EDITOR_A]]),
        );
        self::assertSame([], $this->store->grants('site-b'));
        self::assertStringContainsString(
            "notes on site 'site-a': user editor@a.test held it already (by cli).",
            $this->exec(new AppGrantCommand(), ['--tenant' => 'site-a', '--app' => 'notes', '--user' => 'editor@a.test'])->getDisplay(),
        );
    }

    #[Test]
    public function app_grant_refuses_whom_a_grant_cannot_count_for(): void
    {
        $cases = [
            'a member, a staff app' => [['--app' => 'notes', '--user' => 'member@a.test'], 'refused', "The app 'notes' is for the site's staff; a member is not given it."],
            'an account of another site' => [['--app' => 'notes', '--user' => 'editor@b.test'], 'refused', "No single account of site 'site-a' has the address 'editor@b.test'. user:list shows them."],
            'the owner' => [['--app' => 'notes', '--user' => 'owner@install.test'], 'refused', "No single account of site 'site-a' has the address 'owner@install.test'. user:list shows them."],
            'no such group' => [['--app' => 'notes', '--role' => 'nobody'], 'refused', "No group 'nobody' of site 'site-a' and no shared one. role:list shows them."],
            'an essential app' => [['--app' => 'settings', '--user' => 'editor@a.test'], 'refused', "The app 'settings' is essential: no site manages it."],
            'both' => [['--app' => 'notes', '--user' => 'editor@a.test', '--role' => 'editors'], 'invalid', 'Say whom: --user=<email> for an account, or --role=<name> for a group.'],
            'nobody' => [['--app' => 'notes'], 'invalid', 'Say whom: --user=<email> for an account, or --role=<name> for a group.'],
            'shared without a group' => [['--app' => 'notes', '--user' => 'editor@a.test', '--shared' => true], 'invalid', '--shared goes with --role: it names the shared group of that name.'],
        ];
        foreach ($cases as $case => [$options, $kind, $message]) {
            [$status, $answer] = $this->json(new AppGrantCommand(), ['--tenant' => 'site-a'] + $options);
            self::assertSame([AppConsole::REFUSED, ['ok' => false, 'kind' => $kind, 'error' => $message]], [$status, $answer], $case);
        }
        [$status, $reading] = $this->json(new AppGrantCommand(), ['--tenant' => 'site-a', '--app' => 'reading', '--user' => 'member@a.test']);
        self::assertSame([AppConsole::DONE, true], [$status, $reading['changed']], 'a member is given an app for members');
        self::assertSame([['reading', self::MEMBER_A]], array_map(static fn (array $g): array => [$g['app'], $g['subject_id']], $this->store->grants('site-a')));
    }

    #[Test]
    public function app_revoke_takes_a_grant_back_and_of_nothing_granted_changes_nothing(): void
    {
        $role = $this->roles->create('site-a', 'editors', []);
        $this->json(new AppGrantCommand(), ['--tenant' => 'site-a', '--app' => 'notes', '--user' => 'editor@a.test']);
        $this->json(new AppGrantCommand(), ['--tenant' => 'site-a', '--app' => 'notes', '--role' => 'editors']);

        [$status, $answer] = $this->json(new AppRevokeCommand(), ['--tenant' => 'site-a', '--app' => 'notes', '--user' => 'editor@a.test']);
        self::assertSame(AppConsole::DONE, $status);
        self::assertSame(['revoke', ['type' => 'user', 'id' => self::EDITOR_A, 'name' => 'editor@a.test'], true], [$answer['action'], $answer['subject'], $answer['changed']]);
        self::assertSame([['role', $role]], array_map(static fn (array $g): array => [$g['subject_type'], $g['subject_id']], $this->store->grants('site-a')));

        [$status, $again] = $this->json(new AppRevokeCommand(), ['--tenant' => 'site-a', '--app' => 'notes', '--user' => 'editor@a.test']);
        self::assertSame([AppConsole::DONE, false], [$status, $again['changed']]);
        [$status, $group] = $this->json(new AppRevokeCommand(), ['--tenant' => 'site-a', '--app' => 'notes', '--role' => 'editors']);
        self::assertSame([AppConsole::DONE, true], [$status, $group['changed']]);
        self::assertSame([], $this->store->grants('site-a'));
        self::assertStringContainsString(
            "notes on site 'site-a': role editors did not hold it (by cli).",
            $this->exec(new AppRevokeCommand(), ['--tenant' => 'site-a', '--app' => 'notes', '--role' => 'editors'])->getDisplay(),
        );
    }

    #[Test]
    public function app_access_lists_states_and_grants_with_names(): void
    {
        $role = $this->roles->create('site-a', 'editors', []);
        $this->json(new AppSiteCommand(), ['--tenant' => 'site-a', '--app' => 'notes', '--state' => 'restricted', '--by' => 'cloud']);
        $this->json(new AppGrantCommand(), ['--tenant' => 'site-a', '--app' => 'notes', '--user' => 'editor@a.test', '--by' => 'cloud']);
        $this->json(new AppGrantCommand(), ['--tenant' => 'site-a', '--app' => 'notes', '--role' => 'editors']);
        $this->json(new AppSiteCommand(), ['--tenant' => 'site-a', '--app' => 'reading', '--state' => 'off']);
        // A word the site still keeps for an app that left the code.
        $this->orm->getAdapter()->execute("INSERT INTO platform_app_site (id, tenant_id, app, state, updated_by, updated_at) VALUES ('s-gone', 'site-a', 'gone', 'on', 'cli', '2026-12-01 00:00:00')");

        [$status, $answer] = $this->json(new AppAccessCommand(), ['--tenant' => 'site-a', '--events' => '2']);

        self::assertSame(AppConsole::DONE, $status);
        self::assertSame(['ok', 'tenant', 'tenant_checked', 'apps', 'events', 'notices'], array_keys($answer));
        self::assertSame(
            [
                ['notes', true, true, 'restricted', [['user', self::EDITOR_A, 'editor@a.test', 'cli:cloud'], ['role', $role, 'editors', 'cli']]],
                ['reading', true, true, 'off', []],
                ['settings', true, false, null, []],
                ['terminal', true, false, null, []],
                ['gone', false, false, 'on', []],
            ],
            array_map(static fn (array $app): array => [
                $app['app'], $app['in_catalog'], $app['managed'], $app['state'],
                self::sorted(array_map(static fn (array $g): array => [$g['type'], $g['id'], $g['name'], $g['by']], $app['grants']), [['user', self::EDITOR_A, 'editor@a.test', 'cli:cloud'], ['role', $role, 'editors', 'cli']]),
            ], $answer['apps']),
        );
        self::assertSame(
            [['reading', 'state', 'off', 'cli'], ['notes', 'grant', 'role:' . $role, 'cli']],
            array_map(static fn (array $e): array => [$e['app'], $e['action'], $e['detail'], $e['actor_id']], $answer['events']),
            'the last two changes, newest first',
        );

        [, $one] = $this->json(new AppAccessCommand(), ['--tenant' => 'site-a', '--app' => 'notes', '--events' => '1']);
        self::assertSame(['notes'], array_column($one['apps'], 'app'));
        self::assertSame([['notes', 'grant']], array_map(static fn (array $e): array => [$e['app'], $e['action']], $one['events']), 'the last change of that app, not the site\'s last');
        for ($i = 1; $i <= 500; $i++) {
            $this->orm->getAdapter()->execute(sprintf("INSERT INTO platform_app_access_event (id, tenant_id, app, action, detail, actor_id, occurred_at, seq) VALUES ('e-%d', 'site-a', 'reading', 'state', 'on', 'cli', '2026-12-21 00:00:00', %d)", $i, 9_000_000_000_000_000 + $i));
        }
        [, $later] = $this->json(new AppAccessCommand(), ['--tenant' => 'site-a', '--app' => 'notes', '--events' => '1']);
        /** @var list<array{app: string, action: string}> $events */
        $events = $later['events'];
        self::assertSame([['notes', 'grant']], array_map(static fn (array $e): array => [$e['app'], $e['action']], $events), 'five hundred changes of another app since do not hide it (review, platform-user#28)');

        $text = $this->exec(new AppAccessCommand(), ['--tenant' => 'site-a', '--app' => 'notes'])->getDisplay();
        self::assertStringContainsString('notes: restricted', $text);
        self::assertStringContainsString('granted to user editor@a.test (by cli:cloud,', $text);
        self::assertStringContainsString('granted to role editors (by cli,', $text);
    }

    #[Test]
    public function app_access_for_a_user_says_what_the_rule_every_door_asks_says(): void
    {
        $this->json(new AppSiteCommand(), ['--tenant' => 'site-a', '--app' => 'notes', '--state' => 'restricted']);
        $this->json(new AppSiteCommand(), ['--tenant' => 'site-a', '--app' => 'reading', '--state' => 'off']);

        $verdicts = function (string $email): array {
            [$status, $answer] = $this->json(new AppAccessCommand(), ['--tenant' => 'site-a', '--user' => $email]);
            self::assertSame(AppConsole::DONE, $status);

            return [$answer['user']['as'], array_column($answer['apps'], 'verdict', 'app')];
        };

        self::assertSame(['admin', ['notes' => 'granted', 'reading' => 'refused', 'settings' => 'unmanaged', 'terminal' => 'refused']], $verdicts('admin@a.test'));
        self::assertSame(['account', ['notes' => 'refused', 'reading' => 'refused', 'settings' => 'unmanaged', 'terminal' => 'refused']], $verdicts('editor@a.test'));
        $this->json(new AppGrantCommand(), ['--tenant' => 'site-a', '--app' => 'notes', '--user' => 'editor@a.test']);
        self::assertSame(['account', ['notes' => 'granted', 'reading' => 'refused', 'settings' => 'unmanaged', 'terminal' => 'refused']], $verdicts('editor@a.test'));
        $this->json(new AppSiteCommand(), ['--tenant' => 'site-a', '--app' => 'reading', '--clear' => true]);
        self::assertSame('unmanaged', $verdicts('member@a.test')[1]['reading'], 'the site says nothing: the module rule decides');

        // The door's own question for the same people on the same site gives the same words.
        $door = GateHarness::apps($this->access(), GateHarness::site(GateHarness::tenant('site-a'), true));
        $editor = new UserPrincipal($this->users->findById(self::EDITOR_A) ?? self::fail('no editor'));
        $admin = new UserPrincipal($this->users->findById(self::ADMIN_A) ?? self::fail('no admin'));
        self::assertSame(
            [AppAccessDecision::Granted, AppAccessDecision::Unmanaged, AppAccessDecision::Refused, AppAccessDecision::Granted],
            [$door->decide('notes', $editor), $door->decide('reading', $editor), $door->decide('terminal', $admin), $door->decide('notes', $admin)],
        );

        [, $answer] = $this->json(new AppAccessCommand(), ['--tenant' => 'site-a', '--app' => 'notes', '--user' => 'editor@a.test']);
        self::assertSame(['id' => self::EDITOR_A, 'email' => 'editor@a.test', 'role' => 'editor', 'as' => 'account'], $answer['user']);
        self::assertSame("The verdict is the site's word (granted, refused, or unmanaged: the module rule decides); the ceilings of the account's role still apply.", $answer['verdict_is']);
        [$status, $other] = $this->json(new AppAccessCommand(), ['--tenant' => 'site-a', '--user' => 'editor@b.test']);
        self::assertSame([AppConsole::REFUSED, "No single account of site 'site-a' has the address 'editor@b.test'. user:list shows them."], [$status, $other['error']]);
    }

    #[Test]
    public function every_change_is_recorded_with_the_cli_actor_who_is_the_owner(): void
    {
        $this->json(new AppSiteCommand(), ['--tenant' => 'site-a', '--app' => 'notes', '--state' => 'restricted']);
        $this->json(new AppGrantCommand(), ['--tenant' => 'site-a', '--app' => 'notes', '--user' => 'editor@a.test']);
        $this->json(new AppRevokeCommand(), ['--tenant' => 'site-a', '--app' => 'notes', '--user' => 'editor@a.test']);
        $this->json(new AppSiteCommand(), ['--tenant' => 'site-a', '--app' => 'notes', '--clear' => true]);
        // Nothing changed: nothing recorded.
        $this->json(new AppSiteCommand(), ['--tenant' => 'site-a', '--app' => 'notes', '--clear' => true]);

        self::assertSame(
            [['notes', 'state', '', 'cli'], ['notes', 'revoke', 'user:' . self::EDITOR_A, 'cli'], ['notes', 'grant', 'user:' . self::EDITOR_A, 'cli'], ['notes', 'state', 'restricted', 'cli']],
            array_map(static fn (array $e): array => [$e['app'], $e['action'], $e['detail'], $e['actor_id']], $this->store->events('site-a')),
        );
        self::assertSame('cli', AppAccessStore::CLI_ACTOR);
    }

    #[Test]
    public function by_label_is_recorded_and_a_malformed_one_is_refused(): void
    {
        $longest = str_repeat('a', 32);
        [$status, $answer] = $this->json(new AppSiteCommand(), ['--tenant' => 'site-a', '--app' => 'notes', '--state' => 'off', '--by' => $longest]);
        self::assertSame([AppConsole::DONE, 'cli:' . $longest, 36], [$status, $answer['actor'], strlen($answer['actor'])]);
        [, $grant] = $this->json(new AppGrantCommand(), ['--tenant' => 'site-a', '--app' => 'reading', '--user' => 'member@a.test', '--by' => 'cloud-agent-7']);
        self::assertSame('cli:cloud-agent-7', $grant['actor']);
        self::assertSame(
            [['reading', 'cli:cloud-agent-7'], ['notes', 'cli:' . $longest]],
            array_map(static fn (array $e): array => [$e['app'], $e['actor_id']], $this->store->events('site-a')),
        );
        self::assertSame('cli:cloud-agent-7', $this->store->grants('site-a')[0]['created_by']);

        foreach ([str_repeat('a', 33), 'Cloud', 'a b', 'a:b', ''] as $label) {
            [$status, $answer] = $this->json(new AppSiteCommand(), ['--tenant' => 'site-a', '--app' => 'notes', '--state' => 'on', '--by' => $label]);
            self::assertSame(
                [AppConsole::REFUSED, ['ok' => false, 'kind' => 'invalid', 'error' => "--by is a label of 1 to 32 characters (a-z, 0-9, -), not '{$label}': it is recorded as cli:<label>, which must fit 36 characters."]],
                [$status, $answer],
                $label,
            );
        }
        self::assertSame(['notes' => AppSiteState::Off], $this->store->states('site-a'), 'a refused label wrote nothing');
    }

    #[Test]
    public function tenant_is_required_with_tenancy_and_its_root_site_is_not_addressable(): void
    {
        $required = '--tenant=<site id> is required: this install has more than one site (its root site is not addressable here).';
        $root = 'The root site of an install with more than one site is not addressable here: name a site with --tenant=<site id>.';
        $cases = [
            [new AppSiteCommand(), ['--app' => 'notes', '--state' => 'off'], $required],
            [new AppGrantCommand(), ['--app' => 'notes', '--user' => 'editor@a.test'], $required],
            [new AppRevokeCommand(), ['--app' => 'notes', '--user' => 'editor@a.test'], $required],
            [new AppAccessCommand(), [], $required],
            [new AppSiteCommand(), ['--tenant' => '', '--app' => 'notes', '--state' => 'off'], $root],
            [new AppListCommand(), ['--tenant' => ''], $root],
            [new AppAccessCommand(), ['--tenant' => ''], $root],
            [new AppSiteCommand(), ['--tenant' => ' site-a', '--app' => 'notes', '--state' => 'off'], "' site-a' is not a site id (at most 64 characters, no surrounding spaces)."],
        ];
        foreach ($cases as $i => [$command, $options, $message]) {
            [$status, $answer] = $this->json($command, $options);
            self::assertSame([AppConsole::REFUSED, ['ok' => false, 'kind' => 'invalid', 'error' => $message]], [$status, $answer], $command->getName() . ' #' . $i);
        }
        foreach (['', 'site-a', ' site-a'] as $site) {
            self::assertSame([], $this->store->states($site), 'nothing was written');
        }
    }

    #[Test]
    public function without_tenancy_the_site_is_the_one_there_is_and_naming_one_is_refused(): void
    {
        $this->tenancy = false;
        $this->users->save(new PlatformUser(id: '0192f6a0-0000-7000-8000-0000000000d2', email: 'editor@single.test', passwordHash: 'x', tenantId: '', role: UserRole::Editor));

        [$status, $answer] = $this->json(new AppSiteCommand(), ['--app' => 'notes', '--state' => 'restricted']);
        self::assertSame(
            [AppConsole::DONE, ['ok' => true, 'tenant' => '', 'tenant_checked' => true, 'app' => 'notes', 'state' => 'restricted', 'changed' => true, 'actor' => 'cli', 'notices' => []]],
            [$status, $answer],
        );
        self::assertSame(['notes' => AppSiteState::Restricted], $this->store->states(''));
        [$status, $grant] = $this->json(new AppGrantCommand(), ['--app' => 'notes', '--user' => 'editor@single.test']);
        self::assertSame([AppConsole::DONE, true, ''], [$status, $grant['changed'], $grant['tenant']]);
        [, $list] = $this->json(new AppListCommand(), []);
        self::assertSame(['', 'restricted', 1], [$list['tenant'], $list['apps'][0]['state'], $list['apps'][0]['grants']], 'the one site\'s state without being asked');
        [, $access] = $this->json(new AppAccessCommand(), ['--user' => 'editor@single.test', '--app' => 'notes']);
        self::assertSame(['account', 'granted'], [$access['user']['as'], $access['apps'][0]['verdict']]);
        self::assertStringContainsString("notes on this install's site: restricted, as it was (by cli).", $this->exec(new AppSiteCommand(), ['--app' => 'notes', '--state' => 'restricted'])->getDisplay());

        [$status, $named] = $this->json(new AppSiteCommand(), ['--tenant' => 'site-a', '--app' => 'notes', '--state' => 'off']);
        self::assertSame(
            [AppConsole::REFUSED, ['ok' => false, 'kind' => 'invalid', 'error' => 'This install has one site: leave --tenant out.']],
            [$status, $named],
        );
        self::assertSame([], $this->store->states('site-a'));
    }

    #[Test]
    public function a_named_site_is_written_without_being_checked_and_the_answer_says_so(): void
    {
        // No account, no role, and no tenant directory is bound: nobody can say whether there is such a site.
        [$status, $answer] = $this->json(new AppSiteCommand(), ['--tenant' => 'made-at-runtime', '--app' => 'notes', '--state' => 'off']);

        self::assertSame(AppConsole::DONE, $status);
        self::assertSame([false, ["site 'made-at-runtime' was not checked against the install's sites"]], [$answer['tenant_checked'], $answer['notices']]);
        self::assertSame(['notes' => AppSiteState::Off], $this->store->states('made-at-runtime'));
        self::assertStringContainsString(
            "site 'made-at-runtime' was not checked against the install's sites",
            $this->exec(new AppSiteCommand(), ['--tenant' => 'made-at-runtime', '--app' => 'notes', '--state' => 'on'])->getDisplay(),
            'said in text too',
        );
    }

    /** tk-app-access-tenant-directory: a typo in --tenant wrote rows for a site that is not there, and said it was done. */
    #[Test]
    public function a_site_the_install_does_not_have_is_refused_unless_said_so(): void
    {
        $this->directory = new class implements TenantDirectoryInterface {
            public function exists(string $tenantId): bool
            {
                return $tenantId === 'site-a';
            }

            public function isActive(string $tenantId): bool
            {
                return false; // suspended: its access may still be set
            }
        };

        [$status, $known] = $this->json(new AppSiteCommand(), ['--tenant' => 'site-a', '--app' => 'notes', '--state' => 'off']);
        self::assertSame([AppConsole::DONE, true, []], [$status, $known['tenant_checked'], $known['notices']]);

        $refusal = ['ok' => false, 'kind' => 'refused', 'error' => "This install has no site 'site-z'. tenant:list shows them; --unknown-tenant goes on with a site that is not there yet, or no longer."];
        $calls = [
            [AppListCommand::class, []],
            [AppSiteCommand::class, ['--app' => 'notes', '--state' => 'off']],
            [AppGrantCommand::class, ['--app' => 'notes', '--role' => 'press']],
            [AppRevokeCommand::class, ['--app' => 'notes', '--role' => 'press']],
            [AppAccessCommand::class, []],
        ];
        $this->roles->create('', 'press', []);
        foreach ($calls as [$command, $options]) {
            self::assertSame([AppConsole::REFUSED, $refusal], $this->json(new $command(), $options + ['--tenant' => 'site-z']), $command);
        }
        self::assertSame([], $this->store->states('site-z'));

        foreach ($calls as [$command, $options]) {
            [$status, $answer] = $this->json(new $command(), $options + ['--tenant' => 'site-z', '--unknown-tenant' => true]);
            self::assertSame([AppConsole::DONE, true, ["this install has no site 'site-z'"]], [$status, $answer['tenant_checked'], $answer['notices']], $command);
        }
        self::assertSame(['notes' => AppSiteState::Off], $this->store->states('site-z'));
    }

    /** Review, platform-user#28: what the sites keep was read; only the history is not there. */
    #[Test]
    public function a_missing_history_says_only_that(): void
    {
        $this->json(new AppSiteCommand(), ['--tenant' => 'site-a', '--app' => 'notes', '--state' => 'off']);
        $this->orm->getAdapter()->execute('DROP TABLE platform_app_access_event');

        [$status, $answer] = $this->json(new AppAccessCommand(), ['--tenant' => 'site-a', '--app' => 'notes', '--events' => '1']);
        /** @var array{apps: list<array{state: ?string}>, events: list<mixed>, notices: list<string>} $answer */

        self::assertSame(
            [AppConsole::DONE, 'off', [], [self::UNCHECKED, 'the app access history is missing: no change is shown (run bin/semitexa orm:sync)']],
            [$status, $answer['apps'][0]['state'], $answer['events'], $answer['notices']],
        );
    }

    /** Review, platform-user#28: a byte that is not UTF-8 in what was given still gets a JSON refusal. */
    #[Test]
    public function json_refuses_a_label_that_is_not_utf8(): void
    {
        $tester = $this->exec(new AppSiteCommand(), ['--tenant' => 'site-a', '--app' => 'notes', '--state' => 'off', '--by' => "a\xFF", '--json' => true]);

        self::assertSame(
            [AppConsole::REFUSED, ['ok' => false, 'kind' => 'invalid', 'error' => "--by is a label of 1 to 32 characters (a-z, 0-9, -), not 'a\u{FFFD}': it is recorded as cli:<label>, which must fit 36 characters."]],
            [$tester->getStatusCode(), json_decode($tester->getDisplay(), true, 16, JSON_THROW_ON_ERROR)],
        );
    }

    #[Test]
    public function json_is_one_object_and_text_escapes_what_it_was_given(): void
    {
        $done = $this->exec(new AppSiteCommand(), ['--tenant' => 'site-a', '--app' => 'notes', '--state' => 'off', '--json' => true])->getDisplay();
        self::assertSame(
            "{\n    \"ok\": true,\n    \"tenant\": \"site-a\",\n    \"tenant_checked\": false,\n    \"app\": \"notes\",\n    \"state\": \"off\",\n    \"changed\": true,\n    \"actor\": \"cli\",\n    \"notices\": [\n        \"site 'site-a' was not checked against the install's sites\"\n    ]\n}\n",
            $done,
        );
        $refused = $this->exec(new AppSiteCommand(), ['--tenant' => 'site-a', '--app' => '<info>x</info>', '--state' => 'off', '--json' => true])->getDisplay();
        self::assertSame("{\n    \"ok\": false,\n    \"kind\": \"refused\",\n    \"error\": \"There is no app '<info>x</info>' in this install. app:list shows them.\"\n}\n", $refused);

        $text = $this->exec(new AppSiteCommand(), ['--tenant' => 'site-a', '--app' => '<info>x</info>', '--state' => 'off'])->getDisplay();
        self::assertSame("There is no app '<info>x</info>' in this install. app:list shows them.\n", $text, 'a name is printed as it was given, not read as a style tag');
    }

    #[Test]
    public function exit_codes_are_0_done_1_refused_or_invalid_2_internal(): void
    {
        self::assertSame([0, 1, 2], [AppConsole::DONE, AppConsole::REFUSED, AppConsole::INTERNAL]);
        self::assertSame(0, $this->exec(new AppSiteCommand(), ['--tenant' => 'site-a', '--app' => 'notes', '--state' => 'off'])->getStatusCode());
        self::assertSame(1, $this->exec(new AppSiteCommand(), ['--tenant' => 'site-a', '--app' => 'settings', '--state' => 'off'])->getStatusCode(), 'refused');
        self::assertSame(1, $this->exec(new AppSiteCommand(), ['--tenant' => 'site-a', '--app' => 'notes', '--state' => 'maybe'])->getStatusCode(), 'invalid');

        // A stored word this code does not know: the store throws, and that is no refusal.
        $this->orm->getAdapter()->execute("UPDATE platform_app_site SET state = 'paused' WHERE tenant_id = 'site-a'");
        [$status, $answer] = $this->json(new AppAccessCommand(), ['--tenant' => 'site-a']);
        self::assertSame(
            [2, ['ok' => false, 'kind' => 'internal', 'error' => "Site 'site-a' keeps an unknown state 'paused' for the app 'notes'."]],
            [$status, $answer],
        );
    }

    #[Test]
    public function tables_not_there_yet_are_said_cleanly_and_a_write_fails_as_internal(): void
    {
        foreach (['platform_app_site', 'platform_app_grant', 'platform_app_access_event'] as $table) {
            $this->orm->getAdapter()->execute('DROP TABLE ' . $table);
        }
        $notice = 'the app access tables are missing: every site keeps its module rule (run bin/semitexa orm:sync)';

        [$status, $list] = $this->json(new AppListCommand(), ['--tenant' => 'site-a']);
        self::assertSame([AppConsole::DONE, true, [self::UNCHECKED, $notice]], [$status, $list['ok'], $list['notices']]);
        self::assertSame([[null, 0], [null, 0], [null, 0], [null, 0]], array_map(static fn (array $app): array => [$app['state'], $app['grants']], $list['apps']));
        [$status, $access] = $this->json(new AppAccessCommand(), ['--tenant' => 'site-a', '--events' => '5']);
        self::assertSame([AppConsole::DONE, [self::UNCHECKED, $notice], []], [$status, $access['notices'], $access['events']]);

        [$status, $write] = $this->json(new AppSiteCommand(), ['--tenant' => 'site-a', '--app' => 'notes', '--state' => 'off']);
        self::assertSame(
            [AppConsole::INTERNAL, ['ok' => false, 'kind' => 'internal', 'error' => 'The app access tables are missing: run bin/semitexa orm:sync.']],
            [$status, $write],
        );
    }

    #[Test]
    public function one_command_run_twice_in_a_long_process_keeps_nothing_of_the_first_run(): void
    {
        $command = new AppAccessCommand();
        $this->json(new AppSiteCommand(), ['--tenant' => 'site-a', '--app' => 'notes', '--state' => 'restricted']);
        $this->json(new AppGrantCommand(), ['--tenant' => 'site-a', '--app' => 'notes', '--user' => 'editor@a.test']);

        [, $first] = $this->json($command, ['--tenant' => 'site-a', '--app' => 'notes', '--user' => 'editor@a.test']);
        // Another process takes the grant back and turns the app off, behind this one's back.
        $this->orm->getAdapter()->execute("DELETE FROM platform_app_grant WHERE tenant_id = 'site-a'");
        [, $second] = $this->json($command, ['--tenant' => 'site-a', '--app' => 'notes', '--user' => 'editor@a.test']);
        $this->orm->getAdapter()->execute("UPDATE platform_app_site SET state = 'off' WHERE tenant_id = 'site-a'");
        [, $third] = $this->json($command, ['--tenant' => 'site-b', '--app' => 'notes']);
        [, $fourth] = $this->json($command, ['--tenant' => 'site-a', '--app' => 'notes', '--user' => 'admin@a.test']);

        self::assertSame(['granted', 1], [$first['apps'][0]['verdict'], count($first['apps'][0]['grants'])]);
        self::assertSame(['refused', 0], [$second['apps'][0]['verdict'], count($second['apps'][0]['grants'])], 'the revoke is seen by the next run');
        self::assertSame(['site-b', null, false], [$third['tenant'], $third['apps'][0]['state'], array_key_exists('user', $third)], 'neither the site nor the account of the run before');
        self::assertSame(['off', 'refused', 'admin'], [$fourth['apps'][0]['state'], $fourth['apps'][0]['verdict'], $fourth['user']['as']]);
        self::assertNull(CurrentRequestStore::get(), 'a console run binds no request');
    }

    /** @param list<class-string> $classes */
    private function useApps(array $classes): void
    {
        $catalog = new AppCatalog(classes: $classes);
        CurrentAppAccess::useCatalog($catalog);
        $this->store = new AppAccessStore();
        (new \ReflectionProperty(AppAccessStore::class, 'orm'))->setValue($this->store, $this->orm);
        (new \ReflectionProperty(AppAccessStore::class, 'users'))->setValue($this->store, $this->users);
        $this->store->useCatalog($catalog);
    }

    private function access(): StoredAppAccess
    {
        $access = new StoredAppAccess();
        (new \ReflectionProperty(StoredAppAccess::class, 'store'))->setValue($access, $this->store);

        return $access;
    }

    /** @param array<string, mixed> $options */
    private function exec(Command $command, array $options): CommandTester
    {
        $site = GateHarness::site(null, $this->tenancy);
        $console = new AppConsole();
        foreach ([
            'store' => $this->store,
            'apps' => GateHarness::apps($this->access(), $site),
            'site' => $site,
            'users' => $this->users,
            'roles' => $this->roles,
        ] as $property => $value) {
            (new \ReflectionProperty(AppConsole::class, $property))->setValue($console, $value);
        }
        if ($this->directory !== null) {
            (new \ReflectionProperty(AppConsole::class, 'directory'))->setValue($console, $this->directory);
        }
        (new \ReflectionProperty($command, 'console'))->setValue($command, $console);
        $tester = new CommandTester($command);
        $tester->execute($options, ['interactive' => false]);

        return $tester;
    }

    /**
     * @param array<string, mixed> $options
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function json(Command $command, array $options): array
    {
        $tester = $this->exec($command, $options + ['--json' => true]);
        $decoded = json_decode($tester->getDisplay(), true, 16, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded, $tester->getDisplay());

        return [$tester->getStatusCode(), $decoded];
    }

    /**
     * $rows in the order of $order: the store lists grants by subject id, which a test does not choose.
     *
     * @param list<list<string>> $rows
     * @param list<list<string>> $order
     * @return list<list<string>>
     */
    private static function sorted(array $rows, array $order): array
    {
        usort($rows, static fn (array $a, array $b): int => array_search($a, $order, true) <=> array_search($b, $order, true));

        return $rows;
    }
}

#[AsApp(name: 'notes', title: 'Notes', entry: '/os/app/notes')]
final class ConsoleNotesApp
{
}

#[AsApp(name: 'notes', title: 'Notes twin', entry: '/os/app/notes-twin')]
final class ConsoleNotesTwinApp
{
}

#[AsApp(name: 'reading', title: 'Reading', entry: '/os/app/reading', audience: ToolAudience::Members)]
final class ConsoleReadingApp
{
}

#[AsApp(name: 'terminal', title: 'Terminal', entry: '/os/app/terminal', operatorOnly: true)]
final class ConsoleTerminalApp
{
}

#[AsApp(name: 'settings', title: 'Settings', entry: '/os/app/settings', essential: true)]
final class ConsoleSettingsApp
{
}

final class AppConsoleUsers implements PlatformUserRepositoryInterface
{
    /** @var array<string, PlatformUser> */
    private array $rows = [];

    public function findById(string $id): ?PlatformUser
    {
        return $this->rows[$id] ?? null;
    }

    public function findByEmail(string $email, ?string $tenantId = null): ?PlatformUser
    {
        $found = array_values(array_filter(
            $this->rows,
            static fn (PlatformUser $user): bool => $user->getEmail() === $email && ($tenantId === null || $user->getTenantId() === $tenantId),
        ));

        // As the repository: an address of two sites names nobody when no site was said.
        return count($found) === 1 ? $found[0] : null;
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
