<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Tests\Unit\Pipeline;

use Semitexa\Core\Auth\ActsForAccountInterface;
use Semitexa\Core\Auth\AuthenticatableInterface;
use Semitexa\Core\Auth\AuthResult;
use Semitexa\Core\Discovery\DiscoveredRoute;
use Semitexa\Core\HttpResponse;
use Semitexa\Core\Pipeline\RequestPipelineContext;
use Semitexa\Core\Request;
use Semitexa\Core\Tenant\Layer\TenantLayerInterface;
use Semitexa\Core\Tenant\Layer\TenantLayerValueInterface;
use Semitexa\Core\Tenant\TenancyBootstrapperInterface;
use Semitexa\Core\Tenant\TenantContextInterface;
use Semitexa\Core\Tenant\TenantContextStoreInterface;
use Semitexa\Core\Tool\AppAccessInterface;
use Semitexa\Core\Tool\AppAccessSubject;
use Semitexa\Core\Tool\AppAccessSubjectSourceInterface;
use Semitexa\Core\Tool\AppCatalog;
use Semitexa\Core\Tool\AppSiteState;
use Semitexa\Core\Tool\AsApp;
use Semitexa\Core\Tool\PartOfApp;
use Semitexa\Platform\User\Application\Service\CurrentAppAccess;
use Semitexa\Platform\User\Application\Service\RequestSite;
use Semitexa\Platform\User\Auth\UserPrincipal;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Semitexa\Platform\User\Pipeline\AppAccessGate;

/** What the gate's tests build it from: a site, a principal, a route, and the apps of a small install. */
final class GateHarness
{
    public const OWNER = '0192f6a0-0000-7000-8000-000000000000';
    public const ADMIN_A = '0192f6a0-0000-7000-8000-0000000000a1';
    public const EDITOR_A = '0192f6a0-0000-7000-8000-0000000000a2';
    public const MEMBER_A = '0192f6a0-0000-7000-8000-0000000000a3';

    /**
     * Every static of what these tests change: the memo flags, the catalog and its route memo,
     * the current request, the per-request resetters, the coroutine store and the logger. Call it
     * in setUp before anything changes them; the closure puts them back in tearDown.
     */
    public static function processState(): \Closure
    {
        $saved = [];
        foreach ([
            \Semitexa\Platform\User\Application\Service\StoredAppAccess::class,
            \Semitexa\Platform\User\Application\Service\AppAccessStore::class,
            CurrentAppAccess::class,
            \Semitexa\Core\Lifecycle\CurrentRequestStore::class,
            \Semitexa\Core\Lifecycle\PerRequestStateRegistry::class,
            \Semitexa\Core\Support\CoroutineLocal::class,
            \Semitexa\Core\Log\StaticLoggerBridge::class,
        ] as $class) {
            foreach ((new \ReflectionClass($class))->getProperties(\ReflectionProperty::IS_STATIC) as $property) {
                $saved[] = [$property, $property->getValue()];
            }
        }

        return static function () use ($saved): void {
            foreach ($saved as [$property, $value]) {
                $property->setValue(null, $value);
            }
        };
    }

    public static function catalog(): AppCatalog
    {
        return new AppCatalog(classes: [
            GateNotesApp::class, GateSettingsApp::class, GateTerminalApp::class, GateTwinOneApp::class, GateTwinTwoApp::class,
            GateNotesApiPayload::class, GateOrphanPayload::class, GateTwinPayload::class,
        ]);
    }

    /**
     * @param TenantContextInterface|null $site the context the request resolved; null for none
     * @param bool|null $tenancy whether tenancy is on; null for an install without the package
     */
    public static function site(?TenantContextInterface $site, ?bool $tenancy): RequestSite
    {
        $requestSite = new RequestSite();
        (new \ReflectionProperty(RequestSite::class, 'tenants'))->setValue($requestSite, new class ($site) implements TenantContextStoreInterface {
            public function __construct(private ?TenantContextInterface $context) {}
            public function get(): TenantContextInterface { return $this->context ?? new \Semitexa\Core\Tenant\DefaultTenantContext(); }
            public function tryGet(): ?TenantContextInterface { return $this->context; }
            public function set(TenantContextInterface $context): void {}
            public function clear(): void {}
        });
        if ($tenancy !== null) {
            (new \ReflectionProperty(RequestSite::class, 'tenancy'))->setValue($requestSite, new class ($tenancy) implements TenancyBootstrapperInterface {
                public function __construct(private bool $enabled) {}
                public function isEnabled(): bool { return $this->enabled; }
                public function resolve(Request $request): ?HttpResponse { return null; }
            });
        }

        return $requestSite;
    }

    public static function gate(?AppAccessInterface $access, RequestSite $site): AppAccessGate
    {
        $gate = new AppAccessGate();
        (new \ReflectionProperty(AppAccessGate::class, 'apps'))->setValue($gate, self::apps($access, $site));

        return $gate;
    }

    public static function apps(?AppAccessInterface $access, RequestSite $site): CurrentAppAccess
    {
        $apps = new CurrentAppAccess();
        (new \ReflectionProperty(CurrentAppAccess::class, 'site'))->setValue($apps, $site);
        if ($access !== null) {
            (new \ReflectionProperty(CurrentAppAccess::class, 'access'))->setValue($apps, $access);
        }

        return $apps;
    }

