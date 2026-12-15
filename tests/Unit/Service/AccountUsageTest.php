<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Auth\Context\AuthContextStore;
use Semitexa\Core\Auth\AuthContextInterface;
use Semitexa\Core\Auth\AuthenticatableInterface;
use Semitexa\Core\Lifecycle\CarriedContext;
use Semitexa\Core\Lifecycle\PerRequestStateRegistry;
use Semitexa\Orm\Application\Service\Mapping\MapperRegistry;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\OrmManager;
use Semitexa\Orm\Query\AmbientOwner;
use Semitexa\Orm\Repository\DomainRepository;
use Semitexa\Platform\User\Application\Db\MySQL\Mapper\UsageEntryMapper;
use Semitexa\Platform\User\Application\Db\MySQL\Model\UsageEntryResourceModel;
use Semitexa\Platform\User\Application\Service\AccountUsage;
use Semitexa\Platform\User\Auth\UserPrincipal;
use Semitexa\Platform\User\Domain\Enum\UsagePeriod;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Semitexa\Platform\User\Domain\Model\UsageEntry;

/**
 * Two accounts of one site and one of another: each reads its own counters,
 * the operator reads all of them, and a period that ended stays readable.
 */
final class AccountUsageTest extends TestCase
{
    private AccountUsage $usage;

    private \DateTimeImmutable $now;

    /** @var array{mixed, mixed, mixed} the process-wide registrations AmbientOwner::bind() makes once */
    private array $registrations;

