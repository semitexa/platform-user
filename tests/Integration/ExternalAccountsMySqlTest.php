<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Auth\Application\Service\ExternalSignInProviders;
use Semitexa\Auth\Domain\Model\ExternalIdentity;
use Semitexa\Core\Event\EventDispatcherInterface;
use Semitexa\Core\Session\Session;
use Semitexa\Core\Session\SessionHandlerInterface;
use Semitexa\Orm\Application\Service\Uuid7;
use Semitexa\Orm\OrmManager;
use Semitexa\Platform\User\Application\Db\MySQL\Repository\PlatformUserRepository;
use Semitexa\Platform\User\Application\Service\EmailVerificationTokenStore;
use Semitexa\Platform\User\Application\Service\ExternalAccounts;
use Semitexa\Platform\User\Application\Service\PasswordHasher;
use Semitexa\Platform\User\Application\Service\SecurityJournal;
use Semitexa\Platform\User\Application\Service\UserAuthenticator;
use Semitexa\Platform\User\Domain\Enum\ExternalEntryOutcome as Outcome;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Enum\UserStatus;
use Semitexa\Platform\User\Domain\Model\ExternalEntry;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;

/** Two things at once, on the orm:sync'ed tables: what one process cannot show on SQLite. */
final class ExternalAccountsMySqlTest extends TestCase
{
    private const string SITE = 'ext-test';

    private string $email;
    private ExternalIdentity $github;

    protected function setUp(): void
    {
        $mark = bin2hex(random_bytes(6));
        $this->email = $mark . '@example.test';
        $this->github = new ExternalIdentity('github', 'https://github.com', $mark, $this->email, true, str_repeat('Ї🌻', 60));
    }

    protected function tearDown(): void
    {
        $orm = new OrmManager();
        $adapter = $orm->getAdapter();
        foreach (['platform_user', 'platform_user_external_sign_in', 'platform_user_security_event', 'platform_user_email_verification'] as $table) {
            $adapter->execute("DELETE FROM {$table} WHERE tenant_id = :site", ['site' => self::SITE]);
        }
        $orm->shutdown();
    }

    /** Whoever had the old password must not keep a way in that they were making at that moment. */
    #[Test]
    public function a_password_set_while_somebody_connects_ends_what_they_were_connecting(): void
    {
        $this->inCoroutines(function (ExternalAccounts $external, PlatformUserRepository $users, OrmManager $orm): void {
            $anna = new PlatformUser(id: Uuid7::generate(), email: $this->email, passwordHash: 'old', tenantId: self::SITE, status: UserStatus::Active);
            $users->save($anna);
            // A minute from now: what is connected is newer than the password, which alone does not end it.
            $now = new \DateTimeImmutable('@' . (time() + 60));
            $session = self::browser();
            self::assertSame(Outcome::ToConfirm, $external->enter($session, $this->github, null, self::SITE, $now)->outcome);
            $external->proven($session, $anna, $now);

            $set = new Channel(1);
            [, $entry] = $this->both(
                fn () => $orm->getTransactionManager()->run(function () use ($users, $anna, $set): void {
                    $users->update(($users->findById($anna->getId()) ?? $anna)->withPasswordHash('new', endsTokens: true));
                    $set->push(true);
                    Coroutine::sleep(0.2); // the other one is at the account by now
                }),
                static function () use ($set, $external, $session, $anna, $now): ExternalEntry {
                    $set->pop(10);

                    return $external->confirm($session, null, $anna, now: $now);
                },
            );

            self::assertInstanceOf(ExternalEntry::class, $entry);
            self::assertSame(Outcome::TryAgain, $entry->outcome);
            self::assertSame([], $external->of($users->findById($anna->getId()) ?? $anna));
        });
    }

    #[Test]
    public function one_new_person_in_two_browsers_at_once_gets_one_account(): void
    {
        $this->inCoroutines(function (ExternalAccounts $external, PlatformUserRepository $users): void {
            $comes = fn (): ExternalEntry => $external->enter(self::browser(), $this->github, null, self::SITE);

            $outcomes = self::outcomes($this->both($comes, $comes));

            // The second came while the first was being written, or right after.
            self::assertContains($outcomes, [['registered', 'signed-in'], ['registered', 'try-again']]);
            $accounts = $users->findAllByEmail($this->email);
            self::assertCount(1, $accounts);
            self::assertSame([Outcome::SignedIn, $accounts[0]->getId()], [($again = $comes())->outcome, $again->letIn()?->getId()]);
            self::assertSame([str_repeat('Ї🌻', 60)], array_map(static fn ($method): string => $method->name, $external->of($accounts[0])));
        });
    }

