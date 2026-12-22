<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Tests\Unit\Pipeline;

require_once __DIR__ . '/GateHarness.php';

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Attribute\AsPipelineListener;
use Semitexa\Core\Auth\AuthenticatableInterface;
use Semitexa\Core\Auth\AuthResult;
use Semitexa\Core\Csrf\CsrfListener;
use Semitexa\Core\Exception\AccessDeniedException;
use Semitexa\Core\Http\HttpStatus;
use Semitexa\Core\Pipeline\AuthCheck;
use Semitexa\Core\Tenant\DefaultTenantContext;
use Semitexa\Core\Tool\AppSiteState;
use Semitexa\Platform\User\Application\Service\CurrentAppAccess;
use Semitexa\Platform\User\Application\Service\RequestSite;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Exception\AppClosedException;
use Semitexa\Platform\User\Pipeline\AppAccessGate;

/**
 * tk-app-access-gate: every route of an app follows what the site says about the app. The site and
 * the tenancy switch are the test's own, so no ambient TENANT_* value is read.
 */
final class AppAccessGateTest extends TestCase
{
    private const NOTES = '/os/app/notes/{id}';

    private GateAccess $access;

    /** Puts back every static these tests change (review, platform-user#28). */
    private \Closure $restoreProcessState;

    protected function setUp(): void
    {
        $this->restoreProcessState = GateHarness::processState();
        CurrentAppAccess::useCatalog(GateHarness::catalog());
        $this->access = new GateAccess();
    }

    protected function tearDown(): void
    {
        CurrentAppAccess::useCatalog(null);
        ($this->restoreProcessState)();
    }

    #[Test]
    public function route_of_no_app_passes_without_reading_the_store(): void
    {
        $this->access->states['site-a'] = ['notes' => AppSiteState::Off];

        self::assertSame('open', $this->ask(GatePlainPayload::class, '/about', null));
        self::assertSame('open', $this->ask(GatePlainPayload::class, '/os/app/notes2', null), 'a segment, not a string prefix');
        self::assertSame('open', $this->ask(GatePlainPayload::class, '/about', self::editor()));
        self::assertSame(0, $this->access->reads);
        self::assertSame(
            [GatePlainPayload::class . "\0/about" => null, GatePlainPayload::class . "\0/os/app/notes2" => null],
            (new \ReflectionProperty(CurrentAppAccess::class, 'appOfRoute'))->getValue(),
            'each route is mapped once per worker',
        );
    }

    #[Test]
    public function site_with_no_row_passes(): void
    {
        $this->access->states['site-b'] = ['notes' => AppSiteState::Off];

        self::assertSame('open', $this->ask(GatePlainPayload::class, self::NOTES, self::editor()));
        self::assertSame('open', $this->ask(GatePlainPayload::class, self::NOTES, null));
        self::assertSame(2, $this->access->reads, 'the site was asked, and said nothing');
    }

    #[Test]
    public function off_app_refuses_get_and_post_with_403(): void
    {
        $this->access->states['site-a'] = ['notes' => AppSiteState::Off];

        foreach (['GET', 'POST'] as $method) {
            $refusal = $this->refusal(GatePlainPayload::class, self::NOTES, self::editor(), 'site-a', $method);
            self::assertSame(HttpStatus::Forbidden, $refusal->getStatusCode());
            self::assertSame(403, $refusal->getStatusCode()->value);
            self::assertInstanceOf(AccessDeniedException::class, $refusal, 'what ends an SSE stream on a tick');
        }
        self::assertSame('closed:notes', $this->ask(GatePlainPayload::class, self::NOTES, self::admin()), 'the site\'s admin too');
    }

    #[Test]
    public function off_app_refuses_a_guest_on_a_public_route(): void
    {
        $this->access->states['site-a'] = ['notes' => AppSiteState::Off];

        self::assertSame('closed:notes', $this->ask(GatePlainPayload::class, '/os/app/notes', null));

        // A sign-in that failed is nobody, whoever it names.
        $context = GateHarness::context(GatePlainPayload::class, '/os/app/notes', null);
        $context->authResult = new AuthResult(false, GateHarness::user(GateHarness::OWNER, UserRole::Owner, ''));
        try {
            $this->gate('site-a')->handle($context);
            self::fail('a failed sign-in opened an app that is off');
        } catch (AppClosedException $e) {
            self::assertSame('notes', $e->app);
        }
    }

