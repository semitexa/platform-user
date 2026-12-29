<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Tests\Unit\Console;

require_once __DIR__ . '/../../Support/AccountEndings.php';

use Semitexa\Core\Auth\Event\UserDisabled;
use Semitexa\Core\Auth\Event\UserPasswordReset;
use Semitexa\Core\Event\EventDispatcherInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Platform\User\Domain\Enum\SecurityEventKind;
use Semitexa\Platform\User\Application\Console\Command\UserAddCommand;
use Semitexa\Platform\User\Application\Console\Command\UserDisableCommand;
use Semitexa\Platform\User\Application\Console\Command\UserListCommand;
use Semitexa\Platform\User\Application\Console\Command\UserPasswordCommand;
use Semitexa\Platform\User\Application\Service\PasswordHasher;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;
use Semitexa\Platform\User\Domain\Enum\AccountRefusal;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Enum\UserStatus;
use Semitexa\Platform\User\Domain\Exception\EmailChangeRefusedException;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Semitexa\Platform\User\Tests\Support\AccountEndings;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The account commands an operator runs on a fresh install — user:add,
 * user:password, user:disable, user:list — through Symfony's own tester
 * against an in-memory store that keeps the repository's contract
 * (tk-parity-proof-gaps). Until this test none of them had run once.
 */
final class UserCommandsTest extends TestCase
{
    private CommandUsers $users;

    private PasswordHasher $hasher;

    protected function setUp(): void
    {
        $this->users = new CommandUsers();
        $this->hasher = new PasswordHasher();
        // The cheapest cost the hasher accepts: the suite is not the place to pay for 64 MiB.
        (new \ReflectionProperty(PasswordHasher::class, 'memoryKb'))->setValue($this->hasher, 8192);
        (new \ReflectionProperty(PasswordHasher::class, 'timeCost'))->setValue($this->hasher, 2);
    }

    #[Test]
    public function user_add_creates_an_account_that_can_sign_in(): void
    {
        $add = $this->runCommand(new UserAddCommand(), ['--email' => ' Ada@Example.TEST ', '--password' => 'correct horse', '--tenant' => 't-1', '--name' => 'Ada']);

        self::assertSame(Command::SUCCESS, $add->getStatusCode(), $add->getDisplay());
        $user = $this->users->findByEmail('ada@example.test', 't-1');
        self::assertNotNull($user, 'the address is stored normalised');
        self::assertSame(['Ada', 't-1', UserRole::Admin, UserStatus::Active], [$user->getDisplayName(), $user->getTenantId(), $user->getRole(), $user->getStatus()]);
        self::assertTrue($user->verifyPassword('correct horse'));
        self::assertStringNotContainsString('correct horse', $user->getPasswordHash());
        self::assertStringContainsString('Created ada@example.test as admin of t-1', $add->getDisplay());
    }

    #[Test]
    public function user_add_refuses_what_would_make_a_broken_account(): void
    {
        $cases = [
            'no email' => [['--password' => 'correct horse', '--tenant' => 't-1'], Command::INVALID, 'valid --email'],
            'bad role' => [['--email' => 'a@example.test', '--password' => 'correct horse', '--tenant' => 't-1', '--role' => 'root'], Command::INVALID, '--role must be one of'],
            'admin without a tenant' => [['--email' => 'a@example.test', '--password' => 'correct horse'], Command::INVALID, '--tenant is required'],
            'member without a tenant' => [['--email' => 'a@example.test', '--password' => 'correct horse', '--role' => 'member'], Command::INVALID, '--tenant is required'],
            'short password' => [['--email' => 'a@example.test', '--password' => 'short', '--tenant' => 't-1'], Command::INVALID, 'at least 10 characters'],
        ];
        foreach ($cases as $case => [$options, $status, $message]) {
            $tester = $this->runCommand(new UserAddCommand(), $options);
            self::assertSame($status, $tester->getStatusCode(), $case);
            self::assertStringContainsString($message, $tester->getDisplay(), $case);
        }
        self::assertSame([], $this->users->findAll(null, true), 'nothing refused was stored');
    }

