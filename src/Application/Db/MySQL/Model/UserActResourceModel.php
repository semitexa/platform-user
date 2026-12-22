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
 * One time an owner acted as a user (ActingAsUser). The row is both the audit entry and what
 * every request of the act is checked against, so no act runs without being recorded.
 *
 * `secret_hash` is the SHA-256 of the one-time link's token until the link is followed
 * (`accepted_at`), then of the session's handle: a read of the table opens nothing. It outlives
 * both accounts, which it names by id only.
 */
#[FromTable(name: 'platform_user_act')]
#[Index(columns: ['secret_hash'], unique: true, name: 'uniq_platform_user_act_secret')]
#[Index(columns: ['actor_id', 'started_at'], name: 'idx_platform_user_act_actor')]
#[Index(columns: ['target_id', 'started_at'], name: 'idx_platform_user_act_target')]
#[Index('started_at')]
final readonly class UserActResourceModel
{
    use HasColumnReferences;

    public function __construct(
        #[PrimaryKey(strategy: 'manual')]
        #[Column(name: 'id', type: MySqlType::Char, length: 32)]
        public string $id,

        #[Column(name: 'secret_hash', type: MySqlType::Char, length: 64)]
        public string $secretHash,

        #[Column(name: 'actor_id', type: MySqlType::Varchar, length: 36)]
        public string $actorId,

        /** The owner's own session (platform_user_sign_in.handle_hash): when it ends, the act ends. */
        #[Column(name: 'actor_sign_in', type: MySqlType::Char, length: 64)]
        public string $actorSignIn,

        #[Column(name: 'actor_credential_version', type: MySqlType::Int)]
        public int $actorCredentialVersion,

        #[Column(name: 'target_id', type: MySqlType::Varchar, length: 36)]
        public string $targetId,

        /** The target's site: the only one the link opens and the act runs on. */
        #[Column(name: 'tenant_id', type: MySqlType::Varchar, length: 64)]
        public string $tenantId,

        #[Column(name: 'reason', type: MySqlType::Varchar, length: 500)]
        public string $reason,

        #[Column(name: 'started_at', type: MySqlType::Datetime)]
        public \DateTimeImmutable $startedAt,

        #[Column(name: 'ends_at', type: MySqlType::Datetime)]
        public \DateTimeImmutable $endsAt,

        #[Column(name: 'accepted_at', type: MySqlType::Datetime, nullable: true)]
        public ?\DateTimeImmutable $acceptedAt = null,

        #[Column(name: 'ended_at', type: MySqlType::Datetime, nullable: true)]
        public ?\DateTimeImmutable $endedAt = null,

        #[Column(name: 'ended_reason', type: MySqlType::Varchar, length: 32, nullable: true)]
        public ?string $endedReason = null,
    ) {}
}