    /** The one person may have an account of every site and one of this: a provider's account opens one of the two, or nobody would know which. */
    #[Test]
    public function one_provider_s_account_is_connected_to_one_of_two_that_meet(): void
    {
        $this->inCoroutines(function (ExternalAccounts $external, PlatformUserRepository $users): void {
            $owner = new PlatformUser(id: Uuid7::generate(), email: 'o-' . $this->email, passwordHash: 'x', tenantId: '', role: UserRole::Owner, status: UserStatus::Active);
            $member = new PlatformUser(id: Uuid7::generate(), email: 'm-' . $this->email, passwordHash: 'x', tenantId: self::SITE, status: UserStatus::Active);
            try {
                $connects = [];
                foreach ([$owner, $member] as $user) {
                    $users->save($user);
                    $external->connect($session = self::browser(), $this->github, $user);
                    $external->proven($session, $user);
                    $connects[] = static fn (): ExternalEntry => $external->confirm($session, null, $user);
                }

                $outcomes = self::outcomes($this->both(...$connects));

                self::assertContains($outcomes, [['connected', 'try-again'], ['connected', 'taken']]);
                self::assertCount(1, [...$external->of($owner), ...$external->of($member)]);
            } finally {
                $external->endAllOf($owner->getId());
                $users->delete($owner->getId());
            }
        });
    }

    #[Test]
    public function of_two_ways_taken_away_at_once_one_stays(): void
    {
        $this->inCoroutines(function (ExternalAccounts $external, PlatformUserRepository $users): void {
            $nelly = new PlatformUser(id: Uuid7::generate(), email: $this->email, passwordHash: '', tenantId: self::SITE, status: UserStatus::Active);
            $users->save($nelly);
            foreach ([$this->github, new ExternalIdentity('gitlab', 'https://gitlab.com', $this->github->subject, $this->email, true)] as $identity) {
                $external->connect($session = self::browser(), $identity, $nelly);
                $external->proven($session, $nelly);
                self::assertSame(Outcome::Connected, $external->confirm($session, null, $nelly)->outcome);
            }

            $taken = $this->both(...array_map(static fn ($way): \Closure => static fn (): bool => $external->disconnect($nelly, $way->id), $external->of($nelly)));

            sort($taken);
            self::assertSame([false, true], $taken);
            self::assertCount(1, $external->of($nelly));
        });
    }

    /**
     * @param list<mixed> $entries
     * @return list<string> in alphabetical order: which of the two was first is chance
     */
    private static function outcomes(array $entries): array
    {
        $outcomes = [];
        foreach ($entries as $entry) {
            self::assertInstanceOf(ExternalEntry::class, $entry, $entry instanceof \Throwable ? (string) $entry : '');
            $outcomes[] = $entry->outcome->value;
        }
        sort($outcomes);

        return $outcomes;
    }

    /** @return list<mixed> what each answered, or what it threw */
    private function both(\Closure ...$acts): array
    {
        $said = new Channel(count($acts));
        foreach (array_values($acts) as $i => $act) {
            Coroutine::create(static function () use ($i, $act, $said): void {
                try {
                    $answer = $act();
                } catch (\Throwable $e) {
                    $answer = $e;
                }
                $said->push([$i, $answer]);
            });
        }
        $answers = [];
        foreach ($acts as $_) {
            $one = $said->pop(30);
            self::assertIsArray($one, 'both ended');
            $answers[$one[0]] = $one[1];
        }
        ksort($answers);

        return array_values($answers);
    }

    private static function browser(): Session
    {
        return new Session(bin2hex(random_bytes(16)), new class implements SessionHandlerInterface {
            public function read(string $sessionId): array { return []; }
            public function write(string $sessionId, array $data, ?int $lifetime = null): void {}
            public function destroy(string $sessionId): void {}
        }, 's', 3600);
    }

    /** @param \Closure(ExternalAccounts, PlatformUserRepository, OrmManager): void $test */
    private function inCoroutines(\Closure $test): void
    {
        $failure = null;
        Coroutine\run(static function () use ($test, &$failure): void {
            $orm = new OrmManager();
            try {
                self::assertSame('mysql', $orm->getDriver(), 'bin/semitexa test:run runs on MySQL');
                $users = new PlatformUserRepository();
                $journal = new SecurityJournal();
                $links = new EmailVerificationTokenStore();
                $external = new ExternalAccounts();
                $authenticator = new UserAuthenticator();
                foreach ([$users, $journal, $links, $external] as $service) {
                    self::set($service, 'orm', $orm);
                }
                self::set($authenticator, 'users', $users);
                self::set($authenticator, 'hasher', new PasswordHasher());
                $wiring = [
                    'users' => $users, 'authenticator' => $authenticator, 'signUpLinks' => $links, 'journal' => $journal,
                    'providers' => new class extends ExternalSignInProviders {
                        protected function installed(): array { return []; }
                    },
                    'events' => new class implements EventDispatcherInterface {
                        public function create(string $eventClass, array $payload = []): object { throw new \LogicException('not asked here'); }
                        public function dispatch(object $event): void {}
                        public function addPostDispatchHook(callable $hook): void {}
                    },
                ];
                foreach ($wiring as $property => $service) {
                    self::set($external, $property, $service);
                }
                $test($external, $users, $orm);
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

    private static function set(object $object, string $property, mixed $value): void
    {
        (new \ReflectionProperty($object, $property))->setValue($object, $value);
    }
}
