<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Application\Db\MySQL\Model;

use Semitexa\Orm\Adapter\MySqlType;
use Semitexa\Orm\Attribute\Column;
use Semitexa\Orm\Attribute\FromTable;
use Semitexa\Orm\Attribute\Index;
use Semitexa\Orm\Attribute\OwnerScoped;
use Semitexa\Orm\Attribute\PrimaryKey;
use Semitexa\Orm\Attribute\TenantScoped;
use Semitexa\Orm\Metadata\HasColumnReferences;

/**
 * One recorded use of a metric by an account (AccountUsage). Scoped by the
 * site and by the account: an account reads its own entries and no other's;
 * the operator's report reads across accounts, and says so.
 */
#[FromTable(name: 'platform_account_usage')]
#[TenantScoped(column: 'tenant_id')]
#[OwnerScoped(column: 'owner_id')]
#[Index(columns: ['tenant_id', 'owner_id', 'metric', 'recorded_at'], name: 'idx_platform_account_usage_owner')]
#[Index(columns: ['metric', 'recorded_at'], name: 'idx_platform_account_usage_metric')]
final readonly class UsageEntryResourceModel
{
    use HasColumnReferences;

    public function __construct(
        #[PrimaryKey(strategy: 'manual')]
        #[Column(type: MySqlType::Varchar, length: 36)]
        public string $id,

        #[Column(name: 'tenant_id', type: MySqlType::Varchar, length: 64)]
        public string $tenantId,

        #[Column(name: 'owner_id', type: MySqlType::Varchar, length: 64)]
        public string $ownerId,

        #[Column(type: MySqlType::Varchar, length: 100)]
        public string $metric,

        /** Any positive PHP int: bytes counted can pass 2^31. */
        #[Column(type: MySqlType::Bigint)]
        public int $amount,

        #[Column(name: 'recorded_at', type: MySqlType::Datetime)]
        public \DateTimeImmutable $recordedAt,
    ) {}
}
