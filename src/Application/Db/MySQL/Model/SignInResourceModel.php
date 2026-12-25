<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Application\Db\MySQL\Model;

use Semitexa\Orm\Adapter\MySqlType;
use Semitexa\Orm\Attribute\Column;
use Semitexa\Orm\Attribute\FromTable;
use Semitexa\Orm\Attribute\Index;
use Semitexa\Orm\Attribute\PrimaryKey;
use Semitexa\Orm\Metadata\HasColumnReferences;

/**
 * One signed-in session of an account, as the account sees it in its
 * settings: when it began, when it was last seen, a coarse client name.
 *
 * The session carries a random handle; this table keeps only its SHA-256, so
 * a read of the table signs nobody in. `id` is a separate random id the
 * account's own list shows and ends a session by: neither the handle nor the
 * session id is ever on a page. No IP address is kept.
 *
 * `credential_version` is the account's when it signed in: a password set
 * since, or a disable, ends the session at its next request (SignInRegistry::check()).
 */
#[FromTable(name: 'platform_user_sign_in')]
#[Index(columns: ['user_id', 'ended_at'], name: 'idx_platform_user_sign_in_user')]
#[Index(columns: ['id'], unique: true, name: 'uniq_platform_user_sign_in_id')]
#[Index('ended_at')]
final readonly class SignInResourceModel
{
    use HasColumnReferences;

    public function __construct(
        #[PrimaryKey(strategy: 'manual')]
        #[Column(name: 'handle_hash', type: MySqlType::Char, length: 64)]
        public string $handleHash,

        #[Column(name: 'id', type: MySqlType::Char, length: 32)]
        public string $id,

        #[Column(name: 'user_id', type: MySqlType::Varchar, length: 36)]
        public string $userId,

        #[Column(name: 'tenant_id', type: MySqlType::Varchar, length: 64)]
        public string $tenantId,

        #[Column(name: 'credential_version', type: MySqlType::Int, default: 0)]
        public int $credentialVersion,

        #[Column(name: 'started_at', type: MySqlType::Datetime)]
        public \DateTimeImmutable $startedAt,

        #[Column(name: 'last_seen_at', type: MySqlType::Datetime)]
        public \DateTimeImmutable $lastSeenAt,

        /** "Firefox on Linux": what the account needs to tell its sessions apart, nothing more. */
        #[Column(name: 'client', type: MySqlType::Varchar, length: 64)]
        public string $client,

        #[Column(name: 'ended_at', type: MySqlType::Datetime, nullable: true)]
        public ?\DateTimeImmutable $endedAt = null,

        #[Column(name: 'ended_reason', type: MySqlType::Varchar, length: 32, nullable: true)]
        public ?string $endedReason = null,
    ) {}
}
