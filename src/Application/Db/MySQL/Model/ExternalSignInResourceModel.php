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
 * An account of an outside provider that somebody signs in to one of ours with
 * ({@see \Semitexa\Platform\User\Application\Service\ExternalAccounts}).
 *
 * Found by `identity_hash`, the SHA-256 of the provider's server and the person's id there: exact,
 * whatever a column's collation takes for the same. On one site it is one account's. `name` and
 * `address` are what the provider said then, for the person to know it by in their settings.
 */
#[FromTable(name: 'platform_user_external_sign_in')]
#[Index(columns: ['identity_hash', 'tenant_id'], unique: true, name: 'uniq_platform_user_external_sign_in')]
#[Index('user_id')]
final readonly class ExternalSignInResourceModel
{
    use HasColumnReferences;

    public function __construct(
        #[PrimaryKey(strategy: 'manual')]
        #[Column(name: 'id', type: MySqlType::Char, length: 32)]
        public string $id,

        #[Column(name: 'identity_hash', type: MySqlType::Char, length: 64)]
        public string $identityHash,

        #[Column(name: 'user_id', type: MySqlType::Varchar, length: 36)]
        public string $userId,

        /** The account's own site; empty for one bound to none. */
        #[Column(name: 'tenant_id', type: MySqlType::Varchar, length: 64)]
        public string $tenantId,

        #[Column(name: 'provider', type: MySqlType::Varchar, length: 32)]
        public string $provider,

        #[Column(name: 'issuer', type: MySqlType::Varchar, length: 255)]
        public string $issuer,

        #[Column(name: 'name', type: MySqlType::Varchar, length: 120)]
        public string $name,

        #[Column(name: 'address', type: MySqlType::Varchar, length: 255)]
        public string $address,

        #[Column(name: 'connected_at', type: MySqlType::Datetime)]
        public \DateTimeImmutable $connectedAt,

        #[Column(name: 'last_used_at', type: MySqlType::Datetime, nullable: true)]
        public ?\DateTimeImmutable $lastUsedAt = null,
    ) {}
}
