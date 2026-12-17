<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Application\Service;

use Semitexa\Core\Attribute\AsEventListener;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Auth\Event\MachineCredentialRevoked;
use Semitexa\Core\Event\EventExecution;
use Semitexa\Platform\User\Domain\Enum\SecurityEventKind;

/** Writes the event to the token's account's security journal; see {@see PersonalTokenJournal}. */
#[AsEventListener(event: MachineCredentialRevoked::class, execution: EventExecution::Sync)]
final class TokenRevokedJournalListener
{
    #[InjectAsReadonly]
    protected PersonalTokenJournal $tokens;

    public function handle(MachineCredentialRevoked $event): void
    {
        $this->tokens->record(SecurityEventKind::TokenRevoked, $event->getCredentialId(), $event->getAccountId(), $event->getTenantId(), $event->getName());
    }
}
