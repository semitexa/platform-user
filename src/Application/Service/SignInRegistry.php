<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Application\Service;

use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Orm\OrmManager;
use Semitexa\Platform\User\Domain\Enum\SecurityEventKind;
use Semitexa\Platform\User\Domain\Enum\SignInState;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Semitexa\Platform\User\Domain\Model\SignIn;

/**
 * The sessions an account is signed in with, so it can see them and end
 * them (platform_user_sign_in, {@see \Semitexa\Platform\User\Application\Db\MySQL\Model\SignInResourceModel}).
 *
 * A sign-in gets a random handle the session keeps; the table keeps its
 * SHA-256. Every request checks the handle: an ended row, a row of another
 * account, a row older than the session lifetime, or one from before a new
 * password or a disable (the credential version) is no session. The check
 * fails closed: when the table cannot be read the answer is Unavailable,
 * which refuses the request and keeps the session.
 */
#[AsService]
class SignInRegistry
{
    public const string TABLE = 'platform_user_sign_in';

    /** last_seen_at is written at most this often per session: a read is not a write. */
    public const int TOUCH_EVERY_SECONDS = 300;

    public const string ENDED_SIGNED_OUT = 'signed_out';
    public const string ENDED_BY_ACCOUNT = 'ended_by_account';
    public const string ENDED_PASSWORD = 'password_changed';
    public const string ENDED_DISABLED = 'disabled';

    /** Sessions ended or unseen this long ago are forgotten, at the account's next sign-in. */
    public const int RETAIN_DAYS = 30;

    private const DATETIME = 'Y-m-d H:i:s';

    #[InjectAsReadonly]
    protected OrmManager $orm;

    /** Unset where the registry is built by hand (tests): sign-ins are not journaled then. */
    #[InjectAsReadonly]
    protected SecurityJournal $journal;

    /**
     * Also forgets this account's sessions ended, or unseen, longer ago than
     * the retention or the session lifetime, whichever is longer.
     *
     * @return string the handle for the session to keep; it exists nowhere else
     */
    public function open(PlatformUser $user, string $client, int $lifetimeSeconds, \DateTimeImmutable $now): string
    {
        $handle = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $adapter = $this->orm->getQueryAdapter();
        $cut = self::at($now->modify('-' . max(self::RETAIN_DAYS * 86400, $lifetimeSeconds) . ' seconds'));
        $adapter->execute(
            'DELETE FROM ' . self::TABLE . ' WHERE user_id = :user_id AND (ended_at < :cut OR (ended_at IS NULL AND last_seen_at < :cut_seen))',
            ['user_id' => $user->getId(), 'cut' => $cut, 'cut_seen' => $cut],
        );

        $adapter->execute(
            'INSERT INTO ' . self::TABLE
            . ' (handle_hash, id, user_id, tenant_id, credential_version, started_at, last_seen_at, client, ended_at, ended_reason)'
            . ' VALUES (:handle_hash, :id, :user_id, :tenant_id, :credential_version, :now, :now_seen, :client, NULL, NULL)',
            [
                'handle_hash' => self::hash($handle),
                'id' => bin2hex(random_bytes(16)),
                'user_id' => $user->getId(),
                'tenant_id' => $user->getTenantId(),
                'credential_version' => $user->getCredentialVersion(),
                'now' => self::at($now),
                'now_seen' => self::at($now),
                'client' => mb_substr($client, 0, 64),
            ],
        );
        if (isset($this->journal)) {
            $this->journal->record($user->getId(), $user->getTenantId(), SecurityEventKind::SignedIn, $client, $now);
        }

        return $handle;
    }