    #[Test]
    public function user_add_refuses_an_address_the_tenant_already_has_but_not_another_tenants(): void
    {
        $this->runCommand(new UserAddCommand(), ['--email' => 'ada@example.test', '--password' => 'correct horse', '--tenant' => 't-1']);

        $again = $this->runCommand(new UserAddCommand(), ['--email' => 'ADA@example.test', '--password' => 'another horse', '--tenant' => 't-1']);
        $elsewhere = $this->runCommand(new UserAddCommand(), ['--email' => 'ada@example.test', '--password' => 'another horse', '--tenant' => 't-2']);

        self::assertSame(Command::FAILURE, $again->getStatusCode());
        self::assertStringContainsString('already exists for tenant t-1', $again->getDisplay());
        self::assertSame(Command::SUCCESS, $elsewhere->getStatusCode(), 'one person may administer two sites');
        self::assertCount(2, $this->users->findAll(null, true));
    }

    /** An owner signs in on every site: beside a site's account with the same address, neither could sign in there. */
    #[Test]
    public function user_add_refuses_an_address_that_an_account_signing_in_there_has(): void
    {
        $add = fn (array $who): CommandTester => $this->runCommand(new UserAddCommand(), $who + ['--password' => 'correct horse']);
        $add(['--email' => 'ada@example.test', '--tenant' => 't-1']);
        $add(['--email' => 'root@example.test', '--role' => 'owner']);

        $owner = $add(['--email' => 'ada@example.test', '--role' => 'owner']);
        $user = $add(['--email' => 'root@example.test', '--tenant' => 't-1']);

        self::assertSame([Command::FAILURE, Command::FAILURE], [$owner->getStatusCode(), $user->getStatusCode()]);
        self::assertStringContainsString('ada@example.test is the address of an account of tenant t-1: with a second account that signs in there too, neither could.', $owner->getDisplay());
        self::assertStringContainsString('root@example.test is the address of an owner, who signs in on every site', $user->getDisplay());
        self::assertCount(2, $this->users->findAll(null, true));

        // Not confirmed yet, a sign-up keeps the address on its own site only.
        $this->users->save(new PlatformUser(id: 'u-1', email: 'eve@example.test', passwordHash: 'x', tenantId: 't-1', role: UserRole::Member, status: UserStatus::Pending));
        self::assertStringContainsString('eve@example.test already exists for tenant t-1.', $add(['--email' => 'eve@example.test', '--tenant' => 't-1'])->getDisplay());
        self::assertSame(Command::SUCCESS, $add(['--email' => 'eve@example.test', '--role' => 'owner'])->getStatusCode());
    }

    #[Test]
    public function user_add_says_that_the_address_was_taken_while_the_password_was_typed(): void
    {
        $this->users->takenOnSave = new PlatformUser(id: 'u-9', email: 'ada@example.test', passwordHash: 'x', role: UserRole::Owner);

        $add = $this->runCommand(new UserAddCommand(), ['--email' => 'ada@example.test', '--password' => 'correct horse', '--tenant' => 't-1']);

        self::assertSame(Command::FAILURE, $add->getStatusCode());
        self::assertStringContainsString('ada@example.test is the address of an owner', $add->getDisplay());
    }

    #[Test]
    public function user_add_makes_a_member_of_one_site_who_manages_no_users(): void
    {
        $add = $this->runCommand(new UserAddCommand(), ['--email' => 'guest@example.test', '--password' => 'correct horse', '--tenant' => 't-1', '--role' => 'member']);

        self::assertSame(Command::SUCCESS, $add->getStatusCode(), $add->getDisplay());
        $user = $this->users->findByEmail('guest@example.test', 't-1');
        self::assertNotNull($user);
        self::assertSame([UserRole::Member, 't-1'], [$user->getRole(), $user->getTenantId()]);
        self::assertFalse($user->getRole()->canManageUsers());
        self::assertFalse($user->getRole()->isStaff());
        self::assertFalse($user->isOwner());
    }

