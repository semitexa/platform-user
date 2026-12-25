<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Application\Service;

use Semitexa\Orm\Query\Operator;
use Semitexa\Orm\Query\ResourceModelQuery;
use Semitexa\Platform\User\Application\Db\MySQL\Model\PlatformUserResourceModel;
use Semitexa\Platform\User\Auth\UserPrincipal;
use Semitexa\Platform\User\Domain\Enum\AccountRefusal;
use Semitexa\Platform\User\Domain\Enum\UserRole;

/**
 * Who may see and change which user: one rule set for every screen that
 * administers platform-user accounts (the CRUD screen, the OS Users app).
 *
 * What a person holds is decided by who is signed in, never by the site the
 * request names: an owner holds every user; anyone else their own site's
 * users, owners left out; somebody who is not a platform-user account,
 * nothing. Nobody raises a user above their own role, edits someone above it,
 * or changes their own role or status. An owner belongs to no site and stays one.
 */
final class UserAdministration
{
    private const RANK = ['member' => 0, 'editor' => 1, 'admin' => 2, 'owner' => 3];

    /**
     * Narrow a query over platform_user to the users $actor may see. The conditions are AND-ed to
     * what the query has, so it must hold no orWhere(): alternatives go in a group (whereAnyLike()).
     */
    public static function scope(ResourceModelQuery $query, ?UserPrincipal $actor): ResourceModelQuery
    {
        if ($actor?->isOwner() === true) {
            return $query;
        }
        if ($actor === null || $actor->getTenantId() === '') {
            // In nothing: no row at all, whatever is stored. A made-up site id could be a real one,
            // since user:add stores any name (review, platform-user#28).
            return $query->whereIn(PlatformUserResourceModel::column('tenantId'), []);
        }

        return $query
            ->where(PlatformUserResourceModel::column('tenantId'), Operator::Equals, $actor->getTenantId())
            // MySQL's collation reads `Clinic` as `clinic`; maySee() does not (review, platform-user#28).
            ->whereRaw('HEX(`tenant_id`) = ?', [strtoupper(bin2hex($actor->getTenantId()))])
            ->where(PlatformUserResourceModel::column('role'), Operator::NotEquals, UserRole::Owner->value);
    }

    /** Whether $actor may see a user of this role and site: the same answer scope() gives for one row. */
    public static function maySee(?UserPrincipal $actor, string $role, string $tenantId): bool
    {
        if ($actor === null) {
            return false;
        }
        if ($actor->isOwner()) {
            return true;
        }

        return $actor->getTenantId() !== ''
            && $tenantId === $actor->getTenantId()
            && $role !== UserRole::Owner->value;
    }

    /** Whether $actor may change users at all: an owner or an admin. */
    public static function mayManage(?UserPrincipal $actor): bool
    {
        return $actor?->user->getRole()->canManageUsers() ?? false;
    }

    /**
     * {@see whyNot()} as sentences, in English.
     *
     * @param array{id: string, role: string, status: string, tenantId: string} $target the user as stored
     * @return array<string, string>
     */
    public static function refusal(?UserPrincipal $actor, array $target, ?string $wantedRole, ?string $wantedStatus): array
    {
        return array_map(static fn (AccountRefusal $why): string => $why->message(), self::whyNot($actor, $target, $wantedRole, $wantedStatus));
    }

    /**
     * Why $actor may not make this change, as field => reason; empty when they may.
     *
     * @param array{id: string, role: string, status: string, tenantId: string} $target the user as stored
     * @return array<string, AccountRefusal>
     */
    public static function whyNot(?UserPrincipal $actor, array $target, ?string $wantedRole, ?string $wantedStatus): array
    {
        if ($actor === null || !self::mayManage($actor)) {
            return ['role' => AccountRefusal::NotAnAdministrator];
        }
        $wantedRole ??= $target['role'];
        $wantedStatus ??= $target['status'];
        $mine = self::RANK[$actor->user->getRole()->value];
        $theirs = self::RANK[$target['role']] ?? 0;
        $wanted = self::RANK[$wantedRole] ?? 0;

        if ($target['id'] === $actor->getId()
            && ($wantedRole !== $target['role'] || $wantedStatus !== $target['status'])) {
            return ['role' => AccountRefusal::OwnRoleAndStatus];
        }
        if (!self::maySee($actor, $target['role'], $target['tenantId'])) {
            return ['role' => AccountRefusal::NotAdministered];
        }
        if ($theirs > $mine) {
            return ['role' => AccountRefusal::RoleAboveYours];
        }
        if ($wanted > $mine) {
            return ['role' => AccountRefusal::GivesRoleAboveYours];
        }
        // An owner administers every site and belongs to none: one bound to a
        // site, or a site-less admin, is a misconfiguration every check reads
        // differently. Asked only of a role being changed: an owner bound to a
        // site, from an install made before user:add refused one (SiteAccess
        // keeps them), was refused every save, a new name included.
        if ($wantedRole !== $target['role'] && ($wantedRole === UserRole::Owner->value) !== ($target['tenantId'] === '')) {
            return ['role' => $target['tenantId'] === '' ? AccountRefusal::OwnerOfNoSite : AccountRefusal::OwnerOnASite];
        }

        return [];
    }
}