    #[Test]
    public function off_app_still_opens_for_the_owner(): void
    {
        $this->access->states['site-a'] = ['notes' => AppSiteState::Off];

        self::assertSame('open', $this->ask(GatePlainPayload::class, self::NOTES, self::owner()));
        self::assertSame('open', $this->ask(GateNotesApiPayload::class, '/os/notes', self::owner(), 'site-a', 'POST'));
    }

    #[Test]
    public function restricted_app_refuses_an_account_without_a_grant(): void
    {
        $this->access->states['site-a'] = ['notes' => AppSiteState::Restricted];

        self::assertSame('closed:notes', $this->ask(GatePlainPayload::class, self::NOTES, self::editor()));
        self::assertSame('closed:notes', $this->ask(GatePlainPayload::class, self::NOTES, GateHarness::user(GateHarness::MEMBER_A, UserRole::Member, 'site-a')));
        self::assertSame('closed:notes', $this->ask(GatePlainPayload::class, self::NOTES, null));
        self::assertSame('closed:notes', $this->ask(GatePlainPayload::class, self::NOTES, new GateForeignPrincipal()), 'a principal nobody can read is a guest');
    }

    #[Test]
    public function restricted_app_opens_for_a_granted_account_and_for_the_site_admin(): void
    {
        $this->access->states['site-a'] = ['notes' => AppSiteState::Restricted];
        $this->access->grants[] = 'site-a|notes|' . GateHarness::EDITOR_A;

        self::assertSame('open', $this->ask(GatePlainPayload::class, self::NOTES, self::editor()));
        self::assertSame('open', $this->ask(GatePlainPayload::class, self::NOTES, self::admin()), 'no grant needed');
        self::assertSame('open', $this->ask(GatePlainPayload::class, self::NOTES, new GatePersonalToken(GateHarness::EDITOR_A)), 'the account\'s token');
        self::assertSame('closed:notes', $this->ask(GatePlainPayload::class, self::NOTES, new GatePersonalToken(GateHarness::ADMIN_A)), 'an admin\'s token is an account, and has no grant');
        self::assertSame('open', $this->ask(GatePlainPayload::class, self::NOTES, new GateNamingPrincipal()), 'the site\'s own credential');
    }

    #[Test]
    public function failed_sign_in_that_names_an_owner_or_a_granted_account_is_a_guest(): void
    {
        $this->access->states['site-a'] = ['notes' => AppSiteState::Restricted];
        $this->access->grants[] = 'site-a|notes|' . GateHarness::EDITOR_A;
        $gate = $this->gate('site-a');

        foreach ([self::owner(), self::admin(), self::editor()] as $named) {
            try {
                $gate->handle(GateHarness::failedContext(GatePlainPayload::class, self::NOTES, $named));
                self::fail('a failed sign-in opened a restricted app for ' . $named->getId());
            } catch (AppClosedException $e) {
                self::assertSame('notes', $e->headers()['X-Os-App-Closed']);
            }
        }
        self::assertSame('open', $this->ask(GatePlainPayload::class, self::NOTES, self::owner()), 'the same owner, signed in');
        self::assertSame('open', $this->ask(GatePlainPayload::class, self::NOTES, self::editor()), 'the same grant, signed in');

        $this->access->states['site-a'] = ['notes' => AppSiteState::Off];
        try {
            $gate->handle(GateHarness::failedContext(GatePlainPayload::class, self::NOTES, self::owner()));
            self::fail('a failed sign-in naming the owner opened an app that is off');
        } catch (AppClosedException $e) {
            self::assertSame('notes', $e->headers()['X-Os-App-Closed']);
        }
    }

    #[Test]
    public function grant_on_site_a_opens_nothing_on_site_b(): void
    {
        $this->access->states['site-a'] = ['notes' => AppSiteState::Restricted];
        $this->access->states['site-b'] = ['notes' => AppSiteState::Restricted];
        $this->access->states[''] = ['notes' => AppSiteState::Restricted];
        $this->access->grants[] = 'site-a|notes|' . GateHarness::EDITOR_A;

        self::assertSame('open', $this->ask(GatePlainPayload::class, self::NOTES, self::editor(), 'site-a'));
        self::assertSame('closed:notes', $this->ask(GatePlainPayload::class, self::NOTES, self::editor(), 'site-b'));
        self::assertSame('closed:notes', $this->ask(GatePlainPayload::class, self::NOTES, self::admin(), 'site-b'), 'site A\'s admin is an account on B');
        self::assertSame('closed:notes', $this->ask(GatePlainPayload::class, self::NOTES, self::editor(), ''), 'nor on the root site');
    }