    /** @param class-string $payload */
    public static function context(string $payload, string $path, ?AuthenticatableInterface $principal, string $method = 'GET', ?Request $request = null): RequestPipelineContext
    {
        $route = new DiscoveredRoute(
            path: $path,
            methods: [$method],
            name: null,
            requestClass: $payload,
            responseClass: null,
            handlers: [],
            type: 'http',
            transport: null,
            produces: null,
            consumes: null,
            module: 'Test',
        );
        $context = new RequestPipelineContext(new $payload(), $route, $request ?? new Request($method, $path, [], [], [], [], []));
        if ($principal !== null) {
            $context->authResult = AuthResult::success($principal);
        }

        return $context;
    }

    /**
     * A request whose sign-in failed and still names $principal: what a handler leaves when it
     * read who the credential was for and then turned it down.
     *
     * @param class-string $payload
     */
    public static function failedContext(string $payload, string $path, AuthenticatableInterface $principal, string $method = 'GET'): RequestPipelineContext
    {
        $context = self::context($payload, $path, null, $method);
        $context->authResult = new AuthResult(success: false, user: $principal, reason: 'expired');

        return $context;
    }

    public static function user(string $id, UserRole $role, string $site): UserPrincipal
    {
        return new UserPrincipal(new PlatformUser(id: $id, email: $id . '@example.test', passwordHash: 'x', tenantId: $site, role: $role));
    }

    public static function tenant(string $id): TenantContextInterface
    {
        return new GateTenant($id);
    }
}

final class GateTenant implements TenantContextInterface
{
    public function __construct(private string $id) {}
    public function getTenantId(): string { return $this->id; }
    public function isDefault(): bool { return false; }
    public function getLayer(TenantLayerInterface $layer): ?TenantLayerValueInterface { return null; }
    public function hasLayer(TenantLayerInterface $layer): bool { return false; }
}

/** What each site says and whom it granted, in memory; every read is counted. */
final class GateAccess implements AppAccessInterface
{
    /** @var array<string, array<string, AppSiteState>> site => app => state */
    public array $states = [];
    /** @var list<string> "site|app|account" */
    public array $grants = [];
    public int $reads = 0;
    public bool $down = false;

    public function siteState(string $app, string $tenantId): ?AppSiteState
    {
        $this->reads++;
        if ($this->down) {
            throw new \RuntimeException('SQLSTATE[HY000] [2002] Connection refused');
        }

        return $this->states[$tenantId][$app] ?? null;
    }

    public function granted(string $app, string $tenantId, string $accountId): bool
    {
        $this->reads++;

        return in_array("{$tenantId}|{$app}|{$accountId}", $this->grants, true);
    }
}

/** A personal access token: a service subject that acts for one account. */
final class GatePersonalToken implements AuthenticatableInterface, ActsForAccountInterface, AppAccessSubjectSourceInterface
{
    public function __construct(private ?string $account) {}
    public function getId(): string { return 'tok-1'; }
    public function getAuthIdentifierName(): string { return 'token_id'; }
    public function getAuthIdentifier(): string { return 'tok-1'; }
    public function actingAccountId(): ?string { return $this->account; }
    /** What it would like to be; an account it acts for is believed first. */
    public function appAccessSubject(?string $tenantId): AppAccessSubject { return AppAccessSubject::owner('tok-1'); }
}

/** A principal of some other package that this one cannot read. */
final class GateForeignPrincipal implements AuthenticatableInterface
{
    public function getId(): string { return 'os-desktop'; }
    public function getAuthIdentifierName(): string { return 'os_desktop'; }
    public function getAuthIdentifier(): string { return 'os-desktop'; }
}

/** A foreign principal that says who it is to the app rule. */
final class GateNamingPrincipal implements AuthenticatableInterface, AppAccessSubjectSourceInterface
{
    /** @var list<string|null> the sites it was asked about */
    public array $asked = [];
    public function getId(): string { return 'svc-1'; }
    public function getAuthIdentifierName(): string { return 'service_id'; }
    public function getAuthIdentifier(): string { return 'svc-1'; }
    public function appAccessSubject(?string $tenantId): AppAccessSubject
    {
        $this->asked[] = $tenantId;

        return $tenantId === null ? AppAccessSubject::guest() : AppAccessSubject::siteCredential($tenantId);
    }
}

#[AsApp(name: 'notes', title: 'Notes', entry: '/os/app/notes')]
final class GateNotesApp
{
}

#[AsApp(name: 'settings', title: 'Settings', entry: '/os/app/settings', essential: true)]
final class GateSettingsApp
{
}

#[AsApp(name: 'terminal', title: 'Terminal', entry: '/os/app/terminal', operatorOnly: true)]
final class GateTerminalApp
{
}

#[AsApp(name: 'twin', title: 'Twin', entry: '/os/app/twin-one')]
final class GateTwinOneApp
{
}

#[AsApp(name: 'twin', title: 'Twin', entry: '/os/app/twin-two')]
final class GateTwinTwoApp
{
}

/** A payload with no word about an app: it belongs to one by its route alone. */
final class GatePlainPayload
{
}

/** The Notes API, outside the app's entry path. */
#[PartOfApp(GateNotesApp::class)]
final class GateNotesApiPayload
{
}

/** Says it is part of a class that is no app. */
#[PartOfApp(GatePlainPayload::class)]
final class GateOrphanPayload
{
}

#[PartOfApp(GateTwinOneApp::class)]
final class GateTwinPayload
{
}
