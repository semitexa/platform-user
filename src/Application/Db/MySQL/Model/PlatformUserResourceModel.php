<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Application\Db\MySQL\Model;

use Semitexa\Orm\Adapter\MySqlType;
use Semitexa\Orm\Attribute\Column;
use Semitexa\Orm\Attribute\FromTable;
use Semitexa\Orm\Attribute\PrimaryKey;
use Semitexa\Orm\Attribute\Version;
use Semitexa\Orm\Metadata\HasColumnReferences;
use Semitexa\Orm\Metadata\HasRelationReferences;

#[FromTable(name: 'platform_user')]
final readonly class PlatformUserResourceModel
{
    use HasColumnReferences;
    use HasRelationReferences;

    public function __construct(
        #[PrimaryKey(strategy: 'uuid')]
        #[Column(type: MySqlType::Binary, length: 16)]
        public string $id,

        #[Column(name: 'email', type: MySqlType::Varchar, length: 255)]
        public string $email,

        #[Column(name: 'password_hash', type: MySqlType::LongText)]
        public string $passwordHash,

        #[Column(name: 'display_name', type: MySqlType::Varchar, length: 255)]
        public string $displayName,

        #[Column(name: 'tenant_id', type: MySqlType::Varchar, length: 64)]
        public string $tenantId,

        #[Column(name: 'role', type: MySqlType::Varchar, length: 32)]
        public string $role,

        #[Column(name: 'status', type: MySqlType::Varchar, length: 16)]
        public string $status,

        #[Column(name: 'created_at', type: MySqlType::Datetime, nullable: true)]
        public \DateTimeImmutable $createdAt,

        #[Column(name: 'updated_at', type: MySqlType::Datetime, nullable: true)]
        public ?\DateTimeImmutable $updatedAt,

        #[Column(name: 'last_login_at', type: MySqlType::Datetime, nullable: true)]
        public ?\DateTimeImmutable $lastLoginAt,

        #[Column(name: 'failed_attempts', type: MySqlType::Int)]
        public int $failedAttempts,

        #[Column(name: 'locked_until', type: MySqlType::Datetime, nullable: true)]
        public ?\DateTimeImmutable $lockedUntil,

        /**
         * An operator chose this password, so the person it belongs to has not.
         *
         * Defaults to false: an account whose password was never issued by
         * someone else has nothing to replace, and a column that defaulted the
         * other way would demand a change from every existing account on the
         * first deploy.
         */
        #[Column(name: 'password_issued_by_operator', type: MySqlType::Boolean, default: false)]
        public bool $passwordIssuedByOperator = false,

        /** Raised by every new password, and when the account is disabled or let in again; a session holding a lower one is over. */
        #[Column(name: 'credential_version', type: MySqlType::Int, default: 0)]
        public int $credentialVersion = 0,

        /**
         * Optimistic lock: every update guards on the version it read. A
         * sign-in's bookkeeping spends a whole password hash between its read
         * and its write, long enough for a password change to land in between.
         */
        #[Version]
        #[Column(name: 'row_version', type: MySqlType::Int, default: 0)]
        public int $rowVersion = 0,

        /** A token made before this acts as the account no more; set where they all end, in the same write. */
        #[Column(name: 'tokens_count_from', type: MySqlType::Datetime, nullable: true)]
        public ?\DateTimeImmutable $tokensCountFrom = null,
    ) {}
}