    #[Test]
    public function an_owner_needs_no_tenant(): void
    {
        $owner = $this->runCommand(new UserAddCommand(), ['--email' => 'root@example.test', '--password' => 'correct horse', '--role' => 'owner']);

        self::assertSame(Command::SUCCESS, $owner->getStatusCode(), $owner->getDisplay());
        self::assertSame(UserRole::Owner, $this->account('root@example.test')->getRole());
    }

    #[Test]
    public function user_password_replaces_the_password_and_clears_a_lockout(): void
    {
        $this->users->save((new PlatformUser('u-1', 'ada@example.test', $this->hasher->hash('old password!'), tenantId: 't-1'))->withFailedLogin(1, 900));
        self::assertTrue($this->account('ada@example.test')->isLocked());

        $set = $this->runCommand(new UserPasswordCommand(), ['--email' => 'ada@example.test', '--password' => 'new password!']);

        $user = $this->account('ada@example.test');
        self::assertSame(Command::SUCCESS, $set->getStatusCode(), $set->getDisplay());
        self::assertTrue($user->verifyPassword('new password!'));
        self::assertFalse($user->verifyPassword('old password!'));
        self::assertFalse($user->isLocked(), 'the description promises the lockout goes too');
        self::assertSame(0, $user->getFailedAttempts());
        self::assertFalse($user->isPasswordIssuedByOperator(), 'not demanded unless asked for');
        self::assertNotNull($user->getTokensCountFrom(), 'also where nobody can be told to end its tokens');
    }

    #[Test]
    public function user_password_tells_of_the_reset_and_fails_when_a_listener_did(): void
    {
        $this->users->save(new PlatformUser('u-1', 'ada@example.test', $this->hasher->hash('old password!'), tenantId: 't-1'));
        $sent = [];
        $failWith = null;
        $events = self::resetEvents($sent, $failWith);

        $command = new UserPasswordCommand();
        (new \ReflectionProperty($command, 'events'))->setValue($command, $events);
        $set = $this->runCommand($command, ['--email' => 'ada@example.test', '--password' => 'new password!', '--must-change' => true]);

        self::assertSame(Command::SUCCESS, $set->getStatusCode(), $set->getDisplay());
        self::assertEquals([new UserPasswordReset('u-1', 't-1')], $sent);

        $failWith = new \RuntimeException('the token store is down');
        $again = new UserPasswordCommand();
        (new \ReflectionProperty($again, 'events'))->setValue($again, $events);
        $failed = $this->runCommand($again, ['--email' => 'ada@example.test', '--password' => 'third password!']);

        self::assertSame(Command::FAILURE, $failed->getStatusCode());
        self::assertStringContainsString('personal access tokens could not all be revoked', $failed->getDisplay());
        self::assertStringContainsString('api:credential:revoke', $failed->getDisplay());
        self::assertTrue($this->account('ada@example.test')->verifyPassword('third password!'), 'the password itself stands');
    }

    #[Test]
    public function user_password_must_change_makes_the_owner_replace_it(): void
    {
        $this->users->save(new PlatformUser('u-1', 'ada@example.test', $this->hasher->hash('old password!'), tenantId: 't-1'));

        $set = $this->runCommand(new UserPasswordCommand(), ['--email' => 'ada@example.test', '--password' => 'issued password', '--must-change' => true]);

        self::assertTrue($this->account('ada@example.test')->isPasswordIssuedByOperator());
        self::assertNotNull($this->account('ada@example.test')->getTokensCountFrom());
        self::assertStringContainsString('must replace it', $set->getDisplay());
    }

