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
 * An account's security journal: sign-ins, lockouts, passwords set, sessions
 * ended. Written by SecurityJournal::record() only, never updated; read by
 * the account itself. `detail` holds small facts (a reason, a count), never
 * a secret, a token or an address.
 */
#[FromTable(name: 'platform_user_security_event')]
#[Index(columns: ['user_id', 'at'], name: 'idx_platform_user_security_event_user')]
#[Index('at')]
final readonly class SecurityEventResourceModel
{
    use HasColumnReferences;

    public function __construct(
        #[PrimaryKey(strategy: 'manual')]
        #[Column(name: 'id', type: MySqlType::Char, length: 32)]
        public string $id,

        #[Column(name: 'user_id', type: MySqlType::Varchar, length: 36)]
        public string $userId,

        #[Column(name: 'tenant_id', type: MySqlType::Varchar, length: 64)]
        public string $tenantId,

        #[Column(name: 'kind', type: MySqlType::Varchar, length: 32)]
        public string $kind,

        #[Column(name: 'at', type: MySqlType::Datetime)]
        public \DateTimeImmutable $at,

        #[Column(name: 'client', type: MySqlType::Varchar, length: 64)]
        public string $client,

        #[Column(name: 'detail', type: MySqlType::Text)]
        public string $detail,
    ) {}
}
