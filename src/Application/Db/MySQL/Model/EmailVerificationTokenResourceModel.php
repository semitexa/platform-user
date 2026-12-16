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
 * One sign-up confirmation link, kept like a reset link
 * ({@see PasswordResetTokenResourceModel}): the SHA-256 of its token, single
 * use through `used_at`, void once the account's credential version moves on
 * (a later sign-up of the same address).
 */
#[FromTable(name: 'platform_user_email_verification')]
#[Index(columns: ['user_id', 'created_at'], name: 'idx_platform_user_email_verification_user')]
#[Index('expires_at')]
final readonly class EmailVerificationTokenResourceModel
{
    use HasColumnReferences;

    public function __construct(
        #[PrimaryKey(strategy: 'manual')]
        #[Column(name: 'token_hash', type: MySqlType::Char, length: 64)]
        public string $tokenHash,

        #[Column(name: 'user_id', type: MySqlType::Varchar, length: 36)]
        public string $userId,

        #[Column(name: 'tenant_id', type: MySqlType::Varchar, length: 64)]
        public string $tenantId,

        #[Column(name: 'created_at', type: MySqlType::Datetime)]
        public \DateTimeImmutable $createdAt,

        #[Column(name: 'expires_at', type: MySqlType::Datetime)]
        public \DateTimeImmutable $expiresAt,

        #[Column(name: 'used_at', type: MySqlType::Datetime, nullable: true)]
        public ?\DateTimeImmutable $usedAt = null,

        /** The account's credential version when the link was sent: a later sign-up of the address voids it. */
        #[Column(name: 'credential_version', type: MySqlType::Int, default: 0)]
        public int $credentialVersion = 0,
    ) {}
}