    #[Test]
    public function payload_outside_the_entry_path_follows_its_part_of_app_attribute(): void
    {
        $this->access->states['site-a'] = ['notes' => AppSiteState::Off];

        self::assertSame('closed:notes', $this->ask(GateNotesApiPayload::class, '/os/notes', self::editor()));
        self::assertSame('closed:notes', $this->ask(GateNotesApiPayload::class, '/os/notes', self::editor(), 'site-a', 'POST'));
        self::assertSame('open', $this->ask(GatePlainPayload::class, '/os/notes', self::editor()), 'the same path without the attribute is no app\'s');
        self::assertSame('closed:notes', $this->ask(GateNotesApp::class, '/elsewhere', self::editor()), 'the app\'s own class');
    }

    #[Test]
    public function part_of_app_naming_no_app_is_refused_for_everyone(): void
    {
        self::assertSame('closed:-', $this->ask(GateOrphanPayload::class, '/os/orphan', self::owner()));
        self::assertSame('closed:-', $this->ask(GateOrphanPayload::class, '/os/orphan', self::editor()));
        self::assertSame('closed:-', $this->ask(GateOrphanPayload::class, '/os/orphan', null));
        self::assertSame(0, $this->access->reads, 'there is no app to ask the site about');
    }

    #[Test]
    public function two_apps_of_one_name_are_both_refused(): void
    {
        self::assertSame('closed:-', $this->ask(GateTwinOneApp::class, '/os/app/twin-one', self::owner()));
        self::assertSame('closed:-', $this->ask(GateTwinTwoApp::class, '/os/app/twin-two', self::owner()));
        self::assertSame('closed:-', $this->ask(GateTwinPayload::class, '/os/twin', self::admin()));
    }

    #[Test]
    public function lost_site_refuses_everyone_but_the_owner(): void
    {
        // What the root site says is not what a lost site says.
        $this->access->states[''] = ['notes' => AppSiteState::On];
        $lost = GateHarness::gate($this->access, GateHarness::site(null, true));

        foreach ([self::editor(), self::admin(), null] as $principal) {
            try {
                $lost->handle(GateHarness::context(GatePlainPayload::class, self::NOTES, $principal));
                self::fail('a request with no site opened an app');
            } catch (AppClosedException $e) {
                self::assertSame('notes', $e->app);
            }
        }
        $lost->handle(GateHarness::context(GatePlainPayload::class, self::NOTES, self::owner()));
        self::assertSame(0, $this->access->reads, 'no site, so no site\'s state is read: not the root site\'s either');
    }

    #[Test]
    public function essential_app_passes_whatever_the_site_says(): void
    {
        $this->access->states['site-a'] = ['settings' => AppSiteState::Off];
        $this->access->down = true;

        self::assertSame('open', $this->ask(GatePlainPayload::class, '/os/app/settings', GateHarness::user(GateHarness::MEMBER_A, UserRole::Member, 'site-a')));
        self::assertSame('open', $this->ask(GatePlainPayload::class, '/os/app/settings/password', self::editor(), 'site-a', 'POST'));
        self::assertSame(0, $this->access->reads);
    }

    #[Test]
    public function operator_only_app_refuses_a_site_admin(): void
    {
        $this->access->states['site-a'] = ['terminal' => AppSiteState::On];

        self::assertSame('closed:terminal', $this->ask(GatePlainPayload::class, '/os/app/terminal', self::admin()));
        self::assertSame('closed:terminal', $this->ask(GatePlainPayload::class, '/os/app/terminal', new GateNamingPrincipal()));
        self::assertSame('open', $this->ask(GatePlainPayload::class, '/os/app/terminal', self::owner()));
        self::assertSame(0, $this->access->reads, 'no site manages it');
    }

    #[Test]
    public function unreadable_store_refuses_everyone_but_the_owner(): void
    {
        $this->access->down = true;

        self::assertSame('closed:notes', $this->ask(GatePlainPayload::class, self::NOTES, self::editor()));
        self::assertSame('closed:notes', $this->ask(GatePlainPayload::class, self::NOTES, self::admin()));
        self::assertSame('open', $this->ask(GatePlainPayload::class, self::NOTES, self::owner()));
    }

