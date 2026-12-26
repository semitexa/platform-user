<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Tests\Unit\Service;

require_once __DIR__ . '/../../Support/AccountEndings.php';

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Auth\Event\UserDisabled;
use Semitexa\Platform\User\Domain\Enum\SecurityEventKind;
use Semitexa\Platform\User\Domain\Enum\UserStatus;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Semitexa\Platform\User\Tests\Support\AccountEndings;

/** What an account had ends when it is switched off, for good (tk-disabled-account-loses-its-tokens-for-good). */
final class DisabledAccountTest extends TestCase
{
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

    /** @param non-empty-array<'sessions'|'journal', string> $fails */
    #[Test]
    #[TestWith([['journal' => 'the journal is away'], 'the journal is away'])]
    #[TestWith([['sessions' => 'the sessions are away', 'journal' => 'the journal is away'], 'the sessions are away'])]
    public function a_journal_that_cannot_be_written_is_told_unless_something_else_failed_first(array $fails, string $told): void
    {
        $endings = new AccountEndings();
        $endings->fails = $fails;

        $this->expectExceptionObject(new \RuntimeException($told));
        $endings->account()->switchedOff(self::anna(), new \DateTimeImmutable());
    }

    private static function anna(): PlatformUser
    {
        return new PlatformUser('u-1', 'anna@museum.test', 'x', tenantId: 'museum', status: UserStatus::Disabled);
    }
}
