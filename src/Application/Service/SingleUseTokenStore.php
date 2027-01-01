<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Application\Service;

use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Orm\Adapter\SqlIdentifier;
use Semitexa\Orm\OrmManager;

/**
 * Single-use links kept as the SHA-256 of their token, one table per kind of
 * link ({@see PasswordResetTokenStore}, {@see EmailVerificationTokenStore}):
 * a password change revokes reset links and must not revoke a sign-up's.
 *
 * The token is 32 random bytes the caller hands out once; the table keeps only
 * its SHA-256. A plain hash is enough here: the token carries 256 bits of
 * entropy, so there is nothing to brute-force that a salt or a slow hash would
 * protect, and an exact hash keeps the lookup an index probe.
 */
abstract class SingleUseTokenStore
{
    /** The table this kind of link lives in. */
    public const string TABLE = '';

    private const DATETIME = 'Y-m-d H:i:s';

    /** 32 bytes in base64url. */
    private const RANDOM_LENGTH = 43;

    #[InjectAsReadonly]
    protected OrmManager $orm;

    /**
     * @param string $boundTo what the link is to work with only ({@see isFor()}): the address it is mailed to, while
     *        the account has it, or the secret of the browser a person signed up in
     * @return string the token for the link; it exists nowhere else afterwards
     */
    public function issue(string $userId, string $tenantId, \DateTimeImmutable $now, \DateTimeImmutable $expiresAt, int $credentialVersion = 0, #[\SensitiveParameter] string $boundTo = ''): string
    {
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        if ($boundTo !== '') {
            $token .= self::mark($token, $boundTo);
        }

        $this->orm()->getQueryAdapter()->execute(sprintf(
            'INSERT INTO %s (token_hash, user_id, tenant_id, created_at, expires_at, used_at, credential_version)'
            . ' VALUES (:token_hash, :user_id, :tenant_id, :created_at, :expires_at, NULL, :credential_version)',
            SqlIdentifier::quote(static::TABLE),
        ), [
            'token_hash' => self::hash($token),
            'user_id'    => $userId,
            'tenant_id'  => $tenantId,
            'created_at' => self::at($now),
            'expires_at' => self::at($expiresAt),
            'credential_version' => $credentialVersion,
        ]);

        return $token;
    }

    /**
     * Whether a live link was issued bound to this. The token carries the mark, and the stored
     * hash covers it, so it cannot be changed. One issued without is for nothing.
     */
    public static function isFor(#[\SensitiveParameter] string $token, #[\SensitiveParameter] string $boundTo): bool
    {
        $random = substr($token, 0, self::RANDOM_LENGTH);
        $mark = substr($token, self::RANDOM_LENGTH);

        return hash_equals(self::mark($random, $boundTo), $mark);
    }

    /** Whether a token was issued bound to something, whatever that is. */
    public static function isBound(#[\SensitiveParameter] string $token): bool
    {
        return strlen($token) > self::RANDOM_LENGTH;
    }

    private static function mark(#[\SensitiveParameter] string $random, #[\SensitiveParameter] string $boundTo): string
    {
        return substr(hash('sha256', $random . "\n" . $boundTo), 0, 32);
    }

    /**
     * A mail sent to this account that carries no link (a notice), recorded
     * as a row that was never usable, so it counts towards the same limit
     * as a link ({@see countIssuedSince()}).
     */
    public function recordNotice(string $userId, string $tenantId, \DateTimeImmutable $now): void
    {
        $this->orm()->getQueryAdapter()->execute(sprintf(
            'INSERT INTO %s (token_hash, user_id, tenant_id, created_at, expires_at, used_at, credential_version)'
            . ' VALUES (:token_hash, :user_id, :tenant_id, :created_at, :expires_at, :used_at, 0)',
            SqlIdentifier::quote(static::TABLE),
        ), [
            'token_hash' => self::hash(bin2hex(random_bytes(32))),
            'user_id'    => $userId,
            'tenant_id'  => $tenantId,
            'created_at' => self::at($now),
            'expires_at' => self::at($now),
            'used_at'    => self::at($now),
        ]);
    }

    /**
     * The live link's row, without using it up: a step that can still fail
     * after it (a mistyped password) leaves the link working.
     *
     * @return array{user_id: string, tenant_id: string, credential_version: int}|null
     */
    public function peek(#[\SensitiveParameter] string $token, \DateTimeImmutable $now): ?array
    {
        if ($token === '') {
            return null;
        }
        $row = $this->orm()->getQueryAdapter()->execute(sprintf(
            'SELECT user_id, tenant_id, credential_version FROM %s WHERE token_hash = :token_hash AND used_at IS NULL AND expires_at > :now',
            SqlIdentifier::quote(static::TABLE),
        ), ['token_hash' => self::hash($token), 'now' => self::at($now)])->fetchOne();

        return $row === null ? null : self::link($row);
    }

    /** Links issued to this account at or after $since, used or not. */
    public function countIssuedSince(string $userId, \DateTimeImmutable $since): int
    {
        $row = $this->orm()->getQueryAdapter()->execute(sprintf(
            'SELECT COUNT(*) AS n FROM %s WHERE user_id = :user_id AND created_at >= :since',
            SqlIdentifier::quote(static::TABLE),
        ), [
            'user_id' => $userId,
            'since'   => self::at($since),
        ])->fetchOne();

        $count = $row['n'] ?? 0;

        return is_numeric($count) ? (int) $count : 0;
    }

    /**
     * Use the link up. One UPDATE sets used_at only where it is still NULL and
     * the link is live, so of two requests racing on one link exactly one gets
     * the row count 1: a read-then-write would let both through.
     *
     * @return array{user_id: string, tenant_id: string, credential_version: int}|null null for an
     *         unknown, expired or already used link
     */
    public function claim(#[\SensitiveParameter] string $token, \DateTimeImmutable $now): ?array
    {
        if ($token === '') {
            return null;
        }

        $adapter = $this->orm()->getQueryAdapter();
        $hash = self::hash($token);

        $claimed = $adapter->execute(sprintf(
            'UPDATE %s SET used_at = :now WHERE token_hash = :token_hash AND used_at IS NULL AND expires_at > :now_check',
            SqlIdentifier::quote(static::TABLE),
        ), [
            'now'        => self::at($now),
            'now_check'  => self::at($now),
            'token_hash' => $hash,
        ]);
        if ($claimed->rowCount !== 1) {
            return null;
        }

        $row = $adapter->execute(sprintf(
            'SELECT user_id, tenant_id, credential_version FROM %s WHERE token_hash = :token_hash',
            SqlIdentifier::quote(static::TABLE),
        ), ['token_hash' => $hash])->fetchOne();

        return $row === null ? null : self::link($row);
    }

    /**
     * Use up this account's live links made for an earlier draft: the latest
     * sign-up replaced the password they would confirm. A link of the same or
     * a newer draft, issued by a sign-up that overtook this one, stays.
     */
    public function revokeOlderThan(string $userId, int $credentialVersion, \DateTimeImmutable $now): int
    {
        return $this->orm()->getQueryAdapter()->execute(sprintf(
            'UPDATE %s SET used_at = :now WHERE user_id = :user_id AND used_at IS NULL AND credential_version < :version',
            SqlIdentifier::quote(static::TABLE),
        ), [
            'now'     => self::at($now),
            'user_id' => $userId,
            'version' => $credentialVersion,
        ])->rowCount;
    }

    /** Use up every live link of this account: the password they would reset has just changed. */
    public function revokeAll(string $userId, \DateTimeImmutable $now): int
    {
        return $this->orm()->getQueryAdapter()->execute(sprintf(
            'UPDATE %s SET used_at = :now WHERE user_id = :user_id AND used_at IS NULL',
            SqlIdentifier::quote(static::TABLE),
        ), [
            'now'     => self::at($now),
            'user_id' => $userId,
        ])->rowCount;
    }

    /**
     * Delete links that can no longer be used and no longer count towards the
     * request limit: expired before $before.
     */
    public function purgeExpiredBefore(\DateTimeImmutable $before): int
    {
        return $this->orm()->getQueryAdapter()->execute(sprintf(
            'DELETE FROM %s WHERE expires_at < :before',
            SqlIdentifier::quote(static::TABLE),
        ), ['before' => self::at($before)])->rowCount;
    }

    /** Stored and compared in UTC: the same instant in another offset is the same time. */
    private static function at(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format(self::DATETIME);
    }

    /**
     * @param array<string, mixed> $row
     * @return array{user_id: string, tenant_id: string, credential_version: int}
     */
    private static function link(array $row): array
    {
        $version = $row['credential_version'] ?? 0;

        return [
            'user_id' => is_scalar($row['user_id'] ?? null) ? (string) $row['user_id'] : '',
            'tenant_id' => is_scalar($row['tenant_id'] ?? null) ? (string) $row['tenant_id'] : '',
            'credential_version' => is_numeric($version) ? (int) $version : 0,
        ];
    }

    private static function hash(#[\SensitiveParameter] string $token): string
    {
        return hash('sha256', $token);
    }

    private function orm(): OrmManager
    {
        return $this->orm ?? throw new \RuntimeException('OrmManager not injected into ' . static::class . '.');
    }
}
