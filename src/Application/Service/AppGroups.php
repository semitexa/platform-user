<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Application\Service;

use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Tool\AppAccessSubject;
use Semitexa\Orm\Adapter\ServerCapability;
use Semitexa\Orm\Adapter\SqlIdentifier;
use Semitexa\Orm\OrmManager;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;
use Semitexa\Platform\User\Domain\Exception\AppAccessRefusedException;
use Semitexa\Platform\User\Domain\Model\PlatformUser;

/**
 * The groups apps are granted to (stored roles, {@see RoleStore}), as people keep them in a window:
 * make one, name it, say who is in it. Who may do that is asked here, on every call:
 *
 *  - an admin of a site keeps that site's own groups, and only those that carry no permission.
 *    A group with a permission is a way to hand that permission out, so it is the owner's; so
 *    is a shared one, whose members are on every site. To an admin neither is there at all;
 *  - the owner keeps every group.
 *
 * What a group permits is read and never written here: that stays with `role:grant`, in the shell.
 *
 * Every change is recorded beside the grants ({@see AppAccessStore::events()}), under the name
 * `group:<id>`: who is in a group decides who opens its apps.
 *
 * @phpstan-type Group array{id: string, name: string, shared: bool, permissions: list<string>, members: int}
 */
#[AsService]
final class AppGroups
{
    /** How many members a call names at most; {@see all()} counts them all. */
    public const int MOST_MEMBERS = 200;

    #[InjectAsReadonly]
    protected OrmManager $orm;

    #[InjectAsReadonly]
    protected RoleStore $roles;

    #[InjectAsReadonly]
    protected AppAccessStore $access;

    #[InjectAsReadonly]
    protected PlatformUserRepositoryInterface $users;

    /**
     * The groups $actor keeps on site $siteId, by name.
     *
     * @return list<Group>
     */
    public function all(AppAccessSubject $actor, string $siteId): array
    {
        self::assertKeeper($actor, $siteId);
        $roles = array_values(array_filter($this->roles->all($siteId), static fn (array $role): bool => self::keeps($actor, $siteId, $role)));
        $counts = $this->memberCounts(array_column($roles, 'id'));

        return array_map(static fn (array $role): array => self::group($role, $counts[$role['id']] ?? 0), $roles);
    }

    /**
     * One group $actor keeps on site $siteId; null for one that is not there or is not theirs, which are told apart nowhere.
     *
     * @return Group|null
     */
    public function find(AppAccessSubject $actor, string $siteId, string $groupId): ?array
    {
        self::assertKeeper($actor, $siteId);
        $role = $this->stored($groupId);

        return $role === null || !self::keeps($actor, $siteId, $role) ? null : self::group($role, $this->memberCounts([$role['id']])[$role['id']] ?? 0);
    }

    /**
     * Make a group with no permission and nobody in it.
     *
     * @param bool $shared for every site of the install: the owner's to make
     * @return string its id
     */
    public function create(AppAccessSubject $actor, string $siteId, string $name, bool $shared = false): string
    {
        self::assertKeeper($actor, $siteId);
        if ($shared && !$actor->owner) {
            throw new AppAccessRefusedException('Only the owner of this install makes a group for every site.');
        }
        $home = $shared ? '' : $siteId;
        $this->assertFree($home, $name);

        return (string) $this->orm->getTransactionManager()->run(function () use ($actor, $siteId, $home, $name): string {
            $id = $this->roles->create($home, $name, []);
            $this->access->recordGroup($actor, $siteId, $id, 'group-create', $name);

            return $id;
        });
    }

    /** @return bool false when that is its name already */
    public function rename(AppAccessSubject $actor, string $siteId, string $groupId, string $name): bool
    {
        return $this->change($actor, $siteId, $groupId, function (array $group) use ($actor, $siteId, $name): bool {
            if ($group['name'] === $name) {
                return false;
            }
            $this->assertFree($group['tenant_id'], $name);
            $this->roles->rename($group['id'], $name);
            $this->access->recordGroup($actor, $siteId, $group['id'], 'group-rename', $name);

            return true;
        });
    }

    /**
     * Who is in it, of the accounts of site $siteId, in the order they came: at most {@see MOST_MEMBERS}.
     * A shared group's members on other sites are not named.
     *
     * @return list<PlatformUser>
     */
    public function members(AppAccessSubject $actor, string $siteId, string $groupId): array
    {
        if ($this->find($actor, $siteId, $groupId) === null) {
            throw self::noSuchGroup();
        }
        $members = [];
        $from = 0;
        do {
            // Batch by batch: the first of a shared group may all be of other sites.
            $rows = $this->orm->getQueryAdapter()->execute(sprintf(
                'SELECT user_id FROM %s WHERE role_id = :id ORDER BY created_at, id LIMIT %d OFFSET %d',
                SqlIdentifier::quote(RoleStore::ASSIGNMENTS),
                self::MOST_MEMBERS,
                $from,
            ), ['id' => $groupId])->fetchAll();
            foreach ($rows as $row) {
                $user = is_string($row['user_id'] ?? null) ? $this->users->findById($row['user_id']) : null;
                if ($user !== null && $this->access->countsOn($siteId, $user)) {
                    $members[] = $user;
                }
                if (count($members) === self::MOST_MEMBERS) {
                    return $members;
                }
            }
            $from += self::MOST_MEMBERS;
        } while (count($rows) === self::MOST_MEMBERS);

        return $members;
    }

