<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Application\Service;

use Semitexa\Auth\Application\Service\ExternalSignInProviders;
use Semitexa\Auth\Domain\Model\ExternalIdentity;
use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Event\EventDispatcherInterface;
use Semitexa\Core\Log\FallbackErrorLogger;
use Semitexa\Core\Session\SessionInterface;
use Semitexa\Core\Tenant\TenantContextInterface;
use Semitexa\Orm\Adapter\ServerCapability;
use Semitexa\Orm\Application\Service\Transaction\TransactionAwareAdapter;
use Semitexa\Orm\Application\Service\Uuid7;
use Semitexa\Orm\Exception\ConstraintViolationException;
use Semitexa\Orm\Exception\StaleAggregateException;
use Semitexa\Orm\OrmManager;
use Semitexa\Platform\User\Application\Db\MySQL\Repository\PlatformUserRepository;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;
use Semitexa\Platform\User\Domain\Contract\SignInConnectedMailerInterface;
use Semitexa\Platform\User\Domain\Enum\ExternalEntryOutcome;
use Semitexa\Platform\User\Domain\Enum\SecurityEventKind;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Enum\UserStatus;
use Semitexa\Platform\User\Domain\Event\MemberVerified;
use Semitexa\Platform\User\Domain\Exception\EmailChangeRefusedException;
use Semitexa\Platform\User\Domain\Model\ExternalEntry;
use Semitexa\Platform\User\Domain\Model\ExternalSignInMethod;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Semitexa\Platform\User\Domain\Model\WaitingExternalSignIn;
use Semitexa\Platform\User\Domain\Service\SiteAccess;

/**
 * Whose account here somebody is, once an outside provider has said who they are
 * ({@see \Semitexa\Auth\Application\Service\ExternalSignIn}). What a page needs:
 *
 * - enter() on the way back from a sign-in: their account if this provider's account is connected to one; a new
 *   one without a password if nobody here has the address and the site takes sign-ups;
 * - confirm() for the page it may ask for: an account that merely has the same address is never connected
 *   because of that. The person shows it is theirs and says yes: with its password, given there or at a sign-in
 *   in the same browser, or, where it has none, by signing in to it through a provider it is connected to;
 * - connect(), of() and disconnect() for the account's settings. Connecting asks for the same proof: a session
 *   left open must not be enough to let somebody else in for good.
 *
 * What is connected ends as an access token does: with a password set without the old one, and with the account
 * switched off ({@see PlatformUser::getTokensCountFrom()}). Whoever was let in by a stolen password goes with it.
 */
#[AsService]
final class ExternalAccounts
{
    public const string TABLE = 'platform_user_external_sign_in';

    /** How long a provider's account waits for the proof, in seconds. */
    public const int WAITS = 600;

    private const string DATETIME = 'Y-m-d H:i:s';

    #[InjectAsReadonly]
    protected OrmManager $orm;

    #[InjectAsReadonly]
    protected PlatformUserRepositoryInterface $users;

    #[InjectAsReadonly]
    protected UserAuthenticator $authenticator;

    #[InjectAsReadonly]
    protected EmailVerificationTokenStore $signUpLinks;

    #[InjectAsReadonly]
    protected SecurityJournal $journal;

    #[InjectAsReadonly]
    protected EventDispatcherInterface $events;

    #[InjectAsReadonly]
    protected ExternalSignInProviders $providers;

    /** Unset where the service is built by hand (tests): nobody is written to then. */
    #[InjectAsReadonly(optional: true)]
    protected SignInConnectedMailerInterface $mailer;

    /**
     * Somebody came back from a provider's sign-in. Sign in whom the answer lets in ({@see ExternalEntry::letIn()});
     * something may wait in this session for that account, so ask waiting() afterwards.
     *
     * @param ?string $registerAt the site a new account would be made on, null where it takes no sign-ups
     */
    public function enter(SessionInterface $session, ExternalIdentity $identity, ?TenantContextInterface $site, ?string $registerAt = null, ?\DateTimeImmutable $now = null): ExternalEntry
    {
        $now ??= new \DateTimeImmutable();
        $here = static fn (PlatformUser $user): bool => SiteAccess::allows($user, $site);
        $connected = self::ableIfMore(array_filter($this->accountsOf($identity), $here));
        if ($connected !== []) {
            $user = count($connected) === 1 && $connected[0]->getStatus()->canAuthenticate() ? $connected[0] : null;

            return $user === null ? new ExternalEntry(ExternalEntryOutcome::NotLetIn) : $this->signedIn($session, $identity, $user, $now);
        }

        $having = AccountEmail::having($this->users, $identity->email);
        // A sign-up nobody has confirmed is no account yet.
        $accounts = self::ableIfMore(array_filter($having, static fn (PlatformUser $user): bool => $user->getStatus() !== UserStatus::Pending && $here($user)));
        if ($accounts === []) {
            return $registerAt === null
                ? new ExternalEntry(ExternalEntryOutcome::NoAccount)
                : $this->register($identity, $registerAt, $having, $now);
        }
        if (count($accounts) > 1 || !$accounts[0]->getStatus()->canAuthenticate()) {
            return new ExternalEntry(ExternalEntryOutcome::NotLetIn);
        }

        return $this->wait($session, $identity, $accounts[0], $now);
    }

