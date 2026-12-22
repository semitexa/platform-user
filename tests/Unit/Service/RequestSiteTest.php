<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Tests\Unit\Service;

require_once __DIR__ . '/../Pipeline/GateHarness.php';

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Tenant\DefaultTenantContext;
use Semitexa\Platform\User\Application\Service\RequestSite;
use Semitexa\Platform\User\Tests\Unit\Pipeline\GateHarness;

/**
 * tk-app-access-gate: the site a request is for, as the app rule takes it. The tenant store and
 * the tenancy switch are the test's own, so no ambient TENANT_* or TENANCY_* value is read.
 */
final class RequestSiteTest extends TestCase
{
    #[Test]
    public function no_tenancy_reads_as_the_single_site(): void
    {
        self::assertSame('', GateHarness::site(null, null)->id(), 'no tenancy package');
        self::assertSame('', GateHarness::site(null, false)->id(), 'the package is there and off');
        self::assertSame('', (new RequestSite())->id(), 'nothing bound at all');
        self::assertNull((new RequestSite())->context());
    }

    #[Test]
    public function root_site_of_a_tenancy_install_is_the_empty_site(): void
    {
        self::assertSame('', GateHarness::site(new DefaultTenantContext(), true)->id());
        self::assertSame('museum', GateHarness::site(GateHarness::tenant('museum'), true)->id());
        self::assertSame('museum', RequestSite::idOf(GateHarness::tenant('museum'), false));
    }

    #[Test]
    public function tenancy_install_without_a_resolved_site_is_null_never_empty(): void
    {
        self::assertNull(GateHarness::site(null, true)->id());
        self::assertNull(RequestSite::idOf(null, true));
        self::assertSame('', RequestSite::idOf(null, false));
    }

    #[Test]
    public function non_default_context_without_an_id_is_null(): void
    {
        self::assertNull(GateHarness::site(GateHarness::tenant(''), true)->id());
        self::assertNull(RequestSite::idOf(GateHarness::tenant('  '), true));
        self::assertNull(RequestSite::idOf(GateHarness::tenant(''), false), 'a site with no name is no single site either');
    }
}