    #[Test]
    public function an_address_on_two_tenants_needs_the_tenant_named(): void
    {
        $this->users->save(new PlatformUser('u-1', 'ada@example.test', $this->hasher->hash('first password'), tenantId: 't-1'));
        $this->users->save(new PlatformUser('u-2', 'ada@example.test', $this->hasher->hash('second password'), tenantId: 't-2'));

        $ambiguous = $this->runCommand(new UserPasswordCommand(), ['--email' => 'ada@example.test', '--password' => 'new password!']);
        $named = $this->runCommand(new UserPasswordCommand(), ['--email' => 'ada@example.test', '--tenant' => 't-2', '--password' => 'new password!']);

        self::assertSame(Command::FAILURE, $ambiguous->getStatusCode());
        self::assertStringContainsString('Pass --tenant', $ambiguous->getDisplay());
        self::assertSame(Command::SUCCESS, $named->getStatusCode());
        self::assertTrue($this->account('ada@example.test', 't-1')->verifyPassword('first password'), 'the other site is untouched');
        self::assertTrue($this->account('ada@example.test', 't-2')->verifyPassword('new password!'));
    }

    #[Test]
    public function user_disable_revokes_access_and_enable_restores_it(): void
    {
        $this->users->save(new PlatformUser('u-1', 'ada@example.test', $this->hasher->hash('correct horse'), tenantId: 't-1'));

        $off = $this->runCommand(new UserDisableCommand(), ['--email' => 'ada@example.test']);
        $disabled = $this->account('ada@example.test');
        $listed = $this->runCommand(new UserListCommand(), []);
        $listedAll = $this->runCommand(new UserListCommand(), ['--all' => true]);
        $on = $this->runCommand(new UserDisableCommand(), ['--email' => 'ada@example.test', '--enable' => true]);

        self::assertSame(Command::SUCCESS, $off->getStatusCode());
        self::assertSame(UserStatus::Disabled, $disabled->getStatus());
        self::assertFalse($disabled->canAuthenticate(), 'a disabled account cannot sign in');
        self::assertStringContainsString('No users.', $listed->getDisplay(), 'disabled accounts are hidden by default');
        self::assertStringContainsString('disabled', $listedAll->getDisplay());
        self::assertSame(Command::SUCCESS, $on->getStatusCode());
        self::assertTrue($this->account('ada@example.test')->canAuthenticate());
    }

    #[Test]
    public function an_account_is_not_let_in_beside_another_of_its_address(): void
    {
        $this->users->save(new PlatformUser(id: 'u-1', email: 'ada@example.test', passwordHash: 'x', tenantId: 't-1', status: UserStatus::Disabled));
        $refused = function (): void {
            $enable = $this->runCommand(new UserDisableCommand(), ['--email' => 'ada@example.test', '--tenant' => 't-1', '--enable' => true]);
            self::assertSame(Command::FAILURE, $enable->getStatusCode());
            self::assertStringContainsString('Not enabled: Another account that signs in here already has this email.', $enable->getDisplay());
            self::assertSame(UserStatus::Disabled, $this->users->findById('u-1')?->getStatus());
        };

        // The other one was stored at once with it: the store says so.
        $this->users->refusesUpdate = true;
        $refused();

        // A store of the application's own may not ask: the command asks before it.
        $this->users->refusesUpdate = false;
        $this->users->save(new PlatformUser(id: 'u-2', email: 'ada@example.test', passwordHash: 'x', role: UserRole::Owner));
        $refused();
    }

    #[Test]
    public function user_list_shows_each_account_with_its_tenant_role_and_password_state(): void
    {
        $this->users->save(new PlatformUser('u-1', 'ada@example.test', $this->hasher->hash('correct horse'), tenantId: 't-1', role: UserRole::Editor));
        $this->users->save((new PlatformUser('u-2', 'root@example.test', $this->hasher->hash('correct horse'), role: UserRole::Owner))->withPasswordIssuedByOperator($this->hasher->hash('issued password')));

        $all = $this->runCommand(new UserListCommand(), [])->getDisplay();
        $one = $this->runCommand(new UserListCommand(), ['--tenant' => 't-1'])->getDisplay();

        self::assertMatchesRegularExpression('/ada@example\.test\s*\|\s*t-1\s*\|\s*editor\s*\|\s*active\s*\|\s*theirs\s*\|\s*never/', $all);
        self::assertMatchesRegularExpression('/root@example\.test\s*\|\s*—\s*\|\s*owner\s*\|\s*active\s*\|\s*must change/', $all);
        self::assertStringContainsString('ada@example.test', $one);
        self::assertStringNotContainsString('root@example.test', $one);
    }