    /** The signed-in person wants to sign in through this provider's account as well: confirm() comes next, unless they can already. */
    public function connect(SessionInterface $session, ExternalIdentity $identity, PlatformUser $signedIn, ?\DateTimeImmutable $now = null): ExternalEntry
    {
        foreach ($this->accountsOf($identity) as $user) {
            if ($user->getId() === $signedIn->getId()) {
                return new ExternalEntry(ExternalEntryOutcome::Connected, $user);
            }
            if (SiteAccess::meet($user, $signedIn)) {
                return new ExternalEntry(ExternalEntryOutcome::Taken);
            }
        }

        return $this->wait($session, $identity, $signedIn, $now ?? new \DateTimeImmutable());
    }

    /** What waits for a proof in this browser, for the page that asks: whose account, and which one would be connected. */
    public function waiting(SessionInterface $session, ?\DateTimeImmutable $now = null): ?WaitingExternalSignIn
    {
        $waiting = $session->getPayload(WaitingExternalSignInSegment::class)->waiting();
        $age = $waiting === null ? 0 : ($now ?? new \DateTimeImmutable())->getTimestamp() - $waiting->since;

        return $age < 0 || $age > self::WAITS ? null : $waiting;
    }

    /** The account it waits for. */
    public function waitingFor(WaitingExternalSignIn $waiting): ?PlatformUser
    {
        return $this->users->findById($waiting->userId);
    }

    /**
     * Somebody has just given the password of an account in this browser. If something waits for that very account,
     * this is the proof, and confirm() needs no password while they stay signed in. Only ever to be called from the
     * request that signed them in: an open session proves nothing. Nor does a provider, which may let a browser
     * through without asking anybody: enter() takes it for a proof of an account without a password alone.
     */
    public function proven(SessionInterface $session, PlatformUser $signedIn, ?\DateTimeImmutable $now = null): void
    {
        $waiting = $this->waiting($session, $now);
        $session->setPayload($waiting === null || $waiting->userId !== $signedIn->getId()
            ? new WaitingExternalSignInSegment() // somebody else's: what waited is not for them to see
            : WaitingExternalSignInSegment::of(new WaitingExternalSignIn($waiting->identity, $waiting->userId, $waiting->since, $signedIn->getCredentialVersion())));
    }

    /** Somebody signed in here, which proves nothing by itself: what waits for another account goes. */
    public function arrived(SessionInterface $session, PlatformUser $signedIn, ?\DateTimeImmutable $now = null): void
    {
        if ($this->waiting($session, $now)?->userId !== $signedIn->getId()) {
            $this->forget($session);
        }
    }

    /**
     * Whether confirm() takes what waits without a password. A proof ends with the sign-in that gave it: whoever sits
     * there after the session was ended has shown nothing.
     *
     * @param ?PlatformUser $signedIn who is signed in in this browser now, as themselves
     */
    public function isProven(WaitingExternalSignIn $waiting, ?PlatformUser $signedIn): bool
    {
        return $signedIn !== null && $waiting->userId === $signedIn->getId() && $waiting->provenUnder === $signedIn->getCredentialVersion();
    }

    /** They said no. */
    public function forget(SessionInterface $session): void
    {
        $session->setPayload(new WaitingExternalSignInSegment());
    }

