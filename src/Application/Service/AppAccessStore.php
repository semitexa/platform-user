<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Application\Service;

use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Attribute\WorkerState;
use Semitexa\Core\Tenant\TenantContextStoreInterface;
use Semitexa\Core\Tool\AppAccessSubject;
use Semitexa\Core\Tool\AppCatalog;
use Semitexa\Core\Tool\AppSiteState;
use Semitexa\Core\Tool\AsApp;
use Semitexa\Core\Tool\ToolAudience;
use Semitexa\Orm\Adapter\ServerCapability;
use Semitexa\Orm\Adapter\SqlIdentifier;
use Semitexa\Orm\Application\Service\Uuid7;
use Semitexa\Orm\OrmManager;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Exception\AppAccessRefusedException;
use Semitexa\Platform\User\Domain\Model\PlatformUser;

/**
 * Each site's app state and its grants (tk-app-access-store): what semitexa/core's AppAccessRule
 * reads through {@see StoredAppAccess}.
 *
 * Who may write is checked here, not in a window or a command, so every way in (the console, the
 * Apps window, an MCP tool, a host's own code) is held to it:
 *  - a site's state (off, on, restricted, or back to the module rule): the owner only;
 *  - a grant or a revoke: the owner, or an admin of that site.
 * Every change is recorded with its actor in `platform_app_access_event`, in the same call.
 *
 * A grant never lifts anyone: it is refused for a member and an app for staff, and the rule ignores
 * a role's ceiling in no case. An app for the operator only, an essential app, or one this install
 * does not allow is managed by no site. Taking a word back (a revoke, a state set to null) only
 * deletes, so it works for an app that has left the catalog or is no longer managed too.
 */
#[AsService]
final class AppAccessStore
{
    public const SITES = 'platform_app_site';
    public const GRANTS = 'platform_app_grant';
    public const EVENTS = 'platform_app_access_event';

    public const USER = 'user';
    public const ROLE = 'role';

    /** The actor the history names when an account or a role was deleted and took its grants with it. */
    public const CLEANUP = 'cleanup';

    /**
     * The actor of a change made from the console (app:site, app:grant, app:revoke): whoever has
     * the shell is the install's owner. A caller that names itself is `cli:<label>`.
     */
    public const CLI_ACTOR = 'cli';

    #[InjectAsReadonly]
    protected OrmManager $orm;

    #[InjectAsReadonly]
    protected PlatformUserRepositoryInterface $users;

    #[InjectAsReadonly(optional: true)]
    protected TenantContextStoreInterface $tenants;

    #[WorkerState('The apps of the running code, read once per worker; holds no request data.')]
    private ?AppCatalog $catalog = null;

    #[WorkerState('The last event sequence this worker wrote, so two changes in one microsecond still keep their order; holds no request data.')]
    private static int $lastSeq = 0;

    /**
     * Set what site $tenantId says about $app; null takes the word back (the module rule decides).
     * Taking it back only deletes a row, so it works for an app that is gone from the catalog or
     * that no site manages any more.
     *
     * @return bool false when the site already said that
     */
    public function setState(AppAccessSubject $actor, string $tenantId, string $app, ?AppSiteState $state): bool
    {
        if (!$actor->owner) {
            throw new AppAccessRefusedException('Only the owner of this install turns an app on, off or restricted on a site.');
        }
        self::assertTenant($tenantId);
        if ($state !== null) {
            $this->assertManaged($app);
        }

        try {
            $changed = $this->changeState($actor, $tenantId, $app, $state);
        } catch (\Throwable $e) {
            // Another owner's insert landed between the read and ours (the unique index stopped
            // it): the row is there now, so this one is an update. Anything else is thrown.
            if ($state === null || $this->storedState($tenantId, $app) === null) {
                throw $e;
            }
            $changed = $this->changeState($actor, $tenantId, $app, $state);
        }
        StoredAppAccess::clear();

        return $changed;
    }

