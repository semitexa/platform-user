<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Application\Service;

use Semitexa\Core\Attribute\AsEventListener;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Auth\Event\MachineCredentialIssued;
use Semitexa\Core\Event\EventExecution;
use Semitexa\Platform\User\Domain\Enum\SecurityEventKind;

/** Writes the event to the token's account's security journal; see {@see PersonalTokenJournal}. */
#[AsEventListener(event: MachineCredentialIssued::class, execution: EventExecution::Sync)]
final class TokenIssuedJournalListener
{
    #[InjectAsReadonly]
    protected PersonalTokenJournal $tokens;

    public function handle(MachineCredentialIssued $event): void
    {
        $this->tokens->record(SecurityEventKind::TokenIssued, $event->getCredentialId(), $event->getAccountId(), $event->getTenantId(), $event->getName());
    }
}