    #[Test]
    public function install_that_keeps_no_app_access_refuses_only_what_the_code_says(): void
    {
        $gate = GateHarness::gate(null, GateHarness::site(null, null));

        $gate->handle(GateHarness::context(GatePlainPayload::class, self::NOTES, null));
        $gate->handle(GateHarness::context(GatePlainPayload::class, self::NOTES, self::editor()));
        try {
            $gate->handle(GateHarness::context(GatePlainPayload::class, '/os/app/terminal', self::admin()));
            self::fail('an app for the operator only opened for an admin');
        } catch (AppClosedException $e) {
            self::assertSame('terminal', $e->app);
        }
    }

    #[Test]
    public function refusal_carries_x_os_app_closed_and_one_message_for_off_and_restricted(): void
    {
        $this->access->states['site-a'] = ['notes' => AppSiteState::Off];
        $off = $this->refusal(GatePlainPayload::class, self::NOTES, self::editor());
        $this->access->states['site-a'] = ['notes' => AppSiteState::Restricted];
        $restricted = $this->refusal(GatePlainPayload::class, self::NOTES, self::editor());
        $this->access->down = true;
        $unreadable = $this->refusal(GatePlainPayload::class, self::NOTES, self::editor());
        $broken = $this->refusal(GateOrphanPayload::class, '/os/orphan', self::editor());

        foreach ([$off, $restricted, $unreadable, $broken] as $refusal) {
            self::assertSame('This app is not open on this site.', $refusal->getMessage());
            self::assertSame(HttpStatus::Forbidden, $refusal->getStatusCode());
        }
        self::assertSame(['X-Os-App-Closed' => 'notes'], $off->headers());
        self::assertSame($off->headers(), $restricted->headers());
        self::assertSame($off->headers(), $unreadable->headers());
        self::assertSame(['X-Os-App-Closed' => '-'], $broken->headers());
        self::assertSame(['X-Os-App-Closed' => 'My%20Notes%0D%0AX-Evil'], (new AppClosedException("My Notes\r\nX-Evil"))->headers(), 'a name never breaks out of its header');
    }

    #[Test]
    public function gate_runs_after_the_os_admin_gate_and_before_csrf(): void
    {
        $gate = (new \ReflectionClass(AppAccessGate::class))->getAttributes(AsPipelineListener::class)[0]->newInstance();
        $csrf = (new \ReflectionClass(CsrfListener::class))->getAttributes(AsPipelineListener::class)[0]->newInstance();

        self::assertSame(AuthCheck::class, $gate->phase);
        // AuthorizationListener is 0 and semitexa/os's OsAdminGate 5: neither is a package this one requires.
        self::assertSame(6, $gate->priority);
        self::assertSame(AuthCheck::class, $csrf->phase);
        self::assertSame(10, $csrf->priority);
    }

    private function ask(string $payload, string $path, ?AuthenticatableInterface $principal, string $site = 'site-a', string $method = 'GET'): string
    {
        try {
            /** @var class-string $payload */
            $this->gate($site)->handle(GateHarness::context($payload, $path, $principal, $method));
        } catch (AppClosedException $e) {
            return 'closed:' . $e->headers()['X-Os-App-Closed'];
        }

        return 'open';
    }

    private function refusal(string $payload, string $path, ?AuthenticatableInterface $principal, string $site = 'site-a', string $method = 'GET'): AppClosedException
    {
        try {
            /** @var class-string $payload */
            $this->gate($site)->handle(GateHarness::context($payload, $path, $principal, $method));
        } catch (AppClosedException $e) {
            return $e;
        }
        self::fail("{$method} {$path} was not refused");
    }

    /** The gate on a tenancy install, at site $site ('' is the root site). */
    private function gate(string $site): AppAccessGate
    {
        return GateHarness::gate($this->access, self::siteOf($site));
    }

    private static function siteOf(string $site): RequestSite
    {
        return GateHarness::site($site === '' ? new DefaultTenantContext() : GateHarness::tenant($site), true);
    }

    private static function owner(): AuthenticatableInterface
    {
        return GateHarness::user(GateHarness::OWNER, UserRole::Owner, '');
    }

    private static function admin(): AuthenticatableInterface
    {
        return GateHarness::user(GateHarness::ADMIN_A, UserRole::Admin, 'site-a');
    }

    private static function editor(): AuthenticatableInterface
    {
        return GateHarness::user(GateHarness::EDITOR_A, UserRole::Editor, 'site-a');
    }
}
