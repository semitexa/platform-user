<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Domain\Model;

/**
 * One recorded use: an account took $amount of $metric at $recordedAt. A
 * counter is the sum of its entries over a period, so two requests counting
 * at once both count: nothing is read and written back.
 */
final readonly class UsageEntry
{
    public function __construct(
        private string $id,
        private string $tenantId,
        private string $ownerId,
        private string $metric,
        private int $amount,
        private \DateTimeImmutable $recordedAt,
    ) {}

    public function getId(): string
    {
        return $this->id;
    }

    public function getTenantId(): string
    {
        return $this->tenantId;
    }

    public function getOwnerId(): string
    {
        return $this->ownerId;
    }

    public function getMetric(): string
    {
        return $this->metric;
    }

    public function getAmount(): int
    {
        return $this->amount;
    }

    public function getRecordedAt(): \DateTimeImmutable
    {
        return $this->recordedAt;
    }
}