    private function account(string $email, ?string $tenantId = null): PlatformUser
    {
        $user = $this->users->findByEmail($email, $tenantId);
        self::assertNotNull($user, "no single account for {$email}" . ($tenantId !== null ? " on {$tenantId}" : ''));

        return $user;
    }

    /** @param array<string, mixed> $options */
    /** An owner belongs to no site: one bound to a site was read both ways. */
    #[Test]
    public function an_owner_is_not_made_for_a_site(): void
    {
        $add = $this->runCommand(new UserAddCommand(), ['--email' => 'boss@example.test', '--password' => 'correct horse', '--role' => 'owner', '--tenant' => 'museum']);

        self::assertSame(Command::INVALID, $add->getStatusCode());
        self::assertNull($this->users->findByEmail('boss@example.test'));
    }

    #[Test]
    public function disabling_ends_what_the_account_had_and_journals_it_without_naming_who(): void
    {
        // verify:accept-test-change renamed, not removed: every check of it stands below, and the event other packages hear is checked too
        $this->users->save(new PlatformUser('u-1', 'ada@example.test', $this->hasher->hash('correct horse'), tenantId: 't-1'));
        // What other packages keep for it (access tokens, connected agents) ends by the event, and what the store says of the account by then is written down.
        $endings = new AccountEndings(fn (object $event): array => [$event, $this->users->findById('u-1')?->getStatus()]);
        $disable = function (string ...$options) use ($endings): CommandTester {
            $command = new UserDisableCommand();
            (new \ReflectionProperty($command, 'disabled'))->setValue($command, $endings->account());
            $endings->said = [];

            return $this->runCommand($command, ['--email' => 'ada@example.test'] + array_fill_keys($options, true));
        };
        $ends = [
            ['sessions', 'u-1', 'disabled', null],
            ['acts', 'u-1', 'disabled'], // an owner signed in as them is out too
            ['event', [new UserDisabled('u-1', 't-1'), UserStatus::Disabled]],
        ];
        $journaled = ['journal', 'u-1', 't-1', SecurityEventKind::Disabled, '', ['sessions_ended' => 2, 'by' => 'console']]; // how many, and that no person is known

        self::assertSame(Command::SUCCESS, $disable()->getStatusCode());
        self::assertEquals([...$ends, $journaled], $endings->said);

        // Enabling ends what a failed disable may have left open, first; or it does not enable (review, platform-user#21).
        foreach (['sessions', 'acts', 'event'] as $kept) {
            $endings->fails = [$kept => 'the database is away'];
            $refused = $disable('--enable');
            self::assertSame(Command::FAILURE, $refused->getStatusCode(), $kept);
            self::assertStringContainsString('could not all be ended (the database is away). Run it again.', $refused->getDisplay());
            self::assertSame(UserStatus::Disabled, $this->users->findById('u-1')?->getStatus(), $kept);
        }
        $endings->fails = [];
        self::assertSame(Command::SUCCESS, $disable('--enable')->getStatusCode());
        self::assertEquals($ends, $endings->said, 'while it is still off, and enabling journals nothing');
        self::assertSame(UserStatus::Active, $this->users->findById('u-1')?->getStatus());
        // An account already active keeps what it has: it is not a disable's leftovers.
        self::assertSame(Command::SUCCESS, $disable('--enable')->getStatusCode());
        self::assertSame([], $endings->said);

        // Acts that cannot be ended keep nothing else of the account's alive (review, platform-user#30).
        $endings->fails = ['acts' => 'acts are away'];
        $partly = $disable();
        self::assertSame(Command::SUCCESS, $partly->getStatusCode());
        self::assertStringContainsString('could not all be ended now (acts are away)', $partly->getDisplay());
        self::assertEquals([...$ends, $journaled], $endings->said);
        self::assertSame(UserStatus::Disabled, $this->users->findById('u-1')?->getStatus());
    }

