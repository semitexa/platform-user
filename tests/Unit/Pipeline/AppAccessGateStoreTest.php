<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Tests\Unit\Pipeline;

require_once __DIR__ . '/GateHarness.php';

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Semitexa\Core\Lifecycle\CurrentRequestStore;
use Semitexa\Core\Pipeline\AuthCheck;
use Semitexa\Core\Pipeline\PipelineExecutor;
use Semitexa\Core\Pipeline\PipelineListenerRegistry;
use Semitexa\Core\Request;
use Semitexa\Core\Tool\AppAccessSubject;
use Semitexa\Core\Tool\AppSiteState;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\OrmManager;
use Semitexa\Platform\User\Application\Service\AppAccessStore;
use Semitexa\Platform\User\Application\Service\CurrentAppAccess;
use Semitexa\Platform\User\Application\Service\StoredAppAccess;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Exception\AppClosedException;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Semitexa\Platform\User\Pipeline\AppAccessGate;

/**
 * tk-app-access-gate over the real store and its per-request memo (SQLite in memory): a change
 * another worker wrote is seen by the next request, and by the next tick of an SSE stream.
 *
 * The change is written by SQL, as another worker's would arrive: a write through this worker's
 * own AppAccessStore drops the memo itself and would prove nothing about the gate.
 */
final class AppAccessGateStoreTest extends TestCase
{
    private const NOTES = '/os/app/notes';

    private OrmManager $orm;
    private AppAccessStore $store;
    private AppAccessGate $gate;

    /** Puts back every static these tests change (review, platform-user#28). */
    private \Closure $restoreProcessState;

