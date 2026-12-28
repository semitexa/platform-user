<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Application\Service\Uuid7;
use Semitexa\Orm\OrmManager;
use Semitexa\Orm\Repository\DomainRepository;
use Semitexa\Platform\User\Application\Db\MySQL\Repository\PlatformUserRepository;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Exception\EmailChangeRefusedException;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Swoole\Coroutine\WaitGroup;

/**
 * Found in review of platform-user#31: an owner and a site's account written at once both found the
 * address free, and neither could sign in on that site. On the orm:sync'ed tables, under an address
 * of its own.
 */
final class OneAddressTwoAccountsMySqlTest extends TestCase
{
    private string $email;

    protected function setUp(): void
    {
        $this->email = bin2hex(random_bytes(6)) . '@example.test';
    }

    protected function tearDown(): void
    {
        $orm = new OrmManager();
        $orm->getAdapter()->execute('DELETE FROM platform_user WHERE email = :e', ['e' => $this->email]);
        $orm->shutdown();
    }

    #[Test]
    public function an_account_waits_for_an_owner_being_stored_and_is_refused(): void
    {
        $this->inCoroutines(function (PlatformUserRepository $users, OrmManager $orm): void {
            $stored = new Channel(1);

            $said = $this->both(
                fn () => $orm->getTransactionManager()->run(function () use ($users, $stored): void {
                    $users->save($this->account('', UserRole::Owner));
                    $stored->push(true);
                    Coroutine::sleep(0.1); // the other one is at the question by now
                }),
                function () use ($users, $stored): void {
                    self::assertTrue($stored->pop(10));
                    $users->save($this->account('clinic', UserRole::Member));
                },
            );

            self::assertSame(['stored', 'refused'], $said);
            self::assertSame(['owner of ""'], $this->having($users));
        });
    }

    /** Each has written its own and waits for the other's: the database ends one, which is run again. */
    #[Test]
    public function of_two_that_wait_for_each_other_one_is_stored(): void
    {
        $this->inCoroutines(function (PlatformUserRepository $users, OrmManager $orm): void {
            $users->save($this->account('shop', UserRole::Admin));
            $admin = $users->findByEmail($this->email, 'shop');
            self::assertInstanceOf(PlatformUser::class, $admin);
            $written = [new Channel(1), new Channel(1)];
            $runs = 0;
            $store = function (int $me, PlatformUser $user, \Closure $write) use ($users, $written, &$runs): void {
                (new \ReflectionMethod($users, 'storeAlone'))->invoke($users, $user, static function () use ($me, $write, $written, &$runs): void {
                    $write();
                    ++$runs;
                    $written[$me]->push(true, 0.001);
                    $written[1 - $me]->pop(5);
                    $written[1 - $me]->close();
                });
            };
            $repository = (new \ReflectionMethod($users, 'repository'))->invoke($users);
            self::assertInstanceOf(DomainRepository::class, $repository);
            $owner = $admin->withRole(UserRole::Owner);
            $member = $this->account('clinic', UserRole::Member);

            $said = $this->both(
                static fn () => $store(0, $owner, static fn () => $repository->update($owner)),
                static fn () => $store(1, $member, static fn () => $repository->insert($member)),
            );

            sort($said);
            self::assertSame(['refused', 'stored'], $said);
            self::assertSame(3, $runs, 'one of them was run again');
            self::assertContains($this->having($users), [['owner of "shop"'], ['admin of "shop"', 'member of "clinic"']]);
        });
    }

    /** @return list<string> what became of each */
    private function both(\Closure ...$writes): array
    {
        $said = array_fill(0, count($writes), '');
        $all = new WaitGroup(count($writes));
        foreach (array_values($writes) as $i => $write) {
            Coroutine::create(static function () use ($i, $write, $all, &$said): void {
                try {
                    $write();
                    $said[$i] = 'stored';
                } catch (EmailChangeRefusedException) {
                    $said[$i] = 'refused';
                } catch (\Throwable $e) {
                    $said[$i] = $e::class . ': ' . $e->getMessage();
                } finally {
                    $all->done();
                }
            });
        }
        self::assertTrue($all->wait(30));

        return array_values($said);
    }

    /** @return list<string> */
    private function having(PlatformUserRepository $users): array
    {
        $having = array_map(static fn (PlatformUser $user): string => $user->getRole()->value . ' of "' . $user->getTenantId() . '"', $users->findAllByEmail($this->email));
        sort($having);

        return $having;
    }

    private function account(string $site, UserRole $role): PlatformUser
    {
        return new PlatformUser(id: Uuid7::generate(), email: $this->email, passwordHash: 'x', tenantId: $site, role: $role);
    }

    /** @param \Closure(PlatformUserRepository, OrmManager): void $test */
    private function inCoroutines(\Closure $test): void
    {
        $failure = null;
        Coroutine\run(static function () use ($test, &$failure): void {
            $orm = new OrmManager();
            try {
                self::assertSame('mysql', $orm->getDriver(), 'bin/semitexa test:run runs on MySQL');
                $users = new PlatformUserRepository();
                (new \ReflectionProperty($users, 'orm'))->setValue($users, $orm);
                $test($users, $orm);
            } catch (\Throwable $e) {
                $failure = $e;
            } finally {
                $orm->shutdown();
            }
        });
        if ($failure !== null) {
            throw $failure;
        }
    }
}
