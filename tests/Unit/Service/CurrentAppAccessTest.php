<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Tests\Unit\Service;

require_once __DIR__ . '/../Pipeline/GateHarness.php';

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Auth\AuthenticatableInterface;
use Semitexa\Core\Tenant\DefaultTenantContext;
use Semitexa\Core\Tool\AppAccessDecision;
use Semitexa\Core\Tool\AppSiteState;
use Semitexa\Platform\User\Application\Service\CurrentAppAccess;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Tests\Unit\Pipeline\GateAccess;
use Semitexa\Platform\User\Tests\Unit\Pipeline\GateHarness;
use Semitexa\Platform\User\Tests\Unit\Pipeline\GateNotesApiPayload;
use Semitexa\Platform\User\Tests\Unit\Pipeline\GateOrphanPayload;
use Semitexa\Platform\User\Tests\Unit\Pipeline\GatePlainPayload;

/**
 * tk-app-access-gate: the rule composed once, as a launcher or a listing asks it. The site and
 * the tenancy switch are the test's own, so no ambient TENANT_* value is read.
 */
final class CurrentAppAccessTest extends TestCase
{
    private GateAccess $access;

    /** Puts back every static these tests change (review, platform-user#28). */
    private \Closure $restoreProcessState;

    protected function setUp(): void
    {
        $this->restoreProcessState = GateHarness::processState();
        CurrentAppAccess::useCatalog(GateHarness::catalog());
        $this->access = new GateAccess();
        $this->access->states['site-a'] = ['notes' => AppSiteState::Restricted];
        $this->access->states['site-b'] = ['notes' => AppSiteState::Off];
    }

    protected function tearDown(): void
    {
        CurrentAppAccess::useCatalog(null);
        ($this->restoreProcessState)();
    }

    #[Test]
    public function owner_is_offered_every_app_on_every_site(): void
    {
        $owner = GateHarness::user(GateHarness::OWNER, UserRole::Owner, '');

        self::assertTrue($this->at('site-a')->opens('notes', $owner, true));
        self::assertTrue($this->at('site-b')->opens('notes', $owner, true), 'off for the site, not for the owner');
        self::assertTrue($this->at('site-a')->opens('terminal', $owner, true));
        self::assertTrue($this->lost()->opens('notes', $owner, true));
        self::assertSame(AppAccessDecision::Granted, $this->at('site-b')->decide('notes', $owner));
    }

    #[Test]
    public function admin_of_this_site_is_offered_its_restricted_app_and_no_other_site_s(): void
    {
        $admin = self::admin();

        self::assertTrue($this->at('site-a')->opens('notes', $admin, true));
        self::assertFalse($this->at('site-a')->opens('terminal', $admin, true), 'for the operator only');
        $this->access->states['site-b'] = ['notes' => AppSiteState::Restricted];
        self::assertFalse($this->at('site-b')->opens('notes', $admin, true), 'an account there, with no grant');
        self::assertFalse($this->at('')->opens('notes', $admin, true, false), 'the root site says nothing, so the caller\'s rule decides');
    }

    #[Test]
    public function account_is_offered_a_restricted_app_only_with_a_grant(): void
    {
        $editor = GateHarness::user(GateHarness::EDITOR_A, UserRole::Editor, 'site-a');

        self::assertFalse($this->at('site-a')->opens('notes', $editor, true));
        self::assertSame(AppAccessDecision::Refused, $this->at('site-a')->decide('notes', $editor));
        $this->access->grants[] = 'site-a|notes|' . GateHarness::EDITOR_A;
        self::assertTrue($this->at('site-a')->opens('notes', $editor, true));
        self::assertTrue($this->at('site-a')->opens('notes', $editor, true, false), 'a grant opens it whatever the module rule said');
        self::assertFalse($this->at('site-b')->opens('notes', $editor, true), 'the grant is site A\'s');
    }

    #[Test]
    public function grant_and_a_site_that_is_on_lift_no_ceiling_the_caller_named(): void
    {
        // Notes is a Staff app. The store answers a role's grant as the account's own, and the rule
        // compares no role with the app's audience: the member's role was granted Notes.
        $member = GateHarness::user(GateHarness::MEMBER_A, UserRole::Member, 'site-a');
        $this->access->grants[] = 'site-a|notes|' . GateHarness::MEMBER_A;

        self::assertSame(AppAccessDecision::Granted, $this->at('site-a')->decide('notes', $member));
        self::assertFalse($this->at('site-a')->opens('notes', $member, false), 'the grant is no way past the caller\'s ceiling');
        self::assertFalse($this->at('site-a')->opens('notes', $member, ceiling: false, moduleScope: false));
        self::assertTrue($this->at('site-a')->opens('notes', $member, true, false), 'under the ceiling the grant opens it, whatever the module scope');

        $this->access->states['site-a'] = ['notes' => AppSiteState::On];
        self::assertFalse($this->at('site-a')->opens('notes', $member, false), 'on is on for those under the ceiling');
        self::assertFalse($this->at('site-a')->opens('notes', null, false));
        self::assertFalse($this->at('site-a')->opens('notes', GateHarness::user(GateHarness::OWNER, UserRole::Owner, ''), false), 'the caller\'s ceiling is the caller\'s, for the owner too');
        self::assertFalse($this->at('')->opens('notes', $member, false), 'and where the site says nothing');
    }