    protected function setUp(): void
    {
        $this->restoreProcessState = GateHarness::processState();
        StoredAppAccess::clear();
        CurrentRequestStore::clear();
        // Each test is a worker that has not read the tables yet.
        (new \ReflectionProperty(StoredAppAccess::class, 'tablesSeen'))->setValue(null, false);
        CurrentAppAccess::useCatalog(GateHarness::catalog());
        $this->orm = new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true));

        $users = new GateUsers();
        $users->save(new PlatformUser(id: GateHarness::EDITOR_A, email: 'editor@a.test', passwordHash: 'x', tenantId: 'site-a', role: UserRole::Editor));
        $this->store = new AppAccessStore();
        (new \ReflectionProperty(AppAccessStore::class, 'orm'))->setValue($this->store, $this->orm);
        (new \ReflectionProperty(AppAccessStore::class, 'users'))->setValue($this->store, $users);
        $this->store->useCatalog(GateHarness::catalog());
        $access = new StoredAppAccess();
        (new \ReflectionProperty(StoredAppAccess::class, 'store'))->setValue($access, $this->store);
        $this->gate = GateHarness::gate($access, GateHarness::site(GateHarness::tenant('site-a'), true));
    }

    protected function tearDown(): void
    {
        StoredAppAccess::clear();
        CurrentRequestStore::clear();
        CurrentAppAccess::useCatalog(null);
        $this->orm->shutdown();
        ($this->restoreProcessState)();
    }

    #[Test]
    public function revoke_is_seen_by_the_next_request(): void
    {
        $this->restrictedAndGranted();

        self::assertSame('open', $this->request());
        self::assertSame('open', $this->request());
        $this->sql('DELETE FROM platform_app_grant');
        self::assertSame('closed:notes', $this->request());
    }

    #[Test]
    public function state_set_to_off_is_seen_by_the_next_request(): void
    {
        $this->createTables();

        self::assertSame('open', $this->request(), 'the site said nothing yet');
        $this->sql("INSERT INTO platform_app_site (id, tenant_id, app, state, updated_by, updated_at) VALUES ('s1', 'site-a', 'notes', 'off', 'o', '2026-12-21 00:00:00')");
        self::assertSame('closed:notes', $this->request());
        self::assertSame('closed:notes', $this->request('POST'));
        $this->sql("UPDATE platform_app_site SET tenant_id = 'site-b'");
        self::assertSame('open', $this->request(), 'site B\'s word is not site A\'s');
    }

    /** The stream's route is run again per tick by a real re-run executor, the whole AuthCheck phase. */
    #[Test]
    public function re_run_tick_after_a_revoke_is_refused(): void
    {
        $this->restrictedAndGranted();

        self::assertSame('open', $this->tick(new Request('GET', self::NOTES, [], [], [], [], [])));
        self::assertSame('open', $this->tick(new Request('GET', self::NOTES, [], [], [], [], [])));
        $this->sql('DELETE FROM platform_app_grant');
        self::assertSame('closed:notes', $this->tick(new Request('GET', self::NOTES, [], [], [], [], [])));
    }

    /**
     * The memo is bound to the request in CurrentRequestStore, which semitexa/authorization's gate
     * sets per run. Without that package the store still holds the request that opened the stream
     * on every tick, and the memo of the tick before would answer.
     */
    #[Test]
    public function re_run_tick_does_not_read_the_previous_ticks_memo_without_authorization_installed(): void
    {
        $this->restrictedAndGranted();
        CurrentRequestStore::set($opened = new Request('GET', self::NOTES, [], [], [], [], []));

        self::assertSame('open', $this->tick($opened, false));
        $this->sql('DELETE FROM platform_app_grant');
        self::assertSame($opened, CurrentRequestStore::get(), 'nothing told the store that a tick began');
        self::assertSame('closed:notes', $this->tick($opened, false));

        $this->sql("UPDATE platform_app_site SET state = 'on'");
        self::assertSame('open', $this->tick($opened, false), 'and a site that opens the app again is seen as soon');
    }

    #[Test]
    public function missing_tables_pass_as_no_rows(): void
    {
        self::assertSame('open', $this->request());
        self::assertSame('open', $this->request('POST'));
        self::assertFalse((new \ReflectionProperty(StoredAppAccess::class, 'tablesSeen'))->getValue(), 'an install before orm:sync keeps the rules it had');

        // Tables this worker has read and then lost are a failure: closed, not opened to all.
        $this->createTables();
        self::assertSame('open', $this->request());
        $this->sql('DROP TABLE platform_app_site');
        self::assertSame('closed:notes', $this->request());
    }

    private function request(string $method = 'GET'): string
    {
        $request = new Request($method, self::NOTES, [], [], [], [], []);
        CurrentRequestStore::set($request);

        return $this->outcome(fn () => $this->gate->handle(GateHarness::context(GatePlainPayload::class, self::NOTES, self::editor(), $method, $request)));
    }

    /** One tick of a held-open stream: a re-run executor over the route, with the gate its AuthCheck listener. */
    private function tick(Request $request, bool $authorizationInstalled = true): string
    {
        if ($authorizationInstalled) {
            CurrentRequestStore::set($request);
        }
        $registry = (new \ReflectionClass(PipelineListenerRegistry::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(PipelineListenerRegistry::class, 'listenersByPhase'))->setValue($registry, [
            AuthCheck::class => [['class' => AppAccessGate::class, 'phase' => AuthCheck::class, 'priority' => 6]],
        ]);
        (new \ReflectionProperty(PipelineListenerRegistry::class, 'built'))->setValue($registry, true);
        $container = new class ([PipelineListenerRegistry::class => $registry, AppAccessGate::class => $this->gate]) implements ContainerInterface {
            /** @param array<string, object> $services */
            public function __construct(private array $services) {}
            public function get(string $id): object { return $this->services[$id]; }
            public function has(string $id): bool { return isset($this->services[$id]); }
        };
        $context = GateHarness::context(GatePlainPayload::class, self::NOTES, self::editor(), 'GET', $request);

        $outcome = $this->outcome(static fn () => (new PipelineExecutor($container, $container, reRun: true))->execute($context));
        self::assertTrue($context->reRun, 'the executor ran it as a tick');

        return $outcome;
    }

    private function outcome(\Closure $run): string
    {
        try {
            $run();
        } catch (AppClosedException $e) {
            return 'closed:' . $e->headers()['X-Os-App-Closed'];
        }

        return 'open';
    }

    private function restrictedAndGranted(): void
    {
        $this->createTables();
        $owner = AppAccessSubject::owner(GateHarness::OWNER);
        self::assertTrue($this->store->setState($owner, 'site-a', 'notes', AppSiteState::Restricted));
        self::assertTrue($this->store->grant($owner, 'site-a', 'notes', AppAccessStore::USER, GateHarness::EDITOR_A));
    }

    private function createTables(): void
    {
        foreach ([
            'CREATE TABLE platform_role (id VARCHAR(36) PRIMARY KEY, tenant_id VARCHAR(64) NOT NULL, name VARCHAR(64) NOT NULL, permissions TEXT NOT NULL, created_at DATETIME NOT NULL, UNIQUE (tenant_id, name))',
            'CREATE TABLE platform_user_role (id VARCHAR(36) PRIMARY KEY, user_id VARCHAR(36) NOT NULL, role_id VARCHAR(36) NOT NULL, created_at DATETIME NOT NULL, UNIQUE (user_id, role_id))',
            'CREATE TABLE platform_app_site (id VARCHAR(36) PRIMARY KEY, tenant_id VARCHAR(64) NOT NULL, app VARCHAR(128) NOT NULL, state VARCHAR(16) NOT NULL, updated_by VARCHAR(36) NOT NULL, updated_at DATETIME NOT NULL, UNIQUE (tenant_id, app))',
            'CREATE TABLE platform_app_grant (id VARCHAR(36) PRIMARY KEY, tenant_id VARCHAR(64) NOT NULL, app VARCHAR(128) NOT NULL, subject_type VARCHAR(8) NOT NULL, subject_id VARCHAR(36) NOT NULL, created_by VARCHAR(36) NOT NULL, created_at DATETIME NOT NULL, UNIQUE (tenant_id, app, subject_type, subject_id))',
            'CREATE TABLE platform_app_access_event (id VARCHAR(36) PRIMARY KEY, tenant_id VARCHAR(64) NOT NULL, app VARCHAR(128) NOT NULL, action VARCHAR(16) NOT NULL, detail VARCHAR(64) NOT NULL, actor_id VARCHAR(36) NOT NULL, occurred_at DATETIME NOT NULL, seq BIGINT NOT NULL)',
        ] as $ddl) {
            $this->sql($ddl);
        }
    }

    private function sql(string $sql): void
    {
        $this->orm->getAdapter()->execute($sql);
    }

    private static function editor(): \Semitexa\Platform\User\Auth\UserPrincipal
    {
        return GateHarness::user(GateHarness::EDITOR_A, UserRole::Editor, 'site-a');
    }
}

final class GateUsers implements PlatformUserRepositoryInterface
{
    /** @var array<string, PlatformUser> */
    private array $rows = [];

    public function findById(string $id): ?PlatformUser
    {
        return $this->rows[$id] ?? null;
    }

    public function findByEmail(string $email, ?string $tenantId = null): ?PlatformUser
    {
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