    /** The read, the change and its record go together or not at all; the record says what was written. */
    private function changeState(AppAccessSubject $actor, string $tenantId, string $app, ?AppSiteState $state): bool
    {
        return (bool) $this->orm->getTransactionManager()->run(function () use ($actor, $tenantId, $app, $state): bool {
            $adapter = $this->orm->getQueryAdapter();
            $current = $this->storedState($tenantId, $app);
            if ($current === $state?->value) {
                return false;
            }
            if ($state === null) {
                $written = $adapter->execute(sprintf('DELETE FROM %s WHERE tenant_id = :tenant_id AND app = :app', SqlIdentifier::quote(self::SITES)), ['tenant_id' => $tenantId, 'app' => $app])->rowCount > 0;
            } else {
                $written = $current !== null && $adapter->execute(sprintf(
                    'UPDATE %s SET state = :state, updated_by = :by, updated_at = :at WHERE tenant_id = :tenant_id AND app = :app',
                    SqlIdentifier::quote(self::SITES),
                ), ['state' => $state->value, 'by' => $actor->accountId, 'at' => self::now(), 'tenant_id' => $tenantId, 'app' => $app])->rowCount > 0;
                if (!$written) {
                    // No row, or one taken back since the read.
                    $adapter->execute(sprintf(
                        'INSERT INTO %s (id, tenant_id, app, state, updated_by, updated_at) VALUES (:id, :tenant_id, :app, :state, :by, :at)',
                        SqlIdentifier::quote(self::SITES),
                    ), ['id' => Uuid7::generate(), 'tenant_id' => $tenantId, 'app' => $app, 'state' => $state->value, 'by' => $actor->accountId, 'at' => self::now()]);
                    $written = true;
                }
            }
            if ($written) {
                $this->record($actor->accountId, $tenantId, $app, 'state', $state->value ?? '');
            }

            return $written;
        });
    }

    /**
     * The stored word as it is, known to this code or not, so a row this code cannot read is
     * still replaced or taken back by the owner.
     *
     * @phpstan-impure setState() reads it again after a failed insert
     */
    private function storedState(string $tenantId, string $app): ?string
    {
        $row = $this->orm->getQueryAdapter()->execute(sprintf(
            'SELECT state FROM %s WHERE tenant_id = :tenant_id AND app = :app',
            SqlIdentifier::quote(self::SITES),
        ), ['tenant_id' => $tenantId, 'app' => $app])->fetchOne();

        return $row === null ? null : self::text($row['state'] ?? null);
    }

    /**
     * Grant $app on $tenantId to an account (`user`) or a stored role of that site or a shared one (`role`).
     *
     * @return bool false when it was granted already
     */
    public function grant(AppAccessSubject $actor, string $tenantId, string $app, string $subjectType, string $subjectId): bool
    {
        $this->assertMayGrant($actor, $tenantId, $app);
        $this->assertSubject($tenantId, $app, $subjectType, $subjectId);
        if ($this->holds($tenantId, $app, $subjectType, $subjectId)) {
            return false;
        }
        try {
            $this->orm->getTransactionManager()->run(function () use ($actor, $tenantId, $app, $subjectType, $subjectId): void {
                $this->holdSubject($subjectType, $subjectId);
                $this->orm->getQueryAdapter()->execute(sprintf(
                    'INSERT INTO %s (id, tenant_id, app, subject_type, subject_id, created_by, created_at) VALUES (:id, :tenant_id, :app, :type, :subject, :by, :at)',
                    SqlIdentifier::quote(self::GRANTS),
                ), ['id' => Uuid7::generate(), 'tenant_id' => $tenantId, 'app' => $app, 'type' => $subjectType, 'subject' => $subjectId, 'by' => $actor->accountId, 'at' => self::now()]);
                $this->record($actor->accountId, $tenantId, $app, 'grant', $subjectType . ':' . $subjectId);
                if (!$this->orm->getQueryAdapter()->supports(ServerCapability::LockingReads)) {
                    // SQLite: the insert made this the one writer, so what is read now holds until the
                    // commit; a subject deleted since the check takes the insert back (review, platform-user#28).
                    $this->assertSubject($tenantId, $app, $subjectType, $subjectId);
                }
            });
        } catch (\Throwable $e) {
            // The same grant made between the check and here: the unique index stopped it.
            if ($this->holds($tenantId, $app, $subjectType, $subjectId)) {
                return false;
            }
            throw $e;
        }
        StoredAppAccess::clear();

        return true;
    }