    /** @return bool false when the account was in it already */
    public function addMember(AppAccessSubject $actor, string $siteId, string $groupId, string $accountId): bool
    {
        return $this->change($actor, $siteId, $groupId, function (array $group) use ($actor, $siteId, $accountId): bool {
            // The owner is in none: the rule opens every app to them before it asks for a group.
            if (!$this->access->isAccountOf($siteId, $accountId)) {
                throw new AppAccessRefusedException('No account of this site to put in it (the owner opens every app already).');
            }
            if (!$this->roles->assign($accountId, $group['id'])) {
                return false;
            }
            $this->access->recordGroup($actor, $siteId, $group['id'], 'member-add', AppAccessStore::USER . ':' . $accountId);

            return true;
        });
    }

    /** @return bool false when the account was not in it */
    public function removeMember(AppAccessSubject $actor, string $siteId, string $groupId, string $accountId): bool
    {
        return $this->change($actor, $siteId, $groupId, function (array $group) use ($actor, $siteId, $accountId): bool {
            if (!$this->roles->unassign($accountId, $group['id'])) {
                return false;
            }
            $this->access->recordGroup($actor, $siteId, $group['id'], 'member-remove', AppAccessStore::USER . ':' . $accountId);

            return true;
        });
    }

    /**
     * Change a group in one transaction that holds its row from the check on: a permission given to it
     * meanwhile either waits until the change is made, or came first and leaves an admin no such group.
     *
     * @param \Closure(array{id: string, tenant_id: string, name: string, permissions: list<string>}): bool $change
     */
    private function change(AppAccessSubject $actor, string $siteId, string $groupId, \Closure $change): bool
    {
        self::assertKeeper($actor, $siteId);

        $changed = (bool) $this->orm->getTransactionManager()->run(function () use ($actor, $siteId, $groupId, $change): bool {
            $role = $this->stored($groupId, held: true);
            if ($role === null || !self::keeps($actor, $siteId, $role)) {
                throw self::noSuchGroup();
            }

            return $change($role);
        });
        StoredAppAccess::clear();

        return $changed;
    }

    private static function assertKeeper(AppAccessSubject $actor, string $siteId): void
    {
        if (!$actor->owner && !$actor->administers($siteId)) {
            throw new AppAccessRefusedException('Only the owner of this install or an admin of this site keeps its groups.');
        }
    }

    /** @param array{id: string, tenant_id: string, name: string, permissions: list<string>} $role */
    private static function keeps(AppAccessSubject $actor, string $siteId, array $role): bool
    {
        if ($actor->owner) {
            return $role['tenant_id'] === $siteId || $role['tenant_id'] === '';
        }

        return $role['tenant_id'] === $siteId && $role['permissions'] === [];
    }

    /** A site's group and a shared one of the same name could not be told apart where a group is named (`app:grant --role`). */
    private function assertFree(string $siteId, string $name): void
    {
        if ($this->roles->find($siteId, $name) !== null || $this->roles->find('', $name) !== null) {
            throw new AppAccessRefusedException(sprintf("There is a group '%s' already.", $name));
        }
    }

    /** @return array{id: string, tenant_id: string, name: string, permissions: list<string>}|null */
    private function stored(string $groupId, bool $held = false): ?array
    {
        return $groupId === '' ? null : $this->roles->byId($groupId, $held && $this->orm->getQueryAdapter()->supports(ServerCapability::LockingReads));
    }

    /**
     * @param list<string> $ids
     * @return array<string, int>
     */
    private function memberCounts(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $params = [];
        foreach ($ids as $i => $id) {
            $params['r' . $i] = $id;
        }
        $counts = [];
        foreach ($this->orm->getQueryAdapter()->execute(sprintf(
            'SELECT role_id, COUNT(*) AS members FROM %s WHERE role_id IN (:%s) GROUP BY role_id',
            SqlIdentifier::quote(RoleStore::ASSIGNMENTS),
            implode(', :', array_keys($params)),
        ), $params)->fetchAll() as $row) {
            if (is_string($row['role_id'] ?? null) && is_numeric($row['members'] ?? null)) {
                $counts[$row['role_id']] = (int) $row['members'];
            }
        }

        return $counts;
    }

    /**
     * @param array{id: string, tenant_id: string, name: string, permissions: list<string>} $role
     * @return Group
     */
    private static function group(array $role, int $members): array
    {
        return ['id' => $role['id'], 'name' => $role['name'], 'shared' => $role['tenant_id'] === '', 'permissions' => $role['permissions'], 'members' => $members];
    }

    private static function noSuchGroup(): AppAccessRefusedException
    {
        return new AppAccessRefusedException('There is no such group for you to keep.');
    }
}