    #[Test]
    public function guest_is_offered_only_what_a_site_leaves_to_everyone(): void
    {
        self::assertFalse($this->at('site-a')->opens('notes', null, true), 'restricted');
        self::assertFalse($this->at('site-b')->opens('notes', null, true), 'off');
        self::assertTrue($this->at('')->opens('notes', null, true), 'no word from the site: the caller\'s rule, yes by default');
        self::assertFalse($this->at('')->opens('notes', null, true, false), 'and no when the caller\'s rule said no');
        self::assertSame(AppAccessDecision::Unmanaged, $this->at('')->decide('notes', null));
        $this->access->states[''] = ['notes' => AppSiteState::On];
        self::assertTrue($this->at('')->opens('notes', null, true, false), 'on is on');
    }

    #[Test]
    public function lost_site_offers_nothing_to_anyone_but_the_owner(): void
    {
        $this->access->states[''] = ['notes' => AppSiteState::On];
        $this->access->grants[] = '|notes|' . GateHarness::EDITOR_A;

        self::assertFalse($this->lost()->opens('notes', GateHarness::user(GateHarness::EDITOR_A, UserRole::Editor, 'site-a'), true));
        self::assertFalse($this->lost()->opens('notes', self::admin(), true));
        self::assertFalse($this->lost()->opens('notes', null, true));
        self::assertFalse($this->lost()->onSite('notes'));
        self::assertTrue($this->lost()->opens('settings', null, true), 'an essential app is never the site\'s to close');
        self::assertSame(0, $this->access->reads, 'the root site\'s word is not a lost site\'s');
    }

    #[Test]
    public function site_only_question_says_whether_the_app_is_there_at_all(): void
    {
        self::assertTrue($this->at('site-a')->onSite('notes'), 'restricted is there');
        self::assertFalse($this->at('site-b')->onSite('notes'), 'off is not');
        self::assertTrue($this->at('')->onSite('notes'));
        self::assertFalse($this->at('')->onSite('notes', false));
        self::assertFalse($this->at('site-a')->onSite('terminal'), 'the operator\'s is no site\'s');
        self::assertTrue($this->at('site-b')->onSite('settings'));
    }

    #[Test]
    public function name_that_is_no_app_s_is_refused(): void
    {
        $owner = GateHarness::user(GateHarness::OWNER, UserRole::Owner, '');

        self::assertFalse($this->at('site-a')->opens('nothing', $owner, true));
        self::assertFalse($this->at('site-a')->opens('twin', $owner, true), 'two apps took the name');
        self::assertFalse($this->at('site-a')->onSite('twin'));
        self::assertSame(AppAccessDecision::Refused, $this->at('site-a')->decide('nothing', $owner));
    }

    #[Test]
    public function route_question_names_the_app_and_gives_the_same_decision_as_the_listing(): void
    {
        $apps = $this->at('site-a');
        $editor = GateHarness::user(GateHarness::EDITOR_A, UserRole::Editor, 'site-a');

        self::assertSame(
            ['decision' => AppAccessDecision::Refused, 'app' => 'notes'],
            $apps->ofRoute(GateHarness::context(GateNotesApiPayload::class, '/os/notes', $editor)->route, $editor),
        );
        self::assertSame(
            ['decision' => AppAccessDecision::Granted, 'app' => 'notes'],
            $apps->ofRoute(GateHarness::context(GatePlainPayload::class, '/os/app/notes', null)->route, self::admin()),
        );
        self::assertSame(
            ['decision' => AppAccessDecision::Unmanaged, 'app' => null],
            $apps->ofRoute(GateHarness::context(GatePlainPayload::class, '/about', null)->route, null),
        );
        self::assertSame(
            ['decision' => AppAccessDecision::Refused, 'app' => null],
            $apps->ofRoute(GateHarness::context(GateOrphanPayload::class, '/os/orphan', null)->route, self::admin()),
        );
    }

    /** Review, platform-user#28: a logger that fails does not turn the refusal into an error. */
    #[Test]
    public function a_failing_logger_does_not_undo_the_refusal_of_a_route_the_catalog_cannot_vouch_for(): void
    {
        \Semitexa\Core\Log\StaticLoggerBridge::set(new class implements \Semitexa\Core\Log\LoggerInterface {
            public function error(string $message, array $context = []): void
            {
                throw new \RuntimeException('the logger is down');
            }

            public function critical(string $message, array $context = []): void
            {
                $this->error($message);
            }

            public function warning(string $message, array $context = []): void
            {
                $this->error($message);
            }

            public function info(string $message, array $context = []): void
            {
                $this->error($message);
            }

            public function notice(string $message, array $context = []): void
            {
                $this->error($message);
            }

            public function debug(string $message, array $context = []): void
            {
                $this->error($message);
            }
        });
        $apps = $this->at('site-a');
        $route = GateHarness::context(GateOrphanPayload::class, '/os/orphan', null)->route;

        self::assertSame(
            array_fill(0, 2, ['decision' => AppAccessDecision::Refused, 'app' => null]),
            [$apps->ofRoute($route, self::admin()), $apps->ofRoute($route, self::admin())],
        );
    }

    private function at(string $site): CurrentAppAccess
    {
        return GateHarness::apps($this->access, GateHarness::site($site === '' ? new DefaultTenantContext() : GateHarness::tenant($site), true));
    }

    private function lost(): CurrentAppAccess
    {
        return GateHarness::apps($this->access, GateHarness::site(null, true));
    }

    private static function admin(): AuthenticatableInterface
    {
        return GateHarness::user(GateHarness::ADMIN_A, UserRole::Admin, 'site-a');
    }
}
