<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Application\Service;

use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;
use Semitexa\Platform\User\Domain\Enum\SecurityEventKind;

/**
 * A personal access token's life in its account's security journal: issued, first used,
 * revoked. One entry per token and kind, however often the credential store reports it:
 * semitexa/api reports a revoke again when it is repeated and a first use again when the
 * report was lost (api#48), and the journal keys each on the token's id. A credential that
 * acts as no account, or names no site, or whose account is gone, is nobody's journal.
 */
#[AsService]
final class PersonalTokenJournal
{
    #[InjectAsReadonly]
    protected SecurityJournal $journal;

    #[InjectAsReadonly]
    protected PlatformUserRepositoryInterface $users;

    public function record(SecurityEventKind $kind, string $credentialId, ?string $accountId, ?string $tenantId, string $name, ?\DateTimeImmutable $now = null): bool
    {
        if ($accountId === null || trim($accountId) === '' || $tenantId === null || trim($tenantId) === '' || trim($credentialId) === '') {
            return false;
        }

        // Only into the journal of an account that is still there, on the token's site: a
        // revoke reported after the account was deleted must not write back the journal its
        // deletion erased (review, platform-user#24).
        $account = $this->users->findById($accountId);
        if ($account === null || $account->getTenantId() !== $tenantId) {
            return false;
        }

        // The token's name, which its owner chose; never its id, half of what authenticates.
        return $this->journal->record($accountId, $tenantId, $kind, '', $now ?? new \DateTimeImmutable(), ['name' => mb_substr($name, 0, 120)], $credentialId);
    }
}