    private function runCommand(Command $command, array $options): CommandTester
    {
        foreach (['users' => $this->users, 'hasher' => $this->hasher, 'disabled' => (new AccountEndings())->account()] as $property => $value) {
            if (property_exists($command, $property) && !($property === 'disabled' && (new \ReflectionProperty($command, $property))->isInitialized($command))) {
                (new \ReflectionProperty($command, $property))->setValue($command, $value);
            }
        }
        // The question helper user:add and user:password prompt with lives on the application.
        $command->setApplication(new Application());
        $tester = new CommandTester($command);
        $tester->execute($options, ['interactive' => false]);

        return $tester;
    }

    /**
     * A dispatcher that keeps what it was given in $sent, or throws $failWith as a listener would.
     *
     * @param list<object> $sent
     */
    private static function resetEvents(array &$sent, ?\Throwable &$failWith = null): EventDispatcherInterface
    {
        return new class ($sent, $failWith) implements EventDispatcherInterface {
            /** @param list<object> $sent */
            public function __construct(private array &$sent, private ?\Throwable &$failWith) {}

            /** @param array<string, mixed> $payload */
            public function create(string $eventClass, array $payload): object
            {
                return new $eventClass();
            }

            public function dispatch(object $event): void
            {
                if ($this->failWith !== null) {
                    throw $this->failWith;
                }
                $this->sent[] = $event;
            }

            public function addPostDispatchHook(callable $hook): void {}
        };
    }
}

/** The repository's contract, in memory: a null tenant matches only when one account does. */
final class CommandUsers implements PlatformUserRepositoryInterface
{
    /** @var array<string, PlatformUser> */
    private array $rows = [];

    /** Stored by somebody else just before the next save(), which is then refused as the store refuses it. */
    public ?PlatformUser $takenOnSave = null;

    public bool $refusesUpdate = false;

    public function findById(string $id): ?PlatformUser
    {
        return $this->rows[$id] ?? null;
    }

    public function findByEmail(string $email, ?string $tenantId = null): ?PlatformUser
    {
        $email = strtolower(trim($email));
        $matches = array_values(array_filter(
            $this->rows,
            static fn (PlatformUser $u): bool => $u->getEmail() === $email && ($tenantId === null || $u->getTenantId() === $tenantId),
        ));

        return count($matches) === 1 ? $matches[0] : null;
    }

    public function findAll(?string $tenantId = null, bool $includeDisabled = false): array
    {
        return array_values(array_filter(
            $this->rows,
            static fn (PlatformUser $u): bool => ($tenantId === null || $u->getTenantId() === $tenantId) && ($includeDisabled || $u->getStatus() === UserStatus::Active),
        ));
    }

    public function save(PlatformUser $user): void
    {
        if ($this->takenOnSave !== null) {
            $this->rows[$this->takenOnSave->getId()] = $this->takenOnSave;
            throw new EmailChangeRefusedException(AccountRefusal::EmailTaken);
        }
        $this->rows[$user->getId()] = $user;
    }

    public function update(PlatformUser $user): void
    {
        if ($this->refusesUpdate) {
            throw new EmailChangeRefusedException(AccountRefusal::EmailTaken);
        }
        if (!isset($this->rows[$user->getId()])) {
            throw new \LogicException('update of an account that was never saved');
        }
        $this->rows[$user->getId()] = $user;
    }

    public function delete(string $id): void
    {
        unset($this->rows[$id]);
    }
}
