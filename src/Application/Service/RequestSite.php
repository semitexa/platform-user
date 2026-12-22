<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Application\Service;

use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Tenant\TenancyBootstrapperInterface;
use Semitexa\Core\Tenant\TenantContextAccess;
use Semitexa\Core\Tenant\TenantContextInterface;
use Semitexa\Core\Tenant\TenantContextStoreInterface;

/**
 * The site a request is for, as semitexa/core's AppAccessRule takes it: the one place that turns
 * the tenant context into the rule's argument.
 *
 *  - '' is the single site of an install without tenancy, and the root site of one with it;
 *  - a tenant's id is that site;
 *  - null is a tenancy install whose request has no site it can name. The rule refuses everyone
 *    but the owner there.
 *
 * A lost site is never read as '': that is a real site's state, and reading it would open what a
 * site turned off. Core always binds a tenant store, so a store alone cannot tell an install
 * without tenancy from one that lost its site; the tenancy bootstrapper says which it is.
 */
#[AsService]
final class RequestSite
{
    #[InjectAsReadonly(optional: true)]
    protected TenantContextStoreInterface $tenants;

    /** Bound by semitexa/tenancy; absent in an install without it. */
    #[InjectAsReadonly(optional: true)]
    protected TenancyBootstrapperInterface $tenancy;

    /** The tenant context of this request; null when none was resolved. */
    public function context(): ?TenantContextInterface
    {
        return isset($this->tenants) ? $this->tenants->tryGet() : null;
    }

    /** Whether this install has more than one site: semitexa/tenancy is installed and on. */
    public function hasTenancy(): bool
    {
        return isset($this->tenancy) && $this->tenancy->isEnabled();
    }

    /** The site of this request: '' for the single or the root site, null for a site that was lost. */
    public function id(): ?string
    {
        return self::idOf($this->context(), $this->hasTenancy());
    }

    /** The site $context names, in an install where tenancy is on or not. */
    public static function idOf(?TenantContextInterface $context, bool $tenancyEnabled): ?string
    {
        if ($context === null) {
            return $tenancyEnabled ? null : '';
        }
        if (TenantContextAccess::isDefault($context)) {
            return '';
        }

        // Not the root site and no id to name it by: a site nobody can be asked about.
        return TenantContextAccess::tenantId($context);
    }
}