    protected function setUp(): void
    {
        $this->registrations = [
            (new \ReflectionProperty(AmbientOwner::class, 'registered'))->getValue(),
            (new \ReflectionProperty(CarriedContext::class, 'keys'))->getValue(),
            (new \ReflectionProperty(PerRequestStateRegistry::class, 'resetters'))->getValue(),
        ];
        $orm = new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true));
        $orm->getAdapter()->execute(
            'CREATE TABLE platform_account_usage (id TEXT PRIMARY KEY, tenant_id TEXT NOT NULL, owner_id TEXT NOT NULL, metric TEXT NOT NULL, amount INTEGER NOT NULL, recorded_at TEXT NOT NULL)',
        );
        $registry = new MapperRegistry();
        $registry->build(mapperClasses: [UsageEntryMapper::class], domainModelClasses: [UsageEntry::class]);

        $this->usage = new AccountUsage();
        (new \ReflectionProperty(AccountUsage::class, 'entries'))->setValue($this->usage, new DomainRepository(
            UsageEntryResourceModel::class,
            UsageEntry::class,
            $orm->getAdapter(),
            $registry,
            writeEngine: $orm->getAggregateWriteEngine(),
        ));
        $this->now = new \DateTimeImmutable('2026-12-15 10:00:00', new \DateTimeZone('UTC'));
        $this->usage = $this->usage->withClock(fn (): \DateTimeImmutable => $this->now);
    }

    protected function tearDown(): void
    {
        AmbientOwner::clear();
        AuthContextStore::clear();
        [$registered, $keys, $resetters] = $this->registrations;
        (new \ReflectionProperty(AmbientOwner::class, 'registered'))->setValue(null, $registered);
        (new \ReflectionProperty(CarriedContext::class, 'keys'))->setValue(null, $keys);
        (new \ReflectionProperty(PerRequestStateRegistry::class, 'resetters'))->setValue(null, $resetters);
    }

    #[Test]
    public function an_account_reads_its_own_counter_and_none_of_another_s(): void
    {
        self::assertTrue($this->as('alice', 'museum', fn (): bool => $this->usage->record('notes.created', 3)));
        $this->as('alice', 'museum', fn (): bool => $this->usage->record('notes.created'));
        $this->as('bob', 'museum', fn (): bool => $this->usage->record('notes.created', 2));

        self::assertSame(4, $this->as('alice', 'museum', fn (): int => $this->usage->used('notes.created', UsagePeriod::Month)));
        self::assertSame(2, $this->as('bob', 'museum', fn (): int => $this->usage->used('notes.created', UsagePeriod::Month)));
        self::assertSame(0, $this->as('carol', 'museum', fn (): int => $this->usage->used('notes.created', UsagePeriod::Month)), 'an account that used nothing reads none of the others\'');
        self::assertSame(0, $this->as('alice', 'museum', fn (): int => $this->usage->used('notes.exported', UsagePeriod::Month)), 'another metric');
    }

    #[Test]
    public function the_operator_reads_every_account_of_every_site(): void
    {
        $this->as('alice', 'museum', fn (): bool => $this->usage->record('notes.created', 3));
        $this->as('bob', 'museum', fn (): bool => $this->usage->record('notes.created', 5));
        $this->as('dora', 'clinic', fn (): bool => $this->usage->record('exports.run'));

        self::assertSame([
            ['metric' => 'exports.run', 'account' => 'dora', 'used' => 1],
            ['metric' => 'notes.created', 'account' => 'bob', 'used' => 5],
            ['metric' => 'notes.created', 'account' => 'alice', 'used' => 3],
        ], $this->usage->report(UsagePeriod::Month));
        self::assertSame([['metric' => 'exports.run', 'account' => 'dora', 'used' => 1]], $this->usage->report(UsagePeriod::Month, 'exports.run'));
    }

    #[Test]
    public function a_period_that_ended_stays_readable_and_the_next_starts_at_zero(): void
    {
        $this->now = new \DateTimeImmutable('2026-11-30 23:59:59', new \DateTimeZone('UTC'));
        $this->as('alice', 'museum', fn (): bool => $this->usage->record('notes.created', 7));
        $this->now = new \DateTimeImmutable('2026-12-01 00:00:00', new \DateTimeZone('UTC'));
        $this->as('alice', 'museum', fn (): bool => $this->usage->record('notes.created', 2));

        self::assertSame(2, $this->as('alice', 'museum', fn (): int => $this->usage->used('notes.created', UsagePeriod::Month)));
        self::assertSame(2, $this->as('alice', 'museum', fn (): int => $this->usage->used('notes.created', UsagePeriod::Day)));
        $november = new \DateTimeImmutable('2026-11-15 12:00:00', new \DateTimeZone('UTC'));
        self::assertSame(7, $this->as('alice', 'museum', fn (): int => $this->usage->used('notes.created', UsagePeriod::Month, $november)));
        self::assertSame(9, $this->as('alice', 'museum', fn (): int => $this->usage->used('notes.created', UsagePeriod::AllTime)));
        self::assertSame([['metric' => 'notes.created', 'account' => 'alice', 'used' => 7]], $this->usage->report(UsagePeriod::Month, at: $november));
    }

    #[Test]
    public function nobody_signed_in_records_nothing_and_reads_zero(): void
    {
        self::assertFalse($this->usage->record('notes.created'));
        self::assertSame(0, $this->usage->used('notes.created', UsagePeriod::AllTime));
        self::assertSame([], $this->usage->report(UsagePeriod::AllTime));
    }

    #[Test]
    public function a_bad_metric_or_amount_is_refused(): void
    {
        foreach ([fn (): bool => $this->usage->record('Notes Created'), fn (): bool => $this->usage->record("notes.created\n"), fn (): bool => $this->usage->record('notes.created', 0)] as $call) {
            try {
                $this->as('alice', 'museum', $call);
                self::fail('accepted');
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function a_month_and_a_day_are_read_in_utc(): void
    {
        [$start, $end] = UsagePeriod::Month->range(new \DateTimeImmutable('2026-12-01 01:30:00', new \DateTimeZone('Europe/Kyiv')));
        self::assertNotNull($start);
        self::assertNotNull($end);
        self::assertSame('2026-11-01 00:00:00', $start->format('Y-m-d H:i:s'), 'Kyiv 01:30 on the 1st is still November in UTC');
        self::assertSame('2026-12-01 00:00:00', $end->format('Y-m-d H:i:s'));
        self::assertSame([null, null], UsagePeriod::AllTime->range(new \DateTimeImmutable()));
    }

    /**
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    private function as(string $account, string $site, \Closure $work): mixed
    {
        $principal = new UserPrincipal(new PlatformUser(id: $account, email: $account . '@example.test', passwordHash: 'x', tenantId: $site, role: UserRole::Member));
        AuthContextStore::setUser($principal);
        AmbientOwner::bind(new class ($principal) implements AuthContextInterface {
            public function __construct(private ?AuthenticatableInterface $user) {}

            public function getUser(): ?AuthenticatableInterface
            {
                return $this->user;
            }

            public function isGuest(): bool
            {
                return $this->user === null;
            }

            public function setUser(?AuthenticatableInterface $user): void
            {
                $this->user = $user;
            }

            public static function get(): ?self
            {
                return null;
            }

            public static function getOrFail(): self
            {
                throw new \LogicException('not used');
            }
        });
        try {
            return $work();
        } finally {
            AmbientOwner::clear();
            AuthContextStore::clear();
        }
    }
}