    /**
     * The person said yes to what waits: connect it, once the account is shown to be theirs. The password is checked
     * as at a sign-in, lockout included; limit how often a page may ask, as that one does.
     *
     * @param ?PlatformUser $signedIn who is signed in in this browser now, as themselves ({@see isProven()})
     */
    public function confirm(SessionInterface $session, ?TenantContextInterface $site, ?PlatformUser $signedIn, #[\SensitiveParameter] string $password = '', ?\DateTimeImmutable $now = null): ExternalEntry
    {
        $now ??= new \DateTimeImmutable();
        $waiting = $this->waiting($session, $now);
        $user = $waiting === null ? null : $this->waitingFor($waiting);
        if ($waiting === null || $user === null || !$user->getStatus()->canAuthenticate() || !SiteAccess::allows($user, $site)) {
            $this->forget($session);

            return new ExternalEntry(ExternalEntryOutcome::Expired);
        }
        if (!$this->isProven($waiting, $signedIn) || $waiting->provenUnder !== $user->getCredentialVersion()) {
            $attempt = $password === '' ? null : $this->authenticator->attemptAt($user->getEmail(), $password, $site);
            if ($attempt?->user?->getId() !== $user->getId()) {
                return new ExternalEntry(ExternalEntryOutcome::NotProven, failure: $attempt?->failure);
            }
            $user = $attempt->user;
        }
        $this->forget($session);
        foreach ($this->accountsOf($waiting->identity) as $other) {
            if ($other->getId() === $user->getId()) {
                return new ExternalEntry(ExternalEntryOutcome::Connected, $user);
            }
            if (SiteAccess::meet($other, $user)) {
                return new ExternalEntry(ExternalEntryOutcome::Taken);
            }
        }
        $refused = $this->write(function () use ($waiting, $user, $now): void {
            $this->store($waiting->identity, $user, $now);
            $this->orm->getTransactionManager()->afterCommit(fn () => $this->tell($user, $waiting->identity));
        });

        return new ExternalEntry($refused ?? ExternalEntryOutcome::Connected, $refused === null ? $user : null);
    }

    /** @return list<ExternalSignInMethod> what signs in to the account, the oldest first */
    public function of(PlatformUser $user): array
    {
        $methods = [];
        foreach ($this->rows('user_id = :it', $user->getId()) as $row) {
            if (self::stands($row, $user)) {
                $methods[] = new ExternalSignInMethod(
                    $row['id'], $row['provider'], $row['issuer'], $row['name'], $row['address'],
                    self::time($row['connected_at']) ?? new \DateTimeImmutable('@0'), self::time($row['last_used_at']),
                );
            }
        }

        return $methods;
    }

    /** Whether the account keeps a way in without one of them: a password, or another. */
    public function mayDisconnect(PlatformUser $user): bool
    {
        return $user->getPasswordHash() !== '' || count($this->of($user)) > 1;
    }

    /** @return bool whether it was theirs and is gone; the only way in stays ({@see mayDisconnect()}) */
    public function disconnect(PlatformUser $user, string $id, ?\DateTimeImmutable $now = null): bool
    {
        return $this->orm->getTransactionManager()->runWithRetry(function () use ($user, $id, $now): bool {
            // First, before anything is read: of two at once, the second is to see what the first has left.
            $db = $this->orm->getQueryAdapter();
            $db->execute('SELECT id FROM platform_user WHERE id = :id' . self::held($db), ['id' => Uuid7::toBytes($user->getId())])->fetchOne();
            foreach ($this->mayDisconnect($user) ? $this->of($user) : [] as $method) {
                if ($method->id === $id) {
                    $db->execute('DELETE FROM ' . self::TABLE . ' WHERE id = :id', ['id' => $id]);
                    $this->journal->record($user->getId(), $user->getTenantId(), SecurityEventKind::ExternalSignInDisconnected, '', $now ?? new \DateTimeImmutable(), [
                        'provider' => $method->provider, 'name' => $method->name, 'address' => $method->address,
                    ]);

                    return true;
                }
            }

            return false;
        });
    }

    /** Everything connected to an account that is gone, switched off, or was given a new password. */
    public function endAllOf(string $userId): int
    {
        return $this->orm->getQueryAdapter()->execute('DELETE FROM ' . self::TABLE . ' WHERE user_id = :user_id', ['user_id' => $userId])->rowCount;
    }

    private function signedIn(SessionInterface $session, ExternalIdentity $identity, PlatformUser $user, \DateTimeImmutable $now): ExternalEntry
    {
        $user->getPasswordHash() === '' ? $this->proven($session, $user, $now) : $this->arrived($session, $user, $now);
        $signedIn = $user->withSuccessfulLogin($now, withPassword: false);
        try {
            $this->users->update($signedIn);
            $this->orm->getQueryAdapter()->execute(
                'UPDATE ' . self::TABLE . ' SET last_used_at = :now WHERE identity_hash = :hash AND user_id = :user_id',
                ['now' => self::at($now), 'hash' => self::hash($identity), 'user_id' => $user->getId()],
            );
        } catch (\Throwable $e) {
            FallbackErrorLogger::log('When an account last signed in could not be written', ['user' => $user->getId(), 'error' => $e->getMessage()]);
        }

        return new ExternalEntry(ExternalEntryOutcome::SignedIn, $signedIn);
    }

    private function wait(SessionInterface $session, ExternalIdentity $identity, PlatformUser $user, \DateTimeImmutable $now): ExternalEntry
    {
        $session->setPayload(WaitingExternalSignInSegment::of(new WaitingExternalSignIn($identity, $user->getId(), $now->getTimestamp())));

        return new ExternalEntry(ExternalEntryOutcome::ToConfirm, $user);
    }

    /**
     * A new member, active at once: the provider has verified the address. A sign-up waiting for its link there is
     * theirs to take over, but nothing its maker chose: that may be a stranger who waits for the owner of the address
     * to confirm it, and would then know the password.
     *
     * @param list<PlatformUser> $having every account with the address
     */
    private function register(ExternalIdentity $identity, string $site, array $having, \DateTimeImmutable $now): ExternalEntry
    {
        $draft = null;
        foreach ($having as $user) {
            $draft = $user->getTenantId() === $site && $user->getStatus() === UserStatus::Pending ? $user : $draft;
        }
        $user = $draft?->withDisplayName($identity->name)->withPasswordHash('')->withRole(UserRole::Member)->withStatus(UserStatus::Active) ?? new PlatformUser(
            id: Uuid7::generate(),
            email: PlatformUserRepository::normalizeEmail($identity->email),
            passwordHash: '',
            displayName: $identity->name,
            tenantId: $site,
            role: UserRole::Member,
            status: UserStatus::Active,
            createdAt: $now,
        );
        $refused = $this->write(function () use ($identity, $user, $draft, $now): void {
            $draft === null ? $this->users->save($user) : $this->users->update($user);
            $this->signUpLinks->revokeAll($user->getId(), $now);
            $this->store($identity, $user, $now);
        }, new MemberVerified($user->getId(), $user->getTenantId()));

        return $refused === null
            ? new ExternalEntry(ExternalEntryOutcome::Registered, $this->users->findById($user->getId()) ?? $user)
            : new ExternalEntry($refused);
    }

    /**
     * All of it or none, and $then is told inside the same transaction, once: what a listener did outside the
     * database is not taken back, so nothing is run again after it.
     *
     * @return ?ExternalEntryOutcome why nothing was written; null when all was
     */
    private function write(\Closure $write, ?MemberVerified $then = null): ?ExternalEntryOutcome
    {
        $told = false;
        try {
            $this->orm->getTransactionManager()->runWithRetry(function () use ($write, $then, &$told): void {
                if ($told) {
                    throw new \RuntimeException('The database ended a sign-up after MemberVerified was dispatched: nothing of it was stored, and signing in again makes it anew.');
                }
                $write();
                if ($then !== null) {
                    $told = true;
                    try {
                        $this->events->dispatch($then);
                    } catch (\Throwable $e) {
                        // Not as it was thrown: a refusal of the listener's own writes is none of the ones below.
                        throw new \RuntimeException('No account was made: a listener of MemberVerified failed.', previous: $e);
                    }
                }
            });
        } catch (EmailChangeRefusedException) {
            return ExternalEntryOutcome::NotLetIn; // an account that signs in there too has the address
        } catch (ConstraintViolationException|StaleAggregateException) {
            return ExternalEntryOutcome::TryAgain;
        }

        return null;
    }

    /** Part of a transaction. What an earlier end of everything left behind gives way. */
    private function store(ExternalIdentity $identity, PlatformUser $user, \DateTimeImmutable $now): void
    {
        $hash = self::hash($identity);
        // First, before anything is read: its locking read holds the account until the transaction ends, so what is
        // read next is how it stays. A password set, or the account switched off, while this was under way ends this too.
        $recorded = $this->journal->recordWhileTheAccountExists($user->getId(), $user->getTenantId(), SecurityEventKind::ExternalSignInConnected, '', $now, [
            'provider' => $identity->provider, 'name' => $identity->name, 'address' => $identity->email,
        ]);
        // And so is the place of this provider's account: of two at once, the second waits here, or is run again.
        $this->rows('identity_hash = :it', $hash, held: true);
        $stored = $this->users->findById($user->getId());
        if (!$recorded || $stored?->getCredentialVersion() !== $user->getCredentialVersion() || !$stored->getStatus()->canAuthenticate()) {
            throw new StaleAggregateException('The account was changed while a provider\'s account was being connected to it.');
        }
        if (!self::stands(['connected_at' => self::at($now)], $stored)) {
            throw new StaleAggregateException('Everything connected to the account has ended this very second.');
        }
        foreach ($this->rows('identity_hash = :it', $hash) as $row) {
            $of = $this->users->findById($row['user_id']);
            $stands = $of !== null && self::stands($row, $of);
            if ($stands && SiteAccess::meet($of, $user)) {
                throw new StaleAggregateException('The provider\'s account was connected to another one that signs in here, meanwhile.');
            }
            if (!$stands && $row['tenant_id'] === $user->getTenantId()) {
                $this->orm->getQueryAdapter()->execute('DELETE FROM ' . self::TABLE . ' WHERE id = :id', ['id' => $row['id']]);
            }
        }
        $this->orm->getQueryAdapter()->execute(
            'INSERT INTO ' . self::TABLE . ' (id, identity_hash, user_id, tenant_id, provider, issuer, name, address, connected_at, last_used_at)'
            . ' VALUES (:id, :hash, :user_id, :tenant_id, :provider, :issuer, :name, :address, :at, :used)',
            [
                'id' => bin2hex(random_bytes(16)),
                'hash' => $hash,
                'user_id' => $user->getId(),
                'tenant_id' => $user->getTenantId(),
                'provider' => $identity->provider,
                'issuer' => $identity->issuer,
                'name' => $identity->name,
                'address' => $identity->email,
                'at' => self::at($now),
                'used' => self::at($now),
            ],
        );
    }

    /** They hear of it once it is stored for good; it stands whatever comes of the mail. */
    private function tell(PlatformUser $user, ExternalIdentity $identity): void
    {
        if (!isset($this->mailer)) {
            return;
        }
        try {
            $this->mailer->sendConnected($user, ($this->providers->configured()[$identity->provider] ?? null)?->name() ?? $identity->provider, $identity);
        } catch (\Throwable $e) {
            FallbackErrorLogger::log('A sign-in through a provider was connected to an account, and its owner could not be told by mail', [
                'user' => $user->getId(),
                'error' => $e->getMessage(),
            ]);
        }
    }

    /** @return list<PlatformUser> the accounts, of any site and state, that this provider's account signs in to */
    private function accountsOf(ExternalIdentity $identity): array
    {
        $accounts = [];
        foreach ($this->rows('identity_hash = :it', self::hash($identity)) as $row) {
            $user = $this->users->findById($row['user_id']);
            if ($user !== null && self::stands($row, $user)) {
                $accounts[] = $user;
            }
        }

        return $accounts;
    }

    /**
     * Of several that answer, those that can sign in at all, as {@see UserAuthenticator::attemptAt()} has it.
     *
     * @param array<PlatformUser> $accounts
     * @return list<PlatformUser>
     */
    private static function ableIfMore(array $accounts): array
    {
        return array_values(count($accounts) > 1
            ? array_filter($accounts, static fn (PlatformUser $user): bool => $user->getStatus()->canAuthenticate())
            : $accounts);
    }

    /**
     * Newer than the last end of everything: one of the very same second may have come before it, and is asked for again.
     *
     * @param array<string, string> $row
     */
    private static function stands(array $row, PlatformUser $user): bool
    {
        $from = $user->getTokensCountFrom();

        return $from === null || (self::time($row['connected_at']) ?? new \DateTimeImmutable('@0')) > $from;
    }

    /** What a SELECT ends with that keeps others from its rows until the transaction ends. SQLite writes one at a time as it is. */
    private static function held(TransactionAwareAdapter $db): string
    {
        return $db->supports(ServerCapability::LockingReads) ? ' FOR UPDATE' : '';
    }

    /** @return list<array<string, string>> */
    private function rows(string $where, string $it, bool $held = false): array
    {
        $db = $this->orm->getQueryAdapter();
        $rows = $db->execute(
            'SELECT id, user_id, tenant_id, provider, issuer, name, address, connected_at, last_used_at FROM ' . self::TABLE
            . " WHERE {$where} ORDER BY connected_at, id" . ($held ? self::held($db) : ''),
            ['it' => $it],
        )->fetchAll();

        return array_values(array_map(static fn (array $row): array => array_map(static fn (mixed $value): string => is_scalar($value) ? (string) $value : '', $row), $rows));
    }

    /** Exact: no collation decides what is the same person. The server too, since each counts its people from 1. */
    private static function hash(ExternalIdentity $identity): string
    {
        return hash('sha256', $identity->issuer . "\n" . $identity->subject);
    }

    private static function at(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format(self::DATETIME);
    }

    private static function time(string $stored): ?\DateTimeImmutable
    {
        return \DateTimeImmutable::createFromFormat('!' . self::DATETIME, substr($stored, 0, 19), new \DateTimeZone('UTC')) ?: null;
    }
}
