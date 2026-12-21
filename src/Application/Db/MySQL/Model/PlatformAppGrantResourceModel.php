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
 * An app granted on one site to an account or to a stored role (a group) of that site or a shared
 * one. The row carries its own `tenant_id`, so a shared role grants only where a row names the site.
 * Read only while the site restricts the app. Written by AppAccessStore only.
 */
#[FromTable(name: 'platform_app_grant')]
#[Index(columns: ['tenant_id', 'app', 'subject_type', 'subject_id'], unique: true, name: 'uniq_platform_app_grant')]
#[Index(columns: ['subject_type', 'subject_id'], name: 'idx_platform_app_grant_subject')]
final readonly class PlatformAppGrantResourceModel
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
        /** `user` or `role`. */
        #[Column(name: 'subject_type', type: MySqlType::Varchar, length: 8)]
        public string $subjectType,
        #[Column(name: 'subject_id', type: MySqlType::Varchar, length: 36)]
        public string $subjectId,
        /** Who granted it: an account id, or `cli` for the install's console. */
        #[Column(name: 'created_by', type: MySqlType::Varchar, length: 36)]
        public string $createdBy,
        #[Column(name: 'created_at', type: MySqlType::Datetime)]
        public \DateTimeImmutable $createdAt,
    ) {}
}