    /**
     * Take a grant back. It only deletes, so it works for an app that is gone from the catalog or
     * that no site manages any more: a grant left behind would count again if the app came back.
     *
     * @return bool false when it was not granted
     */
    public function revoke(AppAccessSubject $actor, string $tenantId, string $app, string $subjectType, string $subjectId): bool
    {
        $this->assertGrants($actor, $tenantId);
        $removed = (bool) $this->orm->getTransactionManager()->run(function () use ($actor, $tenantId, $app, $subjectType, $subjectId): bool {
            $removed = $this->orm->getQueryAdapter()->execute(sprintf(
                'DELETE FROM %s WHERE tenant_id = :tenant_id AND app = :app AND subject_type = :type AND subject_id = :subject',
                SqlIdentifier::quote(self::GRANTS),
            ), ['tenant_id' => $tenantId, 'app' => $app, 'type' => $subjectType, 'subject' => $subjectId])->rowCount > 0;
            if ($removed) {
                $this->record($actor->accountId, $tenantId, $app, 'revoke', $subjectType . ':' . $subjectId);
            }

            return $removed;
        });
        StoredAppAccess::clear();

        return $removed;
    }

    /**
     * @return array<string, AppSiteState> what site $tenantId says, by app
     *
     * @throws \UnexpectedValueException on a stored word this code does not know: read as no word
     *         it would open an app the site turned off or restricted, so the rule refuses instead
     */
    public function states(string $tenantId): array
    {
        $states = [];
        foreach ($this->orm->getQueryAdapter()->execute(sprintf(
            'SELECT app, state FROM %s WHERE tenant_id = :tenant_id ORDER BY app',
            SqlIdentifier::quote(self::SITES),
        ), ['tenant_id' => $tenantId])->fetchAll() as $row) {
            $app = self::text($row['app'] ?? null);
            $states[$app] = self::stateOf($tenantId, $app, $row['state'] ?? null);
        }

        return $states;
    }

    /**
     * What every site of the install says about $app, by site ('' is the root or the only one). A site
     * that says nothing is not in it. The owner's to ask: it names sites.
     *
     * @return array<string, AppSiteState>
     *
     * @throws \UnexpectedValueException on a stored word this code does not know
     */
    public function sites(AppAccessSubject $actor, string $app): array
    {
        if (!$actor->owner) {
            throw new AppAccessRefusedException('Only the owner of this install sees what every site says about an app.');
        }
        $sites = [];
        foreach ($this->orm->getQueryAdapter()->execute(sprintf(
            'SELECT tenant_id, state FROM %s WHERE app = :app ORDER BY tenant_id',
            SqlIdentifier::quote(self::SITES),
        ), ['app' => $app])->fetchAll() as $row) {
            $site = self::text($row['tenant_id'] ?? null);
            $sites[$site] = self::stateOf($site, $app, $row['state'] ?? null);
        }

        return $sites;
    }

    /**
     * The grants on $tenantId, of one app or of all.
     *
     * @return list<array{app: string, subject_type: string, subject_id: string, created_by: string, created_at: string}>
     */
    public function grants(string $tenantId, ?string $app = null): array
    {
        $sql = sprintf('SELECT app, subject_type, subject_id, created_by, created_at FROM %s WHERE tenant_id = :tenant_id', SqlIdentifier::quote(self::GRANTS));
        $params = ['tenant_id' => $tenantId];
        if ($app !== null) {
            $sql .= ' AND app = :app';
            $params['app'] = $app;
        }

        return array_values(array_map(static fn (array $row): array => [
            'app' => self::text($row['app'] ?? null),
            'subject_type' => self::text($row['subject_type'] ?? null),
            'subject_id' => self::text($row['subject_id'] ?? null),
            'created_by' => self::text($row['created_by'] ?? null),
            'created_at' => self::text($row['created_at'] ?? null),
        ], $this->orm->getQueryAdapter()->execute($sql . ' ORDER BY app, subject_type, subject_id', $params)->fetchAll()));
    }

