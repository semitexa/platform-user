<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Pipeline;

use Semitexa\Core\Attribute\AsPipelineListener;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Pipeline\AuthCheck;
use Semitexa\Core\Pipeline\PipelineListenerInterface;
use Semitexa\Core\Pipeline\RequestPipelineContext;
use Semitexa\Core\Tool\AppAccessDecision;
use Semitexa\Platform\User\Application\Service\CurrentAppAccess;
use Semitexa\Platform\User\Application\Service\StoredAppAccess;
use Semitexa\Platform\User\Domain\Exception\AppClosedException;

/**
 * Refuses every route of an app the person may not open on this site (tk-app-access-gate).
 *
 * A route belongs to an app by its payload's #[PartOfApp], or by starting under the app's entry
 * path. The gate asks {@see CurrentAppAccess} about that app, the request's site and who is
 * signed in, and answers 403 ({@see AppClosedException}) when the site refuses: an app turned off,
 * a restricted one without a grant, a store that cannot be read, an app the code got wrong. A
 * site that says nothing changes nothing: the route keeps the rules it had. A route of no app
 * costs one array read.
 *
 * It runs for every route, public ones too, so an app that is off is off for a guest as well. It
 * lifts nobody: it runs after AuthorizationListener (0), which resolved who is signed in, and
 * after the console's role gate (5), and it only refuses. Before CsrfListener (10), so a request
 * with no business here is turned away first.
 *
 * An SSE stream re-runs its route on every tick, this phase included, so a revoke ends the stream
 * on the next tick.
 */
#[AsPipelineListener(phase: AuthCheck::class, priority: 6)]
final class AppAccessGate implements PipelineListenerInterface
{
    #[InjectAsReadonly]
    protected CurrentAppAccess $apps;

    public function handle(RequestPipelineContext $context): void
    {
        if ($context->reRun) {
            // A tick of a held-open stream: never the rows the tick before it read.
            StoredAppAccess::clear();
        }

        $auth = $context->authResult;
        // A sign-in that failed is nobody, whoever it names.
        $answer = $this->apps->ofRoute($context->route, $auth !== null && $auth->success ? $auth->user : null);

        if ($answer['decision'] === AppAccessDecision::Refused) {
            throw new AppClosedException($answer['app']);
        }
    }
}
