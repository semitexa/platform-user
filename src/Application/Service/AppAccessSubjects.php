<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Application\Service;

use Semitexa\Core\Auth\ActsForAccountInterface;
use Semitexa\Core\Auth\AuthenticatableInterface;
use Semitexa\Core\Tenant\TenantContextInterface;
use Semitexa\Core\Tool\AppAccessSubject;
use Semitexa\Core\Tool\AppAccessSubjectSourceInterface;
use Semitexa\Platform\User\Auth\UserPrincipal;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Service\SiteAccess;

/**
 * Who a request's principal is to semitexa/core's AppAccessRule, by this package's user model.
 *
 *  - nobody signed in: a guest;
 *  - an owner: the owner, on every site;
 *  - an admin on their own site: that site's admin. On any other site, or where the site was
 *    lost, an ordinary account;
 *  - an editor, a member: an ordinary account, opened by a grant;
 *  - a personal token: the account it acts for, never the owner or an admin, whoever issued it;
 *  - a principal of another package that names its subject
 *    ({@see AppAccessSubjectSourceInterface}): what it says;
 *  - anything else: a guest. A principal nobody can read opens only what a site leaves to all.
 */
final class AppAccessSubjects
{
    /**
     * @param string|null $siteId the site of the request ({@see RequestSite::id()})
     * @param TenantContextInterface|null $context the tenant context that site was read from
     */
    public static function of(?AuthenticatableInterface $principal, ?string $siteId, ?TenantContextInterface $context): AppAccessSubject
    {
        if ($principal === null) {
            return AppAccessSubject::guest();
        }
        if ($principal instanceof UserPrincipal) {
            $user = $principal->user;
            if ($user->isOwner()) {
                return AppAccessSubject::owner($user->getId());
            }
            if ($siteId !== null && $user->getRole() === UserRole::Admin && SiteAccess::allows($user, $context)) {
                return AppAccessSubject::adminOf($user->getId(), $siteId);
            }

            return AppAccessSubject::account($user->getId());
        }
        // Before the seam: a token that acts for an account is that account, whatever else it says.
        if ($principal instanceof ActsForAccountInterface) {
            $accountId = $principal->actingAccountId();
            if ($accountId !== null && $accountId !== '') {
                return AppAccessSubject::account($accountId);
            }
        }
        if ($principal instanceof AppAccessSubjectSourceInterface) {
            return $principal->appAccessSubject($siteId);
        }

        return AppAccessSubject::guest();
    }
}