    /**
     * Whether this handle is a live session of this account: not ended, seen
     * within $lifetimeSeconds, signed in under the account's current
     * password. A live one is marked seen (at most every few minutes).
     */
    public function check(#[\SensitiveParameter] string $handle, PlatformUser $user, int $lifetimeSeconds, \DateTimeImmutable $now): SignInState
    {
        if ($handle === '') {
            return SignInState::None;
        }
        $now = self::second($now);
        try {
            $adapter = $this->orm->getQueryAdapter();
            $hash = self::hash($handle);
            $row = $adapter->execute(
                'SELECT user_id, credential_version, last_seen_at FROM ' . self::TABLE
                . ' WHERE handle_hash = :handle_hash AND ended_at IS NULL',
                ['handle_hash' => $hash],
            )->fetchOne();
        } catch (\Throwable) {
            return SignInState::Unavailable;
        }
        if ($row === null || ($row['user_id'] ?? null) !== $user->getId()) {
            return SignInState::None;
        }
        $version = $row['credential_version'] ?? null;
        if (!is_numeric($version) || (int) $version !== $user->getCredentialVersion()) {
            return SignInState::None;
        }
        $seen = self::time($row['last_seen_at'] ?? null);
        if ($seen === null || $seen < $now->modify('-' . $lifetimeSeconds . ' seconds')) {
            return SignInState::None;
        }
        // Touched well within the lifetime, however short it is.
        $every = max(1, min(self::TOUCH_EVERY_SECONDS, intdiv($lifetimeSeconds, 2)));
        $stale = $now->modify('-' . $every . ' seconds');
        if ($seen <= $stale) {
            try {
                // Only while still live and stale: two requests at once write once.
                $adapter->execute(
                    'UPDATE ' . self::TABLE . ' SET last_seen_at = :now'
                    . ' WHERE handle_hash = :handle_hash AND ended_at IS NULL AND last_seen_at <= :stale',
                    ['now' => self::at($now), 'handle_hash' => $hash, 'stale' => self::at($stale)],
                );
            } catch (\Throwable) {
                // The session was proven live; a missed touch only shortens its idle window.
            }
        }

        return SignInState::Live;
    }

    /**
     * The account's live sessions, the newest seen first: the ones check()
     * would let in (not ended, seen within the lifetime, under the current
     * password). $currentHandle marks the one the list is shown in.
     *
     * @return list<SignIn>
     */
    public function list(PlatformUser $user, #[\SensitiveParameter] string $currentHandle, int $lifetimeSeconds, \DateTimeImmutable $now): array
    {
        $now = self::second($now);
        $rows = $this->orm->getQueryAdapter()->execute(
            'SELECT handle_hash, id, started_at, last_seen_at, client FROM ' . self::TABLE
            . ' WHERE user_id = :user_id AND ended_at IS NULL AND credential_version = :version AND last_seen_at >= :live'
            . ' ORDER BY last_seen_at DESC, started_at DESC',
            [
                'user_id' => $user->getId(),
                'version' => $user->getCredentialVersion(),
                'live' => self::at($now->modify('-' . $lifetimeSeconds . ' seconds')),
            ],
        )->fetchAll();

        $current = $currentHandle === '' ? '' : self::hash($currentHandle);
        $list = [];
        foreach ($rows as $row) {
            $started = self::time($row['started_at'] ?? null);
            $seen = self::time($row['last_seen_at'] ?? null);
            if ($started === null || $seen === null) {
                continue;
            }
            $list[] = new SignIn(
                id: self::text($row['id'] ?? null),
                startedAt: $started,
                lastSeenAt: $seen,
                client: self::text($row['client'] ?? null),
                current: $current !== '' && hash_equals($current, self::text($row['handle_hash'] ?? null)),
            );
        }

        return $list;
    }

    /** End one session of the account, by the id its list shows. */
    public function end(string $userId, string $id, string $reason, \DateTimeImmutable $now): bool
    {
        return $this->orm->getQueryAdapter()->execute(
            'UPDATE ' . self::TABLE . ' SET ended_at = :now, ended_reason = :reason'
            . ' WHERE user_id = :user_id AND id = :id AND ended_at IS NULL',
            ['now' => self::at($now), 'reason' => $reason, 'user_id' => $userId, 'id' => $id],
        )->rowCount === 1;
    }

    /** End the session this handle is (signing out). */
    public function endThis(#[\SensitiveParameter] string $handle, string $reason, \DateTimeImmutable $now): bool
    {
        if ($handle === '') {
            return false;
        }

        return $this->orm->getQueryAdapter()->execute(
            'UPDATE ' . self::TABLE . ' SET ended_at = :now, ended_reason = :reason'
            . ' WHERE handle_hash = :handle_hash AND ended_at IS NULL',
            ['now' => self::at($now), 'reason' => $reason, 'handle_hash' => self::hash($handle)],
        )->rowCount === 1;
    }

    /** End every session of the account but the one this handle is. */
    public function endOthers(string $userId, #[\SensitiveParameter] string $keepHandle, string $reason, \DateTimeImmutable $now): int
    {
        return $this->orm->getQueryAdapter()->execute(
            'UPDATE ' . self::TABLE . ' SET ended_at = :now, ended_reason = :reason'
            . ' WHERE user_id = :user_id AND ended_at IS NULL AND handle_hash <> :keep',
            ['now' => self::at($now), 'reason' => $reason, 'user_id' => $userId, 'keep' => self::hash($keepHandle)],
        )->rowCount;
    }

    /**
     * End every session of the account (disabled, or a password reset by link).
     *
     * $signedInUnder bounds it to the sessions of that credential version and
     * older: a reset ends what it superseded, not a sign-in made with the new
     * password between its write and this sweep.
     */
    public function endAll(string $userId, string $reason, \DateTimeImmutable $now, ?int $signedInUnder = null): int
    {
        $sql = 'UPDATE ' . self::TABLE . ' SET ended_at = :now, ended_reason = :reason'
            . ' WHERE user_id = :user_id AND ended_at IS NULL';
        $params = ['now' => self::at($now), 'reason' => $reason, 'user_id' => $userId];
        if ($signedInUnder !== null) {
            $sql .= ' AND credential_version <= :version';
            $params['version'] = $signedInUnder;
        }

        return $this->orm->getQueryAdapter()->execute($sql, $params)->rowCount;
    }

    /**
     * A password set by the account itself: every other session ends, and the
     * one that set it takes the new credential version and stays signed in.
     *
     * Run it inside the caller's transaction, together with the write that
     * raised the version (TransactionManager::run; the query adapter joins
     * it): otherwise a request of this very session between the two is
     * refused. $user is the account as saved, $previousVersion the version
     * the session was signed in under; a row of any other version (a session
     * already left behind) is not taken along.
     *
     * @return bool whether this session was kept
     */
    public function keepOnly(#[\SensitiveParameter] string $handle, PlatformUser $user, int $previousVersion, string $reason, \DateTimeImmutable $now): bool
    {
        $this->endOthers($user->getId(), $handle, $reason, $now);
        if ($handle === '') {
            return false;
        }

        return $this->orm->getQueryAdapter()->execute(
            'UPDATE ' . self::TABLE . ' SET credential_version = :version'
            . ' WHERE handle_hash = :handle_hash AND user_id = :user_id AND ended_at IS NULL AND credential_version = :previous',
            [
                'version' => $user->getCredentialVersion(),
                'handle_hash' => self::hash($handle),
                'user_id' => $user->getId(),
                'previous' => $previousVersion,
            ],
        )->rowCount === 1;
    }

    /** Forget every sign-in of an account that is gone (UserDeletedSecurityListener). */
    public function forget(string $userId): int
    {
        return $this->orm->getQueryAdapter()->execute(
            'DELETE FROM ' . self::TABLE . ' WHERE user_id = :user_id',
            ['user_id' => $userId],
        )->rowCount;
    }

    /** Forget sessions ended, or last seen, before $before. */
    public function purgeBefore(\DateTimeImmutable $before): int
    {
        return $this->orm->getQueryAdapter()->execute(
            'DELETE FROM ' . self::TABLE . ' WHERE ended_at < :before OR (ended_at IS NULL AND last_seen_at < :before_seen)',
            ['before' => self::at($before), 'before_seen' => self::at($before)],
        )->rowCount;
    }

    private static function hash(string $handle): string
    {
        return hash('sha256', $handle);
    }

    /** The table keeps whole seconds; every comparison drops the fraction first. */
    private static function second(\DateTimeImmutable $time): \DateTimeImmutable
    {
        return $time->setTime((int) $time->format('H'), (int) $time->format('i'), (int) $time->format('s'));
    }

    /** Stored and compared in UTC. */
    private static function at(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format(self::DATETIME);
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    private static function time(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        $time = \DateTimeImmutable::createFromFormat(self::DATETIME, substr($value, 0, 19), new \DateTimeZone('UTC'));

        return $time === false ? null : $time;
    }
}