    /**
     * The apps granted on $tenantId to $accountId, or to a role they hold there (the site's own
     * or a shared one): two tables, one query.
     *
     * An account of another site has none, whatever shared role it holds: a shared role granted on
     * site A opened the app to site B's account asked about site A. The owner has none either, the
     * rule opens every app to them before it asks.
     *
     * @return list<string>
     */
    public function appsGrantedTo(string $tenantId, string $accountId): array
    {
        if (!$this->isAccountOf($tenantId, $accountId)) {
            return [];
        }
        $rows = $this->orm->getQueryAdapter()->execute(sprintf(
            'SELECT DISTINCT g.app FROM %1$s g WHERE g.tenant_id = :tenant_id AND ('
            . "(g.subject_type = 'user' AND g.subject_id = :account) OR "
            . "(g.subject_type = 'role' AND g.subject_id IN (SELECT a.role_id FROM %2\$s a JOIN %3\$s r ON r.id = a.role_id WHERE a.user_id = :holder AND r.tenant_id IN ('', :role_tenant)))"
            . ') ORDER BY g.app',
            SqlIdentifier::quote(self::GRANTS),
            SqlIdentifier::quote(RoleStore::ASSIGNMENTS),
            SqlIdentifier::quote(RoleStore::ROLES),
        ), ['tenant_id' => $tenantId, 'account' => $accountId, 'holder' => $accountId, 'role_tenant' => $tenantId])->fetchAll();

        return array_values(array_map(static fn (array $row): string => self::text($row['app'] ?? null), $rows));
    }

    /**
     * Whether a grant on $tenantId can count for $accountId, as SiteAccess answers it for the
     * stored roles: an account counts on its own site only. '' is the one site of an install
     * without tenancy (no tenant context), where the account's own site is the only one there is;
     * with tenancy it is the root site, where no account but the owner acts.
     */
    public function isAccountOf(string $tenantId, string $accountId): bool
    {
        $user = $accountId === '' ? null : $this->users->findById($accountId);

        return $user !== null && $this->countsOn($tenantId, $user);
    }

    /**
     * {@see isAccountOf()} for whoever has read the account already.
     *
     * @internal to {@see AppGroups}
     */
    public function countsOn(string $tenantId, PlatformUser $user): bool
    {
        if ($user->isOwner()) {
            return false;
        }
        if ($tenantId === '') {
            return (isset($this->tenants) ? $this->tenants->tryGet() : null) === null;
        }

        return $user->getTenantId() === $tenantId;
    }

    /**
     * The changes on $tenantId, newest first; of $app only when it is given.
     *
     * @return list<array{app: string, action: string, detail: string, actor_id: string, occurred_at: string}>
     */
    public function events(string $tenantId, int $limit = 50, ?string $app = null): array
    {
        $rows = $this->orm->getQueryAdapter()->execute(sprintf(
            'SELECT app, action, detail, actor_id, occurred_at FROM %s WHERE tenant_id = :tenant_id%s ORDER BY seq DESC, id DESC LIMIT %d',
            SqlIdentifier::quote(self::EVENTS),
            $app === null ? '' : ' AND app = :app',
            max(1, min(500, $limit)),
        ), ['tenant_id' => $tenantId] + ($app === null ? [] : ['app' => $app]))->fetchAll();

        return array_values(array_map(static fn (array $row): array => [
            'app' => self::text($row['app'] ?? null),
            'action' => self::text($row['action'] ?? null),
            'detail' => self::text($row['detail'] ?? null),
            'actor_id' => self::text($row['actor_id'] ?? null),
            'occurred_at' => self::text($row['occurred_at'] ?? null),
        ], $rows));
    }

    /**
     * Record a change of a group ({@see AppGroups}) beside the grants, as a change of `group:<id>`.
     *
     * @internal
     */
    public function recordGroup(AppAccessSubject $actor, string $tenantId, string $groupId, string $action, string $detail): void
    {
        $this->record($actor->accountId, $tenantId, 'group:' . $groupId, $action, $detail);
    }

