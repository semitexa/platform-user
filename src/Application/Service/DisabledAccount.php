<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Application\Service;

use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Auth\Event\UserDisabled;
use Semitexa\Core\Event\EventDispatcherInterface;
use Semitexa\Platform\User\Domain\Enum\SecurityEventKind;
use Semitexa\Platform\User\Domain\Model\PlatformUser;

/**
 * An account switched off is off for good: its sessions, the owners acting as it and, by
 * {@see UserDisabled}, what other packages keep for it (semitexa/api: access tokens and connected
 * agents) end, and being let in again brings none of it back. Whoever changes an account's status
 * asks here: {@see switchedOff()} right after, {@see beforeLettingIn()} right before.
 *
 * Each kind is ended whether or not the others could be, and then the first failure is thrown.
 */
#[AsService]
final class DisabledAccount
{
    #[InjectAsReadonly]
    protected SignInRegistry $signIns;

    #[InjectAsReadonly]
    protected ActingAsUser $acting;

    #[InjectAsReadonly]
    protected SecurityJournal $journal;

    #[InjectAsReadonly]
    protected EventDispatcherInterface $events;

    /**
     * Its status refuses whatever could not be ended, until {@see beforeLettingIn()} tries again. The journal says it
     * happened, never who did it; an entry it could not write is in the log, and is no failure to end anything.
     */
    public function switchedOff(PlatformUser $user, \DateTimeImmutable $now): void
    {
        [$sessions, $failure] = $this->endAllOf($user, $now);
        $this->journal->record($user->getId(), $user->getTenantId(), SecurityEventKind::Disabled, '', $now, ['sessions_ended' => $sessions]);
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * An account switched off by an earlier release, or whose sweep failed, still has what nothing but
     * its status refuses: letting it in would let that back too. When this throws, it stays off.
     */
    public function beforeLettingIn(PlatformUser $user, \DateTimeImmutable $now): void
    {
        [, $failure] = $this->endAllOf($user, $now);
        if ($failure !== null) {
            throw $failure;
        }
    }

    /** @return array{int, ?\Throwable} how many of its sessions ended, and the first failure */
    private function endAllOf(PlatformUser $user, \DateTimeImmutable $now): array
    {
        $sessions = 0;
        $failure = null;
        foreach ([
            function () use ($user, $now, &$sessions): void {
                $sessions = $this->signIns->endAll($user->getId(), SignInRegistry::ENDED_DISABLED, $now);
            },
            fn (): int => $this->acting->endAllAs($user->getId(), ActingAsUser::ENDED_DISABLED, $now),
            fn () => $this->events->dispatch(new UserDisabled($user->getId(), $user->getTenantId())),
        ] as $end) {
            try {
                $end();
            } catch (\Throwable $e) {
                $failure ??= $e;
            }
        }

        return [$sessions, $failure];
    }
}
