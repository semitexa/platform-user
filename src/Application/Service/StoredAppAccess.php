<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Application\Service;

use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Attribute\SatisfiesServiceContract;
use Semitexa\Core\Attribute\WorkerState;
use Semitexa\Core\Lifecycle\CurrentRequestStore;
use Semitexa\Core\Lifecycle\PerRequestStateRegistry;
use Semitexa\Core\Log\FallbackErrorLogger;
use Semitexa\Core\Request;
use Semitexa\Core\Support\CoroutineLocal;
use Semitexa\Core\Tool\AppAccessInterface;
use Semitexa\Core\Tool\AppSiteState;

/**
 * Where semitexa/core's AppAccessRule reads each site's app state and grants: {@see AppAccessStore}.
 *
 * A site's states and an account's granted apps are read once per request, two queries however
 * many apps the launcher asks about, and never kept past the request: a revoke is seen on the next
 * one, and on the next tick of an SSE stream, which re-runs its route with a new Request (the
 * memo is bound to that request, as semitexa/rbac's RbacDecisionCache is).
 *
 * Tables that are not there yet (an upgrade before orm:sync) read as no rows, the module rule the
 * sites had before, said at most once a minute. Any other failure is thrown: the rule refuses the
 * app to everyone but the owner.
 */
#[SatisfiesServiceContract(of: AppAccessInterface::class)]
final class StoredAppAccess implements AppAccessInterface
{
    private const KEY = '__platform_app_access';
    private const OWNER_KEY = '__platform_app_access_owner';
    private const REPORT_EVERY_SECONDS = 60;

    #[WorkerState('Records that the per-request resetter was registered once per worker; holds no request data.')]
    private static bool $registered = false;

    #[WorkerState('When this worker last logged that the app access tables are missing (unix time).')]
    private static int $reportedAt = 0;

    #[InjectAsReadonly]
    protected AppAccessStore $store;

    public function siteState(string $app, string $tenantId): ?AppSiteState
    {
        /** @var array<string, AppSiteState> $states */
        $states = $this->remembered('states:' . $tenantId, fn (): array => $this->store->states($tenantId));

        return $states[$app] ?? null;
    }

    public function granted(string $app, string $tenantId, string $accountId): bool
    {
        if ($accountId === '') {
            return false;
        }
        /** @var list<string> $apps */
        $apps = $this->remembered("grants:{$tenantId}\0{$accountId}", fn (): array => $this->store->appsGrantedTo($tenantId, $accountId));

        return in_array($app, $apps, true);
    }

    /** Forget what this request read: for a test, and for a write made in this request. */
    public static function clear(): void
    {
        CoroutineLocal::remove(self::KEY);
        CoroutineLocal::remove(self::OWNER_KEY);
    }

    /**
     * @param \Closure(): array<array-key, mixed> $read
     * @return array<array-key, mixed>
     */
    private function remembered(string $key, \Closure $read): array
    {
        self::ensureRegistered();
        self::dropIfRequestChanged();
        $entries = CoroutineLocal::get(self::KEY, []);
        $entries = is_array($entries) ? $entries : [];
        if (array_key_exists($key, $entries) && is_array($entries[$key])) {
            return $entries[$key];
        }
        try {
            $value = $read();
        } catch (\Throwable $e) {
            if (!self::isMissingTable($e)) {
                throw $e;
            }
            if (time() - self::$reportedAt >= self::REPORT_EVERY_SECONDS) {
                self::$reportedAt = time();
                FallbackErrorLogger::log('App access tables are missing; every site keeps its module rule (run bin/semitexa orm:sync?)', [
                    'error' => $e->getMessage(),
                ]);
            }
            $value = [];
        }
        $entries[$key] = $value;
        CoroutineLocal::set(self::KEY, $entries);

        return $value;
    }

    /** A table that does not exist, in MySQL (42S02), PostgreSQL (42P01) or SQLite words. */
    public static function isMissingTable(\Throwable $e): bool
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            $message = $cause->getMessage();
            if (str_contains($message, '42S02') || str_contains($message, '42P01') || str_contains($message, 'no such table')
                || (string) $cause->getCode() === '42S02' || (string) $cause->getCode() === '42P01') {
                return true;
            }
        }

        return false;
    }

    private static function dropIfRequestChanged(): void
    {
        $current = CurrentRequestStore::get();
        $owner = CoroutineLocal::get(self::OWNER_KEY);
        if (self::ownedBy($owner instanceof \WeakReference ? $owner : null, $current)) {
            return;
        }
        CoroutineLocal::remove(self::KEY);
        if ($current !== null) {
            CoroutineLocal::set(self::OWNER_KEY, \WeakReference::create($current));
        } else {
            CoroutineLocal::remove(self::OWNER_KEY);
        }
    }

    /** @param \WeakReference<object>|null $owner */
    private static function ownedBy(?\WeakReference $owner, ?Request $current): bool
    {
        if ($current === null) {
            return $owner === null;
        }

        return $owner !== null && $owner->get() === $current;
    }

    private static function ensureRegistered(): void
    {
        if (self::$registered) {
            return;
        }
        self::$registered = true;
        PerRequestStateRegistry::register('platform_app_access', static function (): void {
            self::clear();
        });
    }
}