    /** An account that is gone takes its grants with it; the history records each, by {@see self::CLEANUP}. */
    public function forgetUser(string $userId): void
    {
        $this->forget(self::USER, $userId);
    }

    /** A role that is gone takes its grants with it; the history records each, by {@see self::CLEANUP}. */
    public function forgetRole(string $roleId): void
    {
        $this->forget(self::ROLE, $roleId);
    }

    /** For a test or a host that holds its own catalog. */
    public function useCatalog(AppCatalog $catalog): void
    {
        $this->catalog = $catalog;
    }

    private function forget(string $type, string $id): void
    {
        if ($id === '') {
            return;
        }
        $grants = SqlIdentifier::quote(self::GRANTS);
        $this->orm->getTransactionManager()->run(function () use ($grants, $type, $id): void {
            $adapter = $this->orm->getQueryAdapter();
            // Locking: the latest commit, not an older snapshot of the caller's transaction, and no
            // revoke in between, so the history names exactly what goes (review, platform-user#28).
            $lock = $adapter->supports(ServerCapability::LockingReads) ? ' FOR UPDATE' : '';
            try {
                $rows = $adapter->execute("SELECT id, tenant_id, app FROM {$grants} WHERE subject_type = :type AND subject_id = :subject{$lock}", ['type' => $type, 'subject' => $id])->fetchAll();
            } catch (\Throwable $e) {
                // No grants table yet (an upgrade before orm:sync): nothing was granted, and deleting
                // the account or the role must not fail on it.
                if (!StoredAppAccess::isMissingTable($e)) {
                    throw $e;
                }

                return;
            }
            foreach ($rows as $row) {
                if ($adapter->execute("DELETE FROM {$grants} WHERE id = :id", ['id' => self::text($row['id'] ?? null)])->rowCount === 0) {
                    continue;
                }
                $this->record(self::CLEANUP, self::text($row['tenant_id'] ?? null), self::text($row['app'] ?? null), 'forget', $type . ':' . $id);
            }
        });
        StoredAppAccess::clear();
    }

    private function assertMayGrant(AppAccessSubject $actor, string $tenantId, string $app): void
    {
        $this->assertGrants($actor, $tenantId);
        $this->assertManaged($app);
    }

    /** Who grants and revokes on $tenantId, whatever the app. */
    private function assertGrants(AppAccessSubject $actor, string $tenantId): void
    {
        if (!$actor->owner && !$actor->administers($tenantId)) {
            throw new AppAccessRefusedException('Only the owner of this install or an admin of this site grants its apps.');
        }
        self::assertTenant($tenantId);
    }

    /** Whether a site may say anything about $app: not one this install does not allow, the owner's only, or essential. */
    public static function managedBySites(AsApp $app): bool
    {
        return $app->resolvedAllowed && !$app->operatorOnly && !$app->essential;
    }

    private function assertManaged(string $app): void
    {
        $found = ($this->catalog ??= new AppCatalog())->find($app);
        if ($found === null) {
            throw new AppAccessRefusedException(sprintf("There is no app '%s' in this install. app:list shows them.", $app));
        }
        if (!self::managedBySites($found)) {
            throw new AppAccessRefusedException(sprintf("The app '%s' is %s: no site manages it.", $app, match (true) {
                !$found->resolvedAllowed => 'not allowed in this install',
                $found->operatorOnly => "the install owner's only",
                default => 'essential',
            }));
        }
    }

