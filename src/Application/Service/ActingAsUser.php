<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Application\Service;

use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Orm\Application\Service\Uuid7;
use Semitexa\Orm\OrmManager;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;
use Semitexa\Platform\User\Domain\Enum\SecurityEventKind;
use Semitexa\Platform\User\Domain\Exception\ActRefusedException;
use Semitexa\Platform\User\Domain\Model\ActCheck;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Semitexa\Platform\User\Domain\Model\UserAct;

/**
 * An owner acting as a user: for a set time, for a stated reason, on the user's own site.
 *
 * start() answers a one-time token for a link to that site, whose host has a cookie of its own;
 * accept() turns it into the handle the session there keeps. Every request then asks check(),
 * which reads the act and both accounts: an ended or outlived act, an owner who is no longer
 * one, set a new password or ended the session they started from, and a user disabled or moved
 * since are no act. It fails closed: a store that cannot be read is Unavailable, never Live.
 *
 * The caller refuses, while acting, what belongs to the account alone: its password, its
 * sessions, its tokens. The owner's own session is never touched, so ending the act is all it
 * takes to be back in it.
 */
#[AsService]
class ActingAsUser
{
    public const string TABLE = 'platform_user_act';
    public const string EVENTS = 'platform_user_act_event';

    public const int DEFAULT_MINUTES = 60;
    public const int MAX_MINUTES = 480;
    public const int REASON_MAX = 500;

    /** The link is followed at once by the browser that asked for it. */
    public const int LINK_SECONDS = 60;

    /** The audit is kept as long as an account's security journal. */
    public const int RETAIN_DAYS = SecurityJournal::DEFAULT_RETAIN_DAYS;

    public const string ENDED_BY_ACTOR = 'ended_by_actor';

    private const string DATETIME = 'Y-m-d H:i:s';
    private const string COLUMNS = 'id, actor_id, target_id, tenant_id, reason, started_at, ends_at, ended_at, ended_reason, actor_credential_version';

    #[InjectAsReadonly]
    protected OrmManager $orm;

    #[InjectAsReadonly]
    protected PlatformUserRepositoryInterface $users;

    #[InjectAsReadonly]
    protected SecurityJournal $journal;

    /**
     * Why $actor may not act as $target, or null when they may. Only an owner acts, and only as
     * an active user of a site: another owner's account is never borrowed.
     */
    public static function refusal(PlatformUser $actor, PlatformUser $target): ?string
    {
        return match (true) {
            !$actor->isOwner() || !$actor->getStatus()->canAuthenticate() => 'Only an owner signs in as a user.',
            $target->isOwner() => 'Nobody signs in as an owner.',
            !$target->getStatus()->canAuthenticate() => 'This user cannot sign in: the account is not active.',
            $target->getTenantId() === '' => 'This user belongs to no site.',
            default => null,
        };
    }

