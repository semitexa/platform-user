<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Application\Service;

use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Log\FallbackErrorLogger;
use Semitexa\Orm\Adapter\ServerCapability;
use Semitexa\Orm\Application\Service\Uuid7;
use Semitexa\Orm\Exception\ConstraintViolationException;
use Semitexa\Orm\OrmManager;
use Semitexa\Platform\User\Domain\Enum\SecurityEventKind;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Semitexa\Platform\User\Domain\Model\SecurityEvent;

/**
 * An account's security journal (platform_user_security_event): what
 * happened to its sign-ins and its password, for the account to read when
 * something looks wrong.
 *
 * Append-only: record() inserts and nothing updates a row; each write also
 * drops that account's entries older than DEFAULT_RETAIN_DAYS, so the table
 * does not grow with every sign-in for ever. A journal that
 * cannot be written never stops what it records (a sign-in, a lockout): the
 * entry is lost and the log says so. The account reads only its own; whoever
 * acted (an administrator who disabled it) is not named, except where someone
 * could have taken the account over: a changed email and a sign-in as the user
 * say by whose account id, a changed email the address before and after, and an
 * agent let in the name of the owner who did it.
 */
#[AsService]
class SecurityJournal
{
    public const string TABLE = 'platform_user_security_event';

    /** The accounts table, read by a write that holds only while its account exists. */
    private const string ACCOUNTS = 'platform_user';

    /** How long an entry is kept, unless the site keeps it longer or shorter. */
    public const int DEFAULT_RETAIN_DAYS = 365;

    private const DATETIME = 'Y-m-d H:i:s';
    private const DETAIL_MAX = 1024;
    private const NAME_MAX = 100;

    #[InjectAsReadonly]
    protected OrmManager $orm;

    /**
     * @param array<string, scalar|null> $detail small facts (a reason, a count); never a secret or a token, and an address only of a changed email
     * @param string|null $once what makes this event one event (a lockout's end): the same account, kind and
     *                          key are written once, however many requests report it at the same moment
     * @return bool whether the entry was written (false for an event already recorded)
     */
    public function record(string $userId, string $tenantId, SecurityEventKind $kind, string $client, \DateTimeImmutable $now, array $detail = [], ?string $once = null): bool
    {
        return $this->write($userId, $tenantId, $kind, $client, $now, $detail, $once, false);
    }

    /**
     * As record(), but only while the account is there on $tenantId, checked in the insert
     * itself: a deletion holding the account row makes the write wait for it and then find
     * nothing, so a report racing a deletion writes back none of the journal it erases
     * (review, platform-user#24).
     *
     * @param array<string, scalar|null> $detail
     * @return bool whether the entry was written (false for one already recorded, or an account that is gone)
     */
    public function recordWhileTheAccountExists(string $userId, string $tenantId, SecurityEventKind $kind, string $client, \DateTimeImmutable $now, array $detail = [], ?string $once = null): bool
    {
        return $this->write($userId, $tenantId, $kind, $client, $now, $detail, $once, true);
    }

    /** @param array<string, scalar|null> $detail */
    private function write(string $userId, string $tenantId, SecurityEventKind $kind, string $client, \DateTimeImmutable $now, array $detail, ?string $once, bool $whileTheAccountExists): bool
    {
        // platform_user.id is BINARY(16): the account is looked up by its bytes, the journal
        // keeps the text (review, platform-user#24). An id that is no UUID names no account.
        if ($whileTheAccountExists && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $userId) !== 1) {
            return false;
        }
        $written = $this->insert($userId, $tenantId, $kind, $client, $now, $detail, $once, $whileTheAccountExists);
        try {
            $this->orm->getQueryAdapter()->execute(
                'DELETE FROM ' . self::TABLE . ' WHERE user_id = :user_id AND at < :before',
                ['user_id' => $userId, 'before' => self::at($now->modify('-' . self::DEFAULT_RETAIN_DAYS . ' days'))],
            );
        } catch (\Throwable $e) {
            FallbackErrorLogger::log('Old security journal entries could not be removed', ['user' => $userId, 'error' => $e->getMessage()]);
        }

