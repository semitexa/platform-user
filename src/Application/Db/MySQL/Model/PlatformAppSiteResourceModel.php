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
 * What one site says about one app (semitexa/core AppSiteState): off, on or restricted. No row is
 * the module rule the site had before. `tenant_id` '' is the single site of an install without
 * tenancy. Written by AppAccessStore only.
 */
#[FromTable(name: 'platform_app_site')]
#[Index(columns: ['tenant_id', 'app'], unique: true, name: 'uniq_platform_app_site')]
final readonly class PlatformAppSiteResourceModel
{
    use HasColumnReferences;

    public function __construct(
        #[PrimaryKey(strategy: 'manual')]
        #[Column(name: 'id', type: MySqlType::Varchar, length: 36)]
        public string $id,
        #[Column(name: 'tenant_id', type: MySqlType::Varchar, length: 64)]
        public string $tenantId,
        #[Column(name: 'app', type: MySqlType::Varchar, length: 128)]
        public string $app,
        #[Column(name: 'state', type: MySqlType::Varchar, length: 16)]
        public string $state,
        /** Who set it: an account id, or '' for the install's console. */
        #[Column(name: 'updated_by', type: MySqlType::Varchar, length: 36)]
        public string $updatedBy,
        #[Column(name: 'updated_at', type: MySqlType::Datetime)]
        public \DateTimeImmutable $updatedAt,
    ) {}
}
