<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Application\Service;

use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Attribute\WorkerState;
use Semitexa\Core\Auth\AuthenticatableInterface;
use Semitexa\Core\Discovery\DiscoveredRoute;
use Semitexa\Core\Log\StaticLoggerBridge;
use Semitexa\Core\Tool\AppAccessDecision;
use Semitexa\Core\Tool\AppAccessInterface;
use Semitexa\Core\Tool\AppAccessRule;
use Semitexa\Core\Tool\AppAccessSubject;
use Semitexa\Core\Tool\AppCatalog;
use Semitexa\Core\Tool\UnknownAppException;

/**
 * semitexa/core's AppAccessRule asked for the request at hand: the one composition of the rule,
 * the site of the request ({@see RequestSite}), who is signed in ({@see AppAccessSubjects}) and
 * the apps of the running code. Every door of this install asks here, so none builds a second
 * rule or a second catalog: the route gate ({@see \Semitexa\Platform\User\Pipeline\AppAccessGate})
 * through {@see ofRoute()}, a launcher or a listing through {@see opens()} and {@see onSite()}.
 *
 * The site is read at call time, the principal is the caller's argument, and nothing of a
 * request is kept: what this holds is the code's apps and which app each route belongs to, one
 * per worker.
 *
 * The answer is the site's, never the role's: a caller keeps every ceiling it had.
 */
#[AsService]
final class CurrentAppAccess
{
    /** Where the sites' states and grants are kept; absent in an install that keeps none. */
    #[InjectAsReadonly(optional: true)]
    protected AppAccessInterface $access;

    #[InjectAsReadonly]
    protected RequestSite $site;

    #[WorkerState('The apps of the running code, read once per worker; holds no request data.')]
    private static ?AppCatalog $catalog = null;

    /** @var array<string, string|false|null> route => its app's name, null for no app's, false for an app nobody can vouch for */
    #[WorkerState('Which app each route belongs to, keyed by payload class and route template: derived from code, bounded by the route count; holds no request data.')]
    private static array $appOfRoute = [];

    /**
     * The gate's question: what this site says to $principal about the app $route belongs to.
     *
     * A route of no app is Unmanaged with no name. A route whose app the catalog cannot vouch for
     * (a #[PartOfApp] naming no app, two apps of one name) is Refused with no name, for everyone,
     * the owner too: no app is there to ask the rule about, and the mistake is in the code.
     *
     * @return array{decision: AppAccessDecision, app: ?string} the app's #[AsApp] name where it has one
     */
    public function ofRoute(DiscoveredRoute $route, ?AuthenticatableInterface $principal): array
    {
        $name = self::appOf($route);
        if ($name === null) {
            return ['decision' => AppAccessDecision::Unmanaged, 'app' => null];
        }
        if ($name === false) {
            return ['decision' => AppAccessDecision::Refused, 'app' => null];
        }

        return ['decision' => $this->decide($name, $principal), 'app' => $name];
    }

    /**
     * What this site says to $principal about the app named $app (its #[AsApp] name). A name that
     * is no app's, or that two apps took, is Refused.
     */
    public function decide(string $app, ?AuthenticatableInterface $principal): AppAccessDecision
    {
        $siteId = $this->site->id();

        return $this->decideAs($app, AppAccessSubjects::of($principal, $siteId, $this->site->context()), $siteId);
    }

    /**
     * What site $siteId says to $subject about the app named $app, for a caller that names both
     * itself: the console, which runs in no request and asks about a site and an account it was
     * given (app:access). The same rule and the same apps as every door; a name that is no app's,
     * or that two apps took, is Refused.
     *
     * @param string|null $siteId as {@see RequestSite::id()} gives it: '' for the single site, null for a lost one
     */
    public function decideAs(string $app, AppAccessSubject $subject, ?string $siteId): AppAccessDecision
    {
        $asApp = self::catalog()->find($app);
        if ($asApp === null) {
            return AppAccessDecision::Refused;
        }

        return $this->rule()->decide($asApp, $subject, $siteId);
    }

    /**
     * The listing's question: whether $principal is offered $app on this site.
     *
     * The site's word never lifts a ceiling. A grant (a role's too: the rule does not compare a
     * role with the app's audience) and a site that turned the app on both answer yes whatever
     * $moduleScope says, so a limit that must hold whatever the site says — the caller's role
     * ceiling, the app's audience — goes in $ceiling and nowhere else: false there is no, for
     * a granted account as well.
     *
     * @param bool $ceiling whether the caller's role and audience checks let $principal have the
     *        app at all. It has no default: a caller with no such check of its own says true
     *        and means it
     * @param bool $moduleScope whether the caller's own module offers the app where the site says
     *        nothing about it. Only that: a grant or a site that turned the app on overrides it,
     *        so it is never the place for a role or an audience check
     */
    public function opens(string $app, ?AuthenticatableInterface $principal, bool $ceiling, bool $moduleScope = true): bool
    {
        if (!$ceiling) {
            return false;
        }

        return $this->decide($app, $principal)->opens($moduleScope);
    }

    /**
     * Whether the app is on this site at all, for a listing that has no person. A restricted app
     * is there; who of the site opens it is {@see opens()}'s.
     *
     * @param bool $moduleRule whether the caller's module offers the app where the site says
     *        nothing; a site that turned the app on overrides it, so it is no role or audience check
     */
    public function onSite(string $app, bool $moduleRule = true): bool
    {
        $asApp = self::catalog()->find($app);

        return $asApp !== null && $this->rule()->decideForSite($asApp, $this->site->id())->opens($moduleRule);
    }

    /** Read these apps instead of discovering them (tests); null goes back to the code's own. */
    public static function useCatalog(?AppCatalog $catalog): void
    {
        self::$catalog = $catalog;
        self::$appOfRoute = [];
    }

    private function rule(): AppAccessRule
    {
        return new AppAccessRule(isset($this->access) ? $this->access : null);
    }

    /** The apps of the running code: the one catalog every door and the console read. */
    public static function catalog(): AppCatalog
    {
        return self::$catalog ??= new AppCatalog();
    }

    /** @return string|false|null the app's name; null for a route of no app; false for one whose app cannot be vouched for */
    private static function appOf(DiscoveredRoute $route): string|false|null
    {
        $key = $route->requestClass . "\0" . $route->path;
        if (array_key_exists($key, self::$appOfRoute)) {
            return self::$appOfRoute[$key];
        }

        try {
            /** @var class-string $class */
            $class = $route->requestClass;
            $name = self::catalog()->appOf($class, $route->path);
        } catch (UnknownAppException $e) {
            $name = false;
            // Once per route per worker: the memo answers from here on. A logger that fails does
            // not turn the refusal into an error (review, platform-user#28).
            try {
                StaticLoggerBridge::error('tool', 'A route belongs to an app the catalog cannot vouch for; it is refused for everyone', [
                    'payload' => $route->requestClass,
                    'path' => $route->path,
                    'problem' => $e->getMessage(),
                ]);
            } catch (\Throwable) {
            }
        }

        return self::$appOfRoute[$key] = $name;
    }
}