    private function assertSubject(string $tenantId, string $app, string $subjectType, string $subjectId): void
    {
        if ($subjectType === self::USER) {
            $user = $subjectId === '' ? null : $this->users->findById($subjectId);
            // The account's site as a read counts it: without tenancy '' is every account's own (review, platform-user#28).
            if ($user === null || !$this->isAccountOf($tenantId, $subjectId)) {
                throw new AppAccessRefusedException('No account of this site to grant it to (the owner opens every app already).');
            }
            // A grant never lifts anyone: a member is not given an app for the staff.
            if ($user->getRole() === UserRole::Member && (($this->catalog ??= new AppCatalog())->find($app)->audience ?? ToolAudience::Staff) !== ToolAudience::Members) {
                throw new AppAccessRefusedException(sprintf("The app '%s' is for the site's staff; a member is not given it.", $app));
            }

            return;
        }
        if ($subjectType === self::ROLE) {
            $role = $this->orm->getQueryAdapter()->execute(sprintf(
                "SELECT id FROM %s WHERE id = :id AND tenant_id IN ('', :tenant_id)",
                SqlIdentifier::quote(RoleStore::ROLES),
            ), ['id' => $subjectId, 'tenant_id' => $tenantId])->fetchOne();
            if ($role === null) {
                throw new AppAccessRefusedException('No group of this site, nor a shared one, to grant it to. role:list shows them.');
            }

            return;
        }
        throw new AppAccessRefusedException(sprintf("A grant goes to a 'user' or a 'role', not '%s'.", $subjectType));
    }

    /**
     * Hold the account's or the role's row until the grant is committed: a deletion waits, then finds
     * the grant and takes it along; one that came first leaves no row, and nothing is granted to it
     * (review, platform-user#28). SQLite has no locking read: grant() checks again after its insert.
     */
    private function holdSubject(string $subjectType, string $subjectId): void
    {
        $adapter = $this->orm->getQueryAdapter();
        if (!$adapter->supports(ServerCapability::LockingReads)) {
            return;
        }
        $user = $subjectType === self::USER;
        // LOCK IN SHARE MODE, not FOR SHARE: MySQL 8 takes both, MariaDB only this.
        $row = $adapter->execute(sprintf(
            'SELECT 1 AS found FROM %s WHERE id = :id LOCK IN SHARE MODE',
            SqlIdentifier::quote($user ? 'platform_user' : RoleStore::ROLES),
        ), ['id' => $user ? Uuid7::toBytes($subjectId) : $subjectId])->fetchOne();
        if ($row === null) {
            throw new AppAccessRefusedException($user ? 'The account was deleted meanwhile; nothing is granted.' : 'The group was deleted meanwhile; nothing is granted.');
        }
    }

    /** @phpstan-impure grant() reads it again after a failed insert */
    private function holds(string $tenantId, string $app, string $subjectType, string $subjectId): bool
    {
        return $this->orm->getQueryAdapter()->execute(sprintf(
            'SELECT 1 AS held FROM %s WHERE tenant_id = :tenant_id AND app = :app AND subject_type = :type AND subject_id = :subject',
            SqlIdentifier::quote(self::GRANTS),
        ), ['tenant_id' => $tenantId, 'app' => $app, 'type' => $subjectType, 'subject' => $subjectId])->fetchOne() !== null;
    }

    private function record(string $actorId, string $tenantId, string $app, string $action, string $detail): void
    {
        $this->orm->getQueryAdapter()->execute(sprintf(
            'INSERT INTO %s (id, tenant_id, app, action, detail, actor_id, occurred_at, seq) VALUES (:id, :tenant_id, :app, :action, :detail, :actor, :at, :seq)',
            SqlIdentifier::quote(self::EVENTS),
        ), ['id' => Uuid7::generate(), 'tenant_id' => $tenantId, 'app' => $app, 'action' => $action, 'detail' => $detail, 'actor' => $actorId, 'at' => self::now(), 'seq' => self::$lastSeq = max(self::$lastSeq + 1, (int) (microtime(true) * 1_000_000))]);
    }

    private static function stateOf(string $tenantId, string $app, mixed $stored): AppSiteState
    {
        return AppSiteState::tryFrom(self::text($stored))
            ?? throw new \UnexpectedValueException(sprintf("Site '%s' keeps an unknown state '%s' for the app '%s'.", $tenantId, self::text($stored), $app));
    }

    private static function assertTenant(string $tenantId): void
    {
        if (strlen($tenantId) > 64 || trim($tenantId) !== $tenantId) {
            throw new AppAccessRefusedException(sprintf("'%s' is not a site id (at most 64 characters, no surrounding spaces).", $tenantId));
        }
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    private static function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }
}
