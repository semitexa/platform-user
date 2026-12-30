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
 * Every change to app access, and who made it: append-only, written by AppAccessStore in the same
 * call as the change, so the console, a window, an MCP tool and a host's own code are all recorded.
 * Unlike an account's security journal it names the actor.
 */
#[FromTable(name: 'platform_app_access_event')]
#[Index(columns: ['tenant_id', 'seq'], name: 'idx_platform_app_access_event_site')]
final readonly class PlatformAppAccessEventResourceModel
{
    use HasColumnReferences;

    public function __construct(
        #[PrimaryKey(strategy: 'manual')]
        #[Column(name: 'id', type: MySqlType::Varchar, length: 36)]
        public string $id,
        #[Column(name: 'tenant_id', type: MySqlType::Varchar, length: 64)]
        public string $tenantId,
        /** An app's name, or `group:<role id>` for a change of a group (AppGroups). */
        #[Column(name: 'app', type: MySqlType::Varchar, length: 128)]
        public string $app,
        /** `state`, `grant` or `revoke`; of a group `group-create`, `group-rename`, `member-add` or `member-remove`. */
        #[Column(name: 'action', type: MySqlType::Varchar, length: 16)]
        public string $action,
        /** The new state (`off`, `on`, `restricted`, '' for back to the module rule), or the grant's subject as `user:<id>` / `role:<id>`; of a group its new name, or the member as `user:<id>`. */
        #[Column(name: 'detail', type: MySqlType::Varchar, length: 64)]
        public string $detail,
        /** An account id, or '' for the install's console. */
        #[Column(name: 'actor_id', type: MySqlType::Varchar, length: 36)]
        public string $actorId,
        #[Column(name: 'occurred_at', type: MySqlType::Datetime)]
        public \DateTimeImmutable $occurredAt,
        /** Microseconds since the epoch, rising within a worker: the order of two changes made in one second. */
        #[Column(name: 'seq', type: MySqlType::Bigint)]
        public int $seq,
    ) {}
}
