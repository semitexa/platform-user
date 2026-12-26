<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Tests\Support;

use Semitexa\Core\Event\EventDispatcherInterface;
use Semitexa\Platform\User\Application\Service\ActingAsUser;
use Semitexa\Platform\User\Application\Service\DisabledAccount;
use Semitexa\Platform\User\Application\Service\SecurityJournal;
use Semitexa\Platform\User\Application\Service\SignInRegistry;
use Semitexa\Platform\User\Domain\Enum\SecurityEventKind;

/** A DisabledAccount whose parts write down what they were asked for in $said, and throw what $fails names for them. */
final class AccountEndings
{
    /** @var list<array<array-key, mixed>> */
    public array $said = [];

    /** @var array<'sessions'|'acts'|'event', string> */
    public array $fails = [];

    /** False: the entry could not be written. It throws in no case. */
    public bool $journalWrites = true;

    /** @param (\Closure(object): mixed)|null $atEvent what to write down of an event; the event itself by default */
    public function __construct(private readonly ?\Closure $atEvent = null) {}

    public function account(): DisabledAccount
    {
        $account = new DisabledAccount();
        foreach (['signIns' => $this->signIns(), 'acting' => $this->acting(), 'journal' => $this->journal(), 'events' => $this->events()] as $part => $value) {
            (new \ReflectionProperty($account, $part))->setValue($account, $value);
        }

        return $account;
    }

    /** @param 'sessions'|'acts'|'event' $what */
    public function said(string $what, mixed ...$with): void
    {
        $this->said[] = [$what, ...$with];
        if (isset($this->fails[$what])) {
            throw new \RuntimeException($this->fails[$what]);
        }
    }

    public function event(object $event): void
    {
        $this->said('event', $this->atEvent !== null ? ($this->atEvent)($event) : $event);
    }

    private function signIns(): SignInRegistry
    {
        return new class ($this) extends SignInRegistry {
            public function __construct(private readonly AccountEndings $endings) {}

            public function endAll(string $userId, string $reason, \DateTimeImmutable $now, ?int $signedInUnder = null): int
            {
                $this->endings->said('sessions', $userId, $reason, $signedInUnder);

                return 2;
            }
        };
    }

    private function acting(): ActingAsUser
    {
        return new class ($this) extends ActingAsUser {
            public function __construct(private readonly AccountEndings $endings) {}

            public function endAllAs(string $userId, string $reason, \DateTimeImmutable $now): int
            {
                $this->endings->said('acts', $userId, $reason);

                return 1;
            }
        };
    }

    private function journal(): SecurityJournal
    {
        return new class ($this) extends SecurityJournal {
            public function __construct(private readonly AccountEndings $endings) {}

            public function record(string $userId, string $tenantId, SecurityEventKind $kind, string $client, \DateTimeImmutable $now, array $detail = [], ?string $once = null): bool
            {
                $this->endings->said[] = ['journal', $userId, $tenantId, $kind, $client, $detail];

                return $this->endings->journalWrites;
            }
        };
    }

    private function events(): EventDispatcherInterface
    {
        return new class ($this) implements EventDispatcherInterface {
            public function __construct(private readonly AccountEndings $endings) {}

            /** @param array<string, mixed> $payload */
            public function create(string $eventClass, array $payload): object
            {
                throw new \LogicException('Nothing here is made from a payload.');
            }

            public function dispatch(object $event): void
            {
                $this->endings->event($event);
            }

            public function addPostDispatchHook(callable $hook): void {}
        };
    }
}