    /**
     * @param string $actorHandle the handle of the owner's own live session (SignInRegistry)
     * @return array{act: UserAct, token: string} the token goes into the link once and exists nowhere else
     * @throws ActRefusedException
     */
    public function start(PlatformUser $actor, #[\SensitiveParameter] string $actorHandle, PlatformUser $target, string $reason, int $minutes, string $client, \DateTimeImmutable $now): array
    {
        $reason = trim($reason);
        $refusal = self::refusal($actor, $target) ?? match (true) {
            $actorHandle === '' => 'Sign in again first.',
            $reason === '' => 'Say why you sign in as this user.',
            mb_strlen($reason) > self::REASON_MAX => 'The reason is longer than ' . self::REASON_MAX . ' characters.',
            $minutes < 1 || $minutes > self::MAX_MINUTES => 'Choose a time between 1 and ' . self::MAX_MINUTES . ' minutes.',
            default => null,
        };
        if ($refusal !== null) {
            throw new ActRefusedException($refusal);
        }

        $now = self::second($now);
        $token = self::secret();
        $act = new UserAct(
            id: bin2hex(random_bytes(16)),
            actorId: $actor->getId(),
            targetId: $target->getId(),
            tenantId: $target->getTenantId(),
            reason: $reason,
            startedAt: $now,
            endsAt: $now->modify('+' . $minutes . ' minutes'),
        );
        $this->forgetOld($now);
        $this->orm->getQueryAdapter()->execute(
            'INSERT INTO ' . self::TABLE
            . ' (id, secret_hash, actor_id, actor_sign_in, actor_credential_version, target_id, tenant_id, reason, started_at, ends_at, accepted_at, ended_at, ended_reason)'
            . ' VALUES (:id, :secret_hash, :actor_id, :actor_sign_in, :actor_version, :target_id, :tenant_id, :reason, :started_at, :ends_at, NULL, NULL, NULL)',
            [
                'id' => $act->id,
                'secret_hash' => self::hash($token),
                'actor_id' => $act->actorId,
                'actor_sign_in' => self::hash($actorHandle),
                'actor_version' => $actor->getCredentialVersion(),
                'target_id' => $act->targetId,
                'tenant_id' => $act->tenantId,
                'reason' => $act->reason,
                'started_at' => self::at($act->startedAt),
                'ends_at' => self::at($act->endsAt),
            ],
        );
        $this->journal->record($act->actorId, $actor->getTenantId(), SecurityEventKind::ActedAsUser, $client, $now, ['act' => $act->id, 'user' => $act->targetId, 'site' => $act->tenantId]);
        // The user reads that it happened and until when; who it was is not named to them.
        $this->journal->record($act->targetId, $act->tenantId, SecurityEventKind::OwnerSignedInAs, '', $now, ['act' => $act->id, 'minutes' => $minutes]);

        return ['act' => $act, 'token' => $token];
    }

    /**
     * Follow the link, once, on the site it was made for.
     *
     * @return string|null the handle for the session there to keep; null for a link that is
     *                     unknown, used, late, ended or another site's
     */
    public function accept(#[\SensitiveParameter] string $token, string $tenantId, \DateTimeImmutable $now): ?string
    {
        if ($token === '' || $tenantId === '') {
            return null;
        }
        $now = self::second($now);
        $handle = self::secret();
        // One UPDATE: of two requests with one link, one is let in. The site is compared here
        // as well as in SQL, whose collation takes `Clinic` for `clinic`.
        $row = $this->row('secret_hash = :key AND accepted_at IS NULL', self::hash($token));
        if ($row === null || ($row['tenant_id'] ?? null) !== $tenantId) {
            return null;
        }
        $taken = $this->orm->getQueryAdapter()->execute(
            'UPDATE ' . self::TABLE . ' SET secret_hash = :handle_hash, accepted_at = :now'
            . ' WHERE secret_hash = :token_hash AND accepted_at IS NULL AND ended_at IS NULL AND started_at > :oldest',
            [
                'handle_hash' => self::hash($handle),
                'now' => self::at($now),
                'token_hash' => self::hash($token),
                'oldest' => self::at($now->modify('-' . self::LINK_SECONDS . ' seconds')),
            ],
        )->rowCount;

        return $taken === 1 ? $handle : null;
    }

    /** The act this session's handle is, when it is live. */
    public function check(#[\SensitiveParameter] string $handle, \DateTimeImmutable $now): ActCheck
    {
        return $handle === '' ? ActCheck::none() : $this->live('secret_hash = :key AND accepted_at IS NOT NULL', self::hash($handle), $now);
    }

    /** The act of this id, when it is live: what a token issued under it asks at each use. */
    public function checkId(string $actId, \DateTimeImmutable $now): ActCheck
    {
        return $actId === '' ? ActCheck::none() : $this->live('id = :key AND accepted_at IS NOT NULL', $actId, $now);
    }

    private function live(string $where, string $key, \DateTimeImmutable $now): ActCheck
    {
        try {
            $row = $this->row(
                $where . ' AND ended_at IS NULL AND EXISTS (SELECT 1 FROM ' . SignInRegistry::TABLE . ' s'
                . ' WHERE s.handle_hash = ' . self::TABLE . '.actor_sign_in AND s.user_id = ' . self::TABLE . '.actor_id AND s.ended_at IS NULL)',
                $key,
            );
            $act = $row === null ? null : self::act($row);
            if ($row === null || $act === null || $act->isOver($now)) {
                return ActCheck::none();
            }
            $actor = $this->users->findById($act->actorId);
            $target = $this->users->findById($act->targetId);
        } catch (\Throwable) {
            return ActCheck::unavailable();
        }
        $version = $row['actor_credential_version'] ?? null;
        if ($actor === null || $target === null
            || self::refusal($actor, $target) !== null
            || $target->getTenantId() !== $act->tenantId
            || !is_numeric($version) || (int) $version !== $actor->getCredentialVersion()) {
            return ActCheck::none();
        }

        return ActCheck::live($act, $actor, $target);
    }

    /** End the act; its session and its tokens are nothing from the next request on. */
    public function end(string $actId, string $reason, \DateTimeImmutable $now): bool
    {
        return $this->orm->getQueryAdapter()->execute(
            'UPDATE ' . self::TABLE . ' SET ended_at = :now, ended_reason = :reason WHERE id = :id AND ended_at IS NULL AND ends_at > :now_check',
            ['now' => self::at($now), 'now_check' => self::at($now), 'reason' => $reason, 'id' => $actId],
        )->rowCount === 1;
    }

    /**
     * Record what is about to be done under the act. It throws when it cannot: the caller then
     * refuses the request, since nothing is done in a user's name without a record.
     */
    public function record(string $actId, string $action, \DateTimeImmutable $now): void
    {
        $this->orm->getQueryAdapter()->execute(
            'INSERT INTO ' . self::EVENTS . ' (id, act_id, action, occurred_at, seq) VALUES (:id, :act_id, :action, :at, :seq)',
            [
                'id' => Uuid7::generate(),
                'act_id' => $actId,
                'action' => mb_substr($action, 0, 255),
                'at' => self::at($now),
                'seq' => (int) $now->format('Uu'),
            ],
        );
    }

    /**
     * What was done under the act, the oldest first.
     *
     * @return list<array{action: string, at: \DateTimeImmutable}>
     */
    public function done(string $actId, int $limit = 500): array
    {
        $done = [];
        foreach ($this->orm->getQueryAdapter()->execute(
            'SELECT action, occurred_at FROM ' . self::EVENTS . ' WHERE act_id = :act_id ORDER BY seq, id LIMIT ' . max(1, min(5000, $limit)),
            ['act_id' => $actId],
        )->fetchAll() as $row) {
            $at = self::time($row['occurred_at'] ?? null);
            if ($at !== null) {
                $done[] = ['action' => self::text($row['action'] ?? null), 'at' => $at];
            }
        }

        return $done;
    }

    /**
     * The acts there were, the newest first; of one user when named.
     *
     * @return list<UserAct>
     */
    public function acts(?string $targetId = null, int $limit = 100): array
    {
        $rows = $this->orm->getQueryAdapter()->execute(
            'SELECT ' . self::COLUMNS . ' FROM ' . self::TABLE . ($targetId === null ? '' : ' WHERE target_id = :target_id')
            . ' ORDER BY started_at DESC, id DESC LIMIT ' . max(1, min(500, $limit)),
            $targetId === null ? [] : ['target_id' => $targetId],
        )->fetchAll();

        return array_values(array_filter(array_map(self::act(...), $rows)));
    }

    private function forgetOld(\DateTimeImmutable $now): void
    {
        $before = ['before' => self::at($now->modify('-' . self::RETAIN_DAYS . ' days'))];
        $this->orm->getQueryAdapter()->execute('DELETE FROM ' . self::EVENTS . ' WHERE occurred_at < :before', $before);
        $this->orm->getQueryAdapter()->execute('DELETE FROM ' . self::TABLE . ' WHERE started_at < :before', $before);
    }

    /** @return array<string, mixed>|null */
    private function row(string $where, string $key): ?array
    {
        return $this->orm->getQueryAdapter()->execute('SELECT ' . self::COLUMNS . ' FROM ' . self::TABLE . ' WHERE ' . $where, ['key' => $key])->fetchOne();
    }

    /** @param array<string, mixed> $row */
    private static function act(array $row): ?UserAct
    {
        $started = self::time($row['started_at'] ?? null);
        $ends = self::time($row['ends_at'] ?? null);

        return $started === null || $ends === null ? null : new UserAct(
            id: self::text($row['id'] ?? null),
            actorId: self::text($row['actor_id'] ?? null),
            targetId: self::text($row['target_id'] ?? null),
            tenantId: self::text($row['tenant_id'] ?? null),
            reason: self::text($row['reason'] ?? null),
            startedAt: $started,
            endsAt: $ends,
            endedAt: self::time($row['ended_at'] ?? null),
            endedReason: is_string($row['ended_reason'] ?? null) ? $row['ended_reason'] : null,
        );
    }

    private static function secret(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    private static function hash(#[\SensitiveParameter] string $secret): string
    {
        return hash('sha256', $secret);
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
