<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Application\Db\MySQL\Model;

use Semitexa\Orm\Adapter\MySqlType;
use Semitexa\Orm\Attribute\Column;
use Semitexa\Orm\Attribute\FromTable;
use Semitexa\Orm\Attribute\Index;
use Semitexa\Orm\Attribute\PrimaryKey;
use Semitexa\Orm\Metadata\HasColumnReferences;

/** What an owner did while acting as a user: append-only, one row per request that could change something. */
#[FromTable(name: 'platform_user_act_event')]
#[Index(columns: ['act_id', 'seq'], name: 'idx_platform_user_act_event_act')]
#[Index('occurred_at')]
final readonly class UserActEventResourceModel
{
    use HasColumnReferences;

    public function __construct(
        #[PrimaryKey(strategy: 'manual')]
        #[Column(name: 'id', type: MySqlType::Varchar, length: 36)]
        public string $id,

        #[Column(name: 'act_id', type: MySqlType::Char, length: 32)]
        public string $actId,

        /** `POST /os/app/users/save`, `tool cms.page.update`: what was asked for, never what was sent. */
        #[Column(name: 'action', type: MySqlType::Varchar, length: 255)]
        public string $action,

        #[Column(name: 'occurred_at', type: MySqlType::Datetime)]
        public \DateTimeImmutable $occurredAt,

        /** Microseconds since the epoch: the order of two actions within one second. */
        #[Column(name: 'seq', type: MySqlType::Bigint)]
        public int $seq,
    ) {}
}
