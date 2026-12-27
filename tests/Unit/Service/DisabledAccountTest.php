<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Tests\Unit\Service;

require_once __DIR__ . '/../../Support/AccountEndings.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Semitexa\Auth\Context\AuthContextStore;
use Semitexa\Core\Auth\AuthenticatableInterface;
use Semitexa\Core\Auth\Event\UserDisabled;
use Semitexa\Platform\User\Application\Service\AccountEmail;
use Semitexa\Platform\User\Auth\UserPrincipal;
use Semitexa\Platform\User\Domain\Enum\SecurityEventKind;
use Semitexa\Platform\User\Domain\Enum\UserStatus;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Semitexa\Platform\User\Domain\Model\UserAct;
use Semitexa\Platform\User\Tests\Support\AccountEndings;

/** What an account had ends when it is switched off, for good (tk-disabled-account-loses-its-tokens-for-good). */
final class DisabledAccountTest extends TestCase
{
    private ?AuthenticatableInterface $signedInBefore = null;

    protected function setUp(): void
    {
        $this->signedInBefore = AuthContextStore::getUser();
        AuthContextStore::clear();
    }

    protected function tearDown(): void
    {
        AuthContextStore::clear();
        if ($this->signedInBefore !== null) {
            AuthContextStore::setUser($this->signedInBefore);
        }
    }

    /** @return iterable<string, array{?AuthenticatableInterface, ?string, array<string, string>}> */
    public static function whoDidIt(): iterable
    {
        $named = static fn (string $name): PlatformUser => new PlatformUser('a-1', 'olena@museum.test', 'x', displayName: $name, tenantId: 'museum');
        $then = new \DateTimeImmutable('2026-12-27 06:00:00');
        yield 'a person with a name' => [new UserPrincipal($named('Olena')), null, ['by' => 'a-1', 'name' => 'Olena']];
        yield 'a person with none' => [new UserPrincipal($named('  ')), null, ['by' => 'a-1']];
        yield 'one whose name is an address' => [new UserPrincipal($named('olena@museum.test')), null, ['by' => 'a-1']];
        yield 'one with a very long name' => [new UserPrincipal($named(str_repeat('Є', 101))), null, ['by' => 'a-1', 'name' => str_repeat('Є', 100)]];
        yield 'an owner acting as that person' => [new UserPrincipal($named('Olena'), new UserAct('act-1', 'o-1', 'a-1', 'museum', 'a question', $then, $then)), null, ['by' => 'o-1']];
        yield 'somebody with an account of another kind' => [new class implements AuthenticatableInterface {
            public function getId(): string { return 'olena@customer.test'; }
            public function getAuthIdentifierName(): string { return 'email'; }
            public function getAuthIdentifier(): string { return 'olena@customer.test'; }
        }, AccountEmail::BY_CONSOLE, []];
        yield 'the console' => [null, AccountEmail::BY_CONSOLE, ['by' => 'console']];
        yield 'a person, whatever is said of nobody' => [new UserPrincipal($named('Olena')), AccountEmail::BY_CONSOLE, ['by' => 'a-1', 'name' => 'Olena']];
        yield 'nobody can tell' => [null, null, []];
    }

    /** @param array<string, string> $who */
    #[Test]
    #[DataProvider('whoDidIt')]
    public function the_journal_says_who_did_it(?AuthenticatableInterface $signedIn, ?string $by, array $who): void
    {
        AuthContextStore::setUser($signedIn);
        $endings = new AccountEndings();

        $endings->account()->switchedOff(self::anna(), new \DateTimeImmutable(), $by);

        self::assertSame(['journal', 'u-1', 'museum', SecurityEventKind::Disabled, '', ['sessions_ended' => 2, ...$who]], $endings->said[3]);
    }

    #[Test]
    public function what_an_account_had_ends_when_it_is_switched_off_and_once_more_before_it_is_let_in(): void
    {
        $endings = new AccountEndings(static fn (object $event): array => [$event::class, ...array_values(get_object_vars($event))]);
        $ends = [['sessions', 'u-1', 'disabled', null], ['acts', 'u-1', 'disabled'], ['event', [UserDisabled::class, 'u-1', 'museum']]];

        $endings->account()->switchedOff(self::anna(), new \DateTimeImmutable());
        self::assertSame([...$ends, ['journal', 'u-1', 'museum', SecurityEventKind::Disabled, '', ['sessions_ended' => 2]]], $endings->said);

        $endings->said = [];
        $endings->account()->beforeLettingIn(self::anna(), new \DateTimeImmutable());
        self::assertSame($ends, $endings->said, 'being let in is no event of the journal');
    }

    /** @param non-empty-array<'sessions'|'acts'|'event', string> $fails */
    #[Test]
    #[TestWith([['sessions' => 'the sessions are away'], 'the sessions are away', 0])]
    #[TestWith([['acts' => 'the acts are away'], 'the acts are away', 2])]
    #[TestWith([['event' => 'the tokens are away'], 'the tokens are away', 2])]
    #[TestWith([['acts' => 'the acts are away', 'event' => 'the tokens are away'], 'the acts are away', 2])]
    public function each_kind_ends_whether_or_not_the_others_could_and_the_first_failure_is_told(array $fails, string $told, int $sessions): void
    {
        $endings = new AccountEndings();
        $endings->fails = $fails;
        $why = [];
        foreach (['switchedOff', 'beforeLettingIn'] as $asked) {
            try {
                $endings->account()->{$asked}(self::anna(), new \DateTimeImmutable());
            } catch (\RuntimeException $e) {
                $why[$asked] = $e->getMessage();
            }
        }

        self::assertSame(['switchedOff' => $told, 'beforeLettingIn' => $told], $why);
        self::assertSame(['sessions', 'acts', 'event', 'journal', 'sessions', 'acts', 'event'], array_column($endings->said, 0));
        self::assertSame(['sessions_ended' => $sessions], $endings->said[3][5], 'the journal says how many sessions did end');
    }

    /** SecurityJournal::record() logs what it could not write, and stops nothing here as nowhere else. */
    #[Test]
    public function an_entry_the_journal_could_not_write_is_no_failure_to_end_anything(): void
    {
        // verify:accept-test-change its double threw, which the journal never does: it answers false, and that is played here
        $endings = new AccountEndings();
        $endings->journalWrites = false;

        $endings->account()->switchedOff(self::anna(), new \DateTimeImmutable());

        self::assertSame(['sessions', 'acts', 'event', 'journal'], array_column($endings->said, 0));
    }

    private static function anna(): PlatformUser
    {
        return new PlatformUser('u-1', 'anna@museum.test', 'x', tenantId: 'museum', status: UserStatus::Disabled);
    }
}