        return $written;
    }

    /**
     * How the journal of one account names another. Null for one with no name, and for one whose name has an address in
     * it, theirs now or before: that is not the reader's to know.
     */
    public static function nameOf(PlatformUser $account): ?string
    {
        $name = trim($account->getDisplayName());

        return $name === '' || str_contains($name, '@') ? null : mb_substr($name, 0, self::NAME_MAX);
    }

    /**
     * Whether an event keeps $detail: one too long is stored with none of it.
     *
     * @param array<string, scalar|null> $detail
     */
    public static function fits(array $detail): bool
    {
        return strlen(self::encoded($detail)) <= self::DETAIL_MAX;
    }

    /** @param array<string, scalar|null> $detail */
    private static function encoded(array $detail): string
    {
        return json_encode($detail, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /** @param array<string, scalar|null> $detail */
    private function insert(string $userId, string $tenantId, SecurityEventKind $kind, string $client, \DateTimeImmutable $now, array $detail, ?string $once, bool $whileTheAccountExists = false): bool
    {
        try {
            $json = self::fits($detail) ? self::encoded($detail) : '{}';
            $adapter = $this->orm->getQueryAdapter();
            $result = $adapter->execute(
                'INSERT INTO ' . self::TABLE . ' (id, user_id, tenant_id, kind, at, client, detail)'
                . ($whileTheAccountExists
                    ? ' SELECT :id, :user_id, :tenant_id, :kind, :at, :client, :detail FROM ' . self::ACCOUNTS . ' WHERE id = :account AND tenant_id = :account_site'
                        // A locking read: it waits for a deletion holding the account row and then
                        // reads the latest commit, at any isolation level. A plain INSERT ... SELECT
                        // under READ COMMITTED reads the last committed row without waiting, and
                        // wrote back a journal the deletion was erasing (review, platform-user#24).
                        // LOCK IN SHARE MODE, not FOR SHARE: MySQL 8 takes both, MariaDB only this.
                        . ($adapter->supports(ServerCapability::LockingReads) ? ' LOCK IN SHARE MODE' : '')
                    : ' VALUES (:id, :user_id, :tenant_id, :kind, :at, :client, :detail)'),
                [
                    // A key of its own for an event that is one however often it is reported.
                    'id' => $once === null ? bin2hex(random_bytes(16)) : substr(hash('sha256', $userId . "\0" . $kind->value . "\0" . $once), 0, 32),
                    'user_id' => $userId,
                    'tenant_id' => $tenantId,
                    'kind' => $kind->value,
                    'at' => self::at($now),
                    'client' => mb_substr($client, 0, 64),
                    'detail' => $json,
                ] + ($whileTheAccountExists ? ['account' => Uuid7::toBytes($userId), 'account_site' => $tenantId] : []),
            );

            return !$whileTheAccountExists || $result->rowCount > 0;
        } catch (ConstraintViolationException $e) {
            if ($once !== null) {
                return false; // recorded already, by another request reporting the same event
            }
            FallbackErrorLogger::log('A security journal entry could not be written', [
                'user' => $userId,
                'kind' => $kind->value,
                'error' => $e->getMessage(),
            ]);

            return false;
        } catch (\Throwable $e) {
            FallbackErrorLogger::log('A security journal entry could not be written', [
                'user' => $userId,
                'kind' => $kind->value,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * The account's own entries, the newest first.
     *
     * @return list<SecurityEvent>
     */
    public function of(string $userId, int $limit = 50): array
    {
        $rows = $this->orm->getQueryAdapter()->execute(
            'SELECT kind, at, client, detail FROM ' . self::TABLE
            . ' WHERE user_id = :user_id ORDER BY at DESC, id DESC LIMIT ' . max(1, min(500, $limit)),
            ['user_id' => $userId],
        )->fetchAll();

        $events = [];
        foreach ($rows as $row) {
            $kind = SecurityEventKind::tryFrom(is_string($row['kind'] ?? null) ? $row['kind'] : '');
            $at = is_string($row['at'] ?? null)
                ? \DateTimeImmutable::createFromFormat(self::DATETIME, substr($row['at'], 0, 19), new \DateTimeZone('UTC'))
                : false;
            if ($kind === null || $at === false) {
                continue;
            }
            $decoded = json_decode(is_string($row['detail'] ?? null) ? $row['detail'] : '', true);
            $detail = [];
            foreach (is_array($decoded) ? $decoded : [] as $key => $value) {
                if (is_string($key) && (is_scalar($value) || $value === null)) {
                    $detail[$key] = $value;
                }
            }
            $events[] = new SecurityEvent(
                kind: $kind,
                at: $at,
                client: is_string($row['client'] ?? null) ? $row['client'] : '',
                detail: $detail,
            );
        }

        return $events;
    }

    /** Forget entries older than $before (retention). */
    /** Forget the journal of an account that is gone (UserDeletedSecurityListener). */
    public function forget(string $userId): int
    {
        return $this->orm->getQueryAdapter()->execute(
            'DELETE FROM ' . self::TABLE . ' WHERE user_id = :user_id',
            ['user_id' => $userId],
        )->rowCount;
    }

    public function purgeBefore(\DateTimeImmutable $before): int
    {
        return $this->orm->getQueryAdapter()->execute(
            'DELETE FROM ' . self::TABLE . ' WHERE at < :before',
            ['before' => self::at($before)],
        )->rowCount;
    }

    private static function at(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format(self::DATETIME);
    }
}
