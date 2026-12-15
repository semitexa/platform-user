<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Application\Db\MySQL\Mapper;

use Semitexa\Orm\Attribute\AsMapper;
use Semitexa\Orm\Domain\Contract\ResourceModelMapperInterface;
use Semitexa\Platform\User\Application\Db\MySQL\Model\UsageEntryResourceModel;
use Semitexa\Platform\User\Domain\Model\UsageEntry;

#[AsMapper(resourceModel: UsageEntryResourceModel::class, domainModel: UsageEntry::class)]
final class UsageEntryMapper implements ResourceModelMapperInterface
{
    public function toDomain(object $resourceModel): object
    {
        $resourceModel instanceof UsageEntryResourceModel || throw new \InvalidArgumentException('Unexpected resource model.');

        return new UsageEntry($resourceModel->id, $resourceModel->tenantId, $resourceModel->ownerId, $resourceModel->metric, $resourceModel->amount, $resourceModel->recordedAt);
    }

    public function toSourceModel(object $domainModel): object
    {
        $domainModel instanceof UsageEntry || throw new \InvalidArgumentException('Unexpected domain model.');

        return new UsageEntryResourceModel($domainModel->getId(), $domainModel->getTenantId(), $domainModel->getOwnerId(), $domainModel->getMetric(), $domainModel->getAmount(), $domainModel->getRecordedAt());
    }
}
