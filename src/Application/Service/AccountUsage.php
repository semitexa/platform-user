<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Application\Service;

use Semitexa\Auth\Context\AuthContextStore;
use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Orm\OrmManager;
use Semitexa\Orm\Query\Operator;
use Semitexa\Orm\Query\ResourceModelQuery;
use Semitexa\Orm\Query\SystemScopeToken;
use Semitexa\Orm\Repository\DomainRepository;
use Semitexa\Platform\User\Application\Db\MySQL\Model\UsageEntryResourceModel;
use Semitexa\Platform\User\Auth\UserPrincipal;
use Semitexa\Platform\User\Domain\Enum\UsagePeriod;
use Semitexa\Platform\User\Domain\Model\UsageEntry;

/**
 * Usage counters per account, metric and period: an app records what an
 * account used, the account reads its own, the operator reads everyone's.
 *
 * The account is the one signed in on the request, never a parameter: the
 * entries are #[OwnerScoped], so a read sees the signed-in account's rows
 * and a write is stamped with it. With nobody signed in nothing is recorded
 * and every counter reads zero.
 *
 * A counter is the sum of its entries over the period; nothing is read and
 * written back, so two requests counting at once both count.
 */
#[AsService]
final class AccountUsage
{
    #[InjectAsReadonly]
    protected OrmManager $orm;

    private ?DomainRepository $entries = null;

    /** @var (\Closure(): \DateTimeImmutable)|null */
    private ?\Closure $clock = null;

    /**
     * The same counters read and written as of the moment $clock gives: a
     * test, or a job replaying a period.
     *
     * @param \Closure(): \DateTimeImmutable $clock
     */
    public function withClock(\Closure $clock): self
    {
        $clone = clone $this;
        $clone->clock = $clock;

        return $clone;
    }

    /** Count $amount of $metric for the signed-in account; false when nobody is signed in. */
    public function record(string $metric, int $amount = 1): bool
    {
        self::assertMetric($metric);
        if ($amount < 1) {
            throw new \InvalidArgumentException("Usage is recorded in amounts of at least 1; got {$amount}.");
        }
        $tenant = self::signedInTenant();
        if ($tenant === null) {
            return false;
        }

        $this->entries()->forTenant($tenant)->insert(new UsageEntry(
            id: self::uuid(),
            tenantId: $tenant,
            // Stamped with the signed-in account by the owner scope, whatever is said here.
            ownerId: '',
            metric: $metric,
            amount: $amount,
            recordedAt: $this->now(),
        ));

        return true;
    }

    /** What the signed-in account used of $metric in the period holding $at (now by default). */
    public function used(string $metric, UsagePeriod $period, ?\DateTimeImmutable $at = null): int
    {
        self::assertMetric($metric);
        $tenant = self::signedInTenant();
        if ($tenant === null) {
            return 0;
        }
        $query = $this->within($this->entries()->forTenant($tenant)->query(), $period, $at ?? $this->now())
            ->where(UsageEntryResourceModel::column('metric'), Operator::Equals, $metric);

        return (int) $query->sum(UsageEntryResourceModel::column('amount'));
    }

    /**
     * The operator's view: every account of every site, per metric, for the
     * period holding $at. Rows sorted by metric, then by the biggest use.
     *
     * @return list<array{metric: string, account: string, used: int}>
     */
    public function report(UsagePeriod $period, ?string $metric = null, ?\DateTimeImmutable $at = null): array
    {
        if ($metric !== null) {
            self::assertMetric($metric);
        }
        $token = SystemScopeToken::issue();
        $all = $this->entries()->withoutTenantScope($token)->acrossOwners($token);
        $at ??= $this->now();

        $metrics = $metric !== null
            ? [$metric]
            : array_map('strval', array_keys(
                $this->within($all->query(), $period, $at)->aggregate()->sumBy(UsageEntryResourceModel::column('metric'), UsageEntryResourceModel::column('amount')),
            ));
        sort($metrics);

        $rows = [];
        foreach ($metrics as $name) {
            $byAccount = $this->within($all->query(), $period, $at)
                ->where(UsageEntryResourceModel::column('metric'), Operator::Equals, $name)
                ->aggregate()
                ->sumBy(UsageEntryResourceModel::column('ownerId'), UsageEntryResourceModel::column('amount'));
            foreach ($byAccount as $account => $used) {
                $rows[] = ['metric' => $name, 'account' => (string) $account, 'used' => (int) $used];
            }
        }

        return $rows;
    }

    private function within(ResourceModelQuery $query, UsagePeriod $period, \DateTimeImmutable $at): ResourceModelQuery
    {
        [$start, $end] = $period->range($at);
        if ($start !== null && $end !== null) {
            $column = UsageEntryResourceModel::column('recordedAt');
            $query->where($column, Operator::GreaterThanOrEquals, $start->format('Y-m-d H:i:s'))
                ->where($column, Operator::LessThan, $end->format('Y-m-d H:i:s'));
        }

        return $query;
    }

    /** The signed-in account's site ('' for an account of no site), or null when nobody is signed in. */
    private static function signedInTenant(): ?string
    {
        $principal = AuthContextStore::getUser();

        return $principal instanceof UserPrincipal ? $principal->user->getTenantId() : null;
    }

    private static function assertMetric(string $metric): void
    {
        if (preg_match('/\A[a-z0-9]+(?:[._-][a-z0-9]+)*\z/', $metric) !== 1 || strlen($metric) > 100) {
            throw new \InvalidArgumentException("A usage metric is lowercase words joined by dots, dashes or underscores, such as 'notes.created'; got '{$metric}'.");
        }
    }

    private function now(): \DateTimeImmutable
    {
        return $this->clock !== null ? ($this->clock)() : new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    private function entries(): DomainRepository
    {
        return $this->entries ??= ($this->orm ?? throw new \RuntimeException('OrmManager not injected into ' . self::class . '.'))
            ->repository(UsageEntryResourceModel::class, UsageEntry::class);
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
