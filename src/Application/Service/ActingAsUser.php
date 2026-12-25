<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Application\Service;

use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Orm\Adapter\ServerCapability;
use Semitexa\Orm\Application\Service\Uuid7;
use Semitexa\Orm\OrmManager;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;
use Semitexa\Platform\User\Domain\Enum\AccountRefusal;
use Semitexa\Platform\User\Domain\Enum\SecurityEventKind;
use Semitexa\Platform\User\Domain\Enum\SignInState;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Enum\UserStatus;
use Semitexa\Platform\User\Domain\Exception\ActRefusedException;
use Semitexa\Platform\User\Domain\Model\ActCheck;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Semitexa\Platform\User\Domain\Model\UserAct;

/**
 * An owner acting as a user: for a set time, for a stated reason, on the user's own site.
 *
 * start() answers a one-time token for a link to that site, whose host has a cookie of its own;
 * accept() turns it into the handle the session there keeps, and tells both accounts' journals.
 * Every request then asks check(), which reads the act and both accounts: an ended or outlived
 * act, an owner who is no longer one, set a new password or ended the session they started from,
 * and a user disabled or moved since are no act, and never one again: what check() refuses it
 * also ends. It fails closed: a store that cannot be read is Unavailable, never Live. The owner's
 * session may go unused meanwhile, since they work in another tab: the act has a time of its own.
 *
 * Whoever disables an account, or lets it back in, calls endAllAs(): no request may have come
 * in between for check() to end the act on.
 *
 * startForAgent() gives an agent an act of its own, made from a live one: it has its own time, one
 * of AGENT_DAYS, and goes on after the owner leaves or signs out. Everything else ends it as it
 * ends any act: the owner's new password, either account disabled, the user moved, or end().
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
    /** How long an owner's agent may work, in days; the first is offered first. */
    public const array AGENT_DAYS = [7, 30, 90];
    /** Both journals name the agent, and keep no detail longer than 1024 bytes. */
    public const int AGENT_NAME_MAX = 100;

    /** The link is followed at once by the browser that asked for it. */
    public const int LINK_SECONDS = 60;

    /** The audit is kept as long as an account's security journal. */
    public const int RETAIN_DAYS = SecurityJournal::DEFAULT_RETAIN_DAYS;

    public const string ENDED_BY_ACTOR = 'ended_by_actor';
    /** One of the two accounts changed so that the act would be refused today. */
    public const string ENDED_NOT_ALLOWED = 'not_allowed_any_more';
    /** An agent's act, taken back by an owner. */
    public const string ENDED_REVOKED = 'revoked';
    public const string ENDED_DISABLED = SignInRegistry::ENDED_DISABLED;

    private const string DATETIME = 'Y-m-d H:i:s';
    private const string COLUMNS = 'id, actor_id, target_id, tenant_id, reason, started_at, ends_at, ended_at, ended_reason, actor_credential_version, actor_sign_in';

    /** What an agent's act has for the session it was started from: none. */
    private const string NO_SESSION = '';

    /** The session the owner started the act from is open; an agent's act has none and needs none. */
    private const SESSION_OPEN = '(' . self::TABLE . '.actor_sign_in = \'' . self::NO_SESSION . '\''
        . ' OR EXISTS (SELECT 1 FROM ' . SignInRegistry::TABLE . ' s'
        . ' WHERE s.handle_hash = ' . self::TABLE . '.actor_sign_in AND s.user_id = ' . self::TABLE . '.actor_id'
        . ' AND s.credential_version = ' . self::TABLE . '.actor_credential_version AND s.ended_at IS NULL))';

    /**
     * The owner may still act, with the password they had: asked by the statements that write, since
     * a request checked a moment ago may outrun a change of the account (review, platform-user#32).
     */
    private const OWNER_ALLOWED = self::SESSION_OPEN . ' AND EXISTS (SELECT 1 FROM platform_user o WHERE o.id = :owner_bytes AND o.status = :owner_active'
        . ' AND o.role = :owner_role AND o.credential_version = ' . self::TABLE . '.actor_credential_version)';

    /**
     * The user can still sign in, on the site the act is for: asked by the statements that write: a disabling writes the status
     * first and ends the acts after it (review, platform-user#30). Its id is bytes there, text here.
     */
    private const USER_ACTIVE = 'EXISTS (SELECT 1 FROM platform_user u WHERE u.id = :user_bytes AND u.status = :active'
        // HEX(): MySQL's collation takes `Clinic` for `clinic`.
        . ' AND HEX(u.tenant_id) = HEX(' . self::TABLE . '.tenant_id))';

    #[InjectAsReadonly]
    protected OrmManager $orm;

    #[InjectAsReadonly]
    protected PlatformUserRepositoryInterface $users;

    #[InjectAsReadonly]
    protected SecurityJournal $journal;

    #[InjectAsReadonly]
    protected SignInRegistry $signIns;

    /** {@see whyNot()} as a sentence, in English. */
    public static function refusal(PlatformUser $actor, PlatformUser $target): ?string
    {
        return self::whyNot($actor, $target)?->message();
    }

    /**
     * Why $actor may not act as $target, or null when they may. Only an owner acts, and only as
     * an active user of a site: another owner's account is never borrowed.
     */
    public static function whyNot(PlatformUser $actor, PlatformUser $target): ?AccountRefusal
    {
        return match (true) {
            !$actor->isOwner() || !$actor->getStatus()->canAuthenticate() => AccountRefusal::OnlyOwnersAct,
            $target->isOwner() => AccountRefusal::NobodyActsAsAnOwner,
            !$target->getStatus()->canAuthenticate() => AccountRefusal::UserNotActive,
            $target->getTenantId() === '' => AccountRefusal::UserOfNoSite,
            default => null,
        };
    }

    /**
     * @param string $actorHandle the handle of the owner's own session, live now (SignInRegistry)
     * @param int $lifetimeSeconds how long that session lives unseen
     * @return array{act: UserAct, token: string} the token goes into the link once and exists nowhere else
     * @throws ActRefusedException
     */
    public function start(PlatformUser $actor, #[\SensitiveParameter] string $actorHandle, int $lifetimeSeconds, PlatformUser $target, string $reason, int $minutes, \DateTimeImmutable $now): array
    {
        $reason = trim($reason);
        $refusal = self::whyNot($actor, $target) ?? match (true) {
            $reason === '' => AccountRefusal::NoReason,
            mb_strlen($reason) > self::REASON_MAX => AccountRefusal::LongReason,
            $minutes < 1 || $minutes > self::MAX_MINUTES => AccountRefusal::MinutesNotOffered,
            $this->signIns->check($actorHandle, $actor, $lifetimeSeconds, $now) !== SignInState::Live => AccountRefusal::SignInAgain,
            default => null,
        };
        if ($refusal !== null) {
            throw new ActRefusedException($refusal, match ($refusal) {
                AccountRefusal::LongReason => ['max' => self::REASON_MAX],
                AccountRefusal::MinutesNotOffered => ['max' => self::MAX_MINUTES],
                default => [],
            });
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
        $this->orm->getTransactionManager()->run(function () use ($act, $actor, $token, $actorHandle): void {
            $this->holdUser($act->targetId);
            $stored = $this->users->findById($act->targetId);
            $refusal = $stored === null ? AccountRefusal::NoSuchUser : self::whyNot($actor, $stored);
            if ($refusal !== null || $stored?->getTenantId() !== $act->tenantId) {
                throw new ActRefusedException($refusal ?? AccountRefusal::UserMoved);
            }
            $this->insert($act, $actor->getCredentialVersion(), $token, self::hash($actorHandle), null);
        });

        return ['act' => $act, 'token' => $token];
    }

    /**
     * Let the owner's agent named $agent work as the user of the live act $under, for $days from now.
     * Both journals say so in the same transaction; the user's names the owner, by the name they
     * gave the account and never by its address.
     *
     * @throws ActRefusedException
     * @throws \RuntimeException when it cannot be recorded
     */
    public function startForAgent(UserAct $under, string $agent, int $days, \DateTimeImmutable $now): UserAct
    {
        if (!in_array($days, self::AGENT_DAYS, true)) {
            throw new ActRefusedException(AccountRefusal::DaysNotOffered, ['days' => implode(', ', self::AGENT_DAYS)]);
        }
        $agent = trim($agent);
        if ($agent === '' || mb_strlen($agent) > self::AGENT_NAME_MAX) {
            throw new ActRefusedException(AccountRefusal::AgentWithoutName, ['max' => self::AGENT_NAME_MAX]);
        }
        $now = self::second($now);

        return $this->orm->getTransactionManager()->runWithRetry(function () use ($under, $agent, $days, $now): UserAct {
            // The owner too: no session of theirs ends with them, only endAllAs(), which has to find this act.
            // Held first, as record() and accept() read them on MySQL. MariaDB reads the user before the
            // owner, so there the two can wait for each other: the one the server refuses starts over.
            $this->holdUser($under->actorId);
            $this->holdUser($under->targetId);
            $live = $this->checkId($under->id, $now);
            if ($live->act === null || $live->actor === null || $live->act->forAgent) {
                throw new ActRefusedException(AccountRefusal::NotActingAnyMore);
            }
            $act = new UserAct(
                id: bin2hex(random_bytes(16)),
                actorId: $live->act->actorId,
                targetId: $live->act->targetId,
                tenantId: $live->act->tenantId,
                reason: $live->act->reason,
                startedAt: $now,
                endsAt: $now->modify('+' . $days . ' days'),
                forAgent: true,
            );
            // No link and no session: the secret is nobody's.
            $this->insert($act, $live->actor->getCredentialVersion(), self::secret(), self::NO_SESSION, $now);
            $detail = ['act' => $act->id, 'name' => $agent, 'days' => $days];
            if (!$this->journal->recordWhileTheAccountExists($act->actorId, $live->actor->getTenantId(), SecurityEventKind::AgentConnected, '', $now, $detail + ['user' => $act->targetId, 'site' => $act->tenantId])
                || !$this->journal->recordWhileTheAccountExists($act->targetId, $act->tenantId, SecurityEventKind::OwnerConnectedAgent, '', $now, self::withGiver($detail, $live->actor))) {
                throw new \RuntimeException('The agent could not be recorded, so it was not let in.');
            }

            return $act;
        });
    }

    /**
     * $detail and who gave the access. Not for an account with no name, nor one whose name has an
     * address in it, theirs now or before: that is not the user's to read. Nor where the name
     * would cost the event the rest of what it says.
     *
     * @param array<string, scalar|null> $detail
     * @return array<string, scalar|null>
     */
    private static function withGiver(array $detail, PlatformUser $owner): array
    {
        $name = trim($owner->getDisplayName());
        if ($name === '' || str_contains($name, '@')) {
            return $detail;
        }
        $told = $detail + ['by' => mb_substr($name, 0, self::AGENT_NAME_MAX)];

        return SecurityJournal::fits($told) ? $told : $detail;
    }

    /** An account's row, held until the act is written: who disables it did so before, and is seen, or ends the act with the others. */
    private function holdUser(string $userId): void
    {
        $db = $this->orm->getQueryAdapter();
        $db->execute('SELECT id FROM platform_user WHERE id = :id' . ($db->supports(ServerCapability::LockingReads) ? ' FOR UPDATE' : ''), ['id' => Uuid7::toBytes($userId)])->fetchOne();
    }

    private function insert(UserAct $act, int $actorVersion, #[\SensitiveParameter] string $token, string $signInHash, ?\DateTimeImmutable $acceptedAt): void
    {
        $this->orm->getQueryAdapter()->execute(
            'INSERT INTO ' . self::TABLE
            . ' (id, secret_hash, actor_id, actor_sign_in, actor_credential_version, target_id, tenant_id, reason, started_at, ends_at, accepted_at, ended_at, ended_reason)'
            . ' VALUES (:id, :secret_hash, :actor_id, :actor_sign_in, :actor_version, :target_id, :tenant_id, :reason, :started_at, :ends_at, :accepted_at, NULL, NULL)',
            [
                'id' => $act->id,
                'secret_hash' => self::hash($token),
                'actor_id' => $act->actorId,
                'actor_sign_in' => $signInHash,
                'actor_version' => $actorVersion,
                'target_id' => $act->targetId,
                'tenant_id' => $act->tenantId,
                'reason' => $act->reason,
                'started_at' => self::at($act->startedAt),
                'ends_at' => self::at($act->endsAt),
                'accepted_at' => $acceptedAt === null ? null : self::at($acceptedAt),
            ],
        );
    }

    /**
     * Follow the link, once, on the site it was made for. Both accounts' journals say so in the
     * same transaction: an entry that cannot be written lets nobody in and leaves the link unused.
     *
     * @return string|null the handle for the session there to keep; null for a link that is
     *                     unknown, used, late, ended or another site's
     * @throws \RuntimeException when it cannot be recorded
     */
    public function accept(#[\SensitiveParameter] string $token, string $tenantId, string $client, \DateTimeImmutable $now): ?string
    {
        if ($token === '' || $tenantId === '') {
            return null;
        }
        $now = self::second($now);
        $handle = self::secret();
        // One UPDATE: of two requests with one link, one is let in. The site is compared here
        // as well as in SQL, whose collation takes `Clinic` for `clinic`.
        $row = $this->row('secret_hash = :key AND accepted_at IS NULL', self::hash($token));
        $act = $row === null ? null : self::act($row);
        if ($act === null || $act->tenantId !== $tenantId) {
            return null;
        }
        $actor = $this->users->findById($act->actorId);
        // No journal tells of a sign-in that the first request would refuse.
        if ($actor === null || !self::stillAllowed($row, $act, $actor, $this->users->findById($act->targetId))) {
            return null;
        }

        return $this->orm->getTransactionManager()->runWithRetry(function () use ($token, $handle, $act, $actor, $client, $now): ?string {
            $taken = $this->orm->getQueryAdapter()->execute(
                'UPDATE ' . self::TABLE . ' SET secret_hash = :handle_hash, accepted_at = :now'
                . ' WHERE secret_hash = :token_hash AND accepted_at IS NULL AND ended_at IS NULL AND started_at > :oldest AND ' . self::OWNER_ALLOWED . ' AND ' . self::USER_ACTIVE,
                [
                    'handle_hash' => self::hash($handle),
                    'now' => self::at($now),
                    'token_hash' => self::hash($token),
                    'oldest' => self::at($now->modify('-' . self::LINK_SECONDS . ' seconds')),
                    'user_bytes' => Uuid7::toBytes($act->targetId),
                    'active' => UserStatus::Active->value,
                ] + self::owner($act->actorId),
            )->rowCount;
            if ($taken !== 1) {
                return null;
            }
            // The user reads that it happened and until when; who it was is not named to them.
            $minutes = intdiv($act->endsAt->getTimestamp() - $act->startedAt->getTimestamp(), 60);
            if (!$this->journal->recordWhileTheAccountExists($act->actorId, $actor->getTenantId(), SecurityEventKind::ActedAsUser, $client, $now, ['act' => $act->id, 'user' => $act->targetId, 'site' => $act->tenantId])
                || !$this->journal->recordWhileTheAccountExists($act->targetId, $act->tenantId, SecurityEventKind::OwnerSignedInAs, '', $now, ['act' => $act->id, 'minutes' => $minutes])) {
                throw new \RuntimeException('Signing in as a user could not be recorded; nobody was let in.');
            }

            return $handle;
        });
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
            $row = $this->row($where . ' AND ended_at IS NULL AND ' . self::SESSION_OPEN, $key);
            $act = $row === null ? null : self::act($row);
            if ($row === null || $act === null || $act->isOver($now)) {
                return ActCheck::none();
            }
            $actor = $this->users->findById($act->actorId);
            $target = $this->users->findById($act->targetId);
            if ($actor === null || $target === null || !self::stillAllowed($row, $act, $actor, $target)) {
                // For good: the account restored a minute later does not bring the act back.
                $this->end($act->id, self::ENDED_NOT_ALLOWED, $now);

                return ActCheck::none();
            }
        } catch (\Throwable) {
            return ActCheck::unavailable();
        }

        return ActCheck::live($act, $actor, $target);
    }

    /** @param array<string, mixed> $row */
    private static function stillAllowed(array $row, UserAct $act, PlatformUser $actor, ?PlatformUser $target): bool
    {
        $version = $row['actor_credential_version'] ?? null;

        return $target !== null
            && self::whyNot($actor, $target) === null
            && $target->getTenantId() === $act->tenantId
            && is_numeric($version) && (int) $version === $actor->getCredentialVersion();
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
     * End every act under way as this user, and every one of theirs as an owner, the agents' included:
     * the account was disabled, or is about to be let back in.
     */
    public function endAllAs(string $userId, string $reason, \DateTimeImmutable $now): int
    {
        return $this->orm->getQueryAdapter()->execute(
            'UPDATE ' . self::TABLE . ' SET ended_at = :now, ended_reason = :reason WHERE (target_id = :target_id OR actor_id = :actor_id) AND ended_at IS NULL AND ends_at > :now_check',
            ['now' => self::at($now), 'now_check' => self::at($now), 'reason' => $reason, 'target_id' => $userId, 'actor_id' => $userId],
        )->rowCount;
    }

    /**
     * Record what is about to be done under the act. It throws when it cannot, or when the act
     * ended since it was checked: the caller then refuses the request, since nothing is done in a
     * user's name without a record, or after the act.
     */
    public function record(string $actId, string $action, \DateTimeImmutable $now): void
    {
        $act = $this->row('id = :key', $actId);
        $target = $act['target_id'] ?? null;
        $actor = $act['actor_id'] ?? null;
        $recorded = !is_string($target) || !is_string($actor) ? 0 : $this->orm->getTransactionManager()->runWithRetry(fn (): int => $this->orm->getQueryAdapter()->execute(
            'INSERT INTO ' . self::EVENTS . ' (id, act_id, action, occurred_at, seq) SELECT :id, id, :action, :at, :seq FROM ' . self::TABLE
            . ' WHERE id = :act_id AND accepted_at IS NOT NULL AND ended_at IS NULL AND ends_at > :now AND ' . self::OWNER_ALLOWED . ' AND ' . self::USER_ACTIVE,
            [
                'id' => Uuid7::generate(),
                'act_id' => $actId,
                'action' => mb_substr($action, 0, 255),
                'at' => self::at($now),
                'seq' => (int) $now->format('Uu'),
                'user_bytes' => Uuid7::toBytes($target),
                'active' => UserStatus::Active->value,
                'now' => self::at($now),
            ] + self::owner($actor),
        )->rowCount);
        if ($recorded !== 1) {
            throw new \RuntimeException('The act has ended.');
        }
    }

    /**
     * What was done under the act, the oldest first; or the latest of it, the newest first.
     *
     * @return list<array{action: string, at: \DateTimeImmutable}>
     */
    public function done(string $actId, int $limit = 500, bool $latest = false): array
    {
        $done = [];
        foreach ($this->orm->getQueryAdapter()->execute(
            'SELECT action, occurred_at FROM ' . self::EVENTS . ' WHERE act_id = :act_id ORDER BY ' . ($latest ? 'seq DESC, id DESC' : 'seq, id') . ' LIMIT ' . max(1, min(5000, $limit)),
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
     * The acts there were, the newest first; of one user when named. A link nobody followed was none.
     *
     * @param bool|null $forAgents only the agents' acts, or only the owners' own; null for both
     * @return list<UserAct>
     */
    public function acts(?string $targetId = null, int $limit = 100, ?bool $forAgents = null): array
    {
        $rows = $this->orm->getQueryAdapter()->execute(
            'SELECT ' . self::COLUMNS . ' FROM ' . self::TABLE . ' WHERE accepted_at IS NOT NULL' . ($targetId === null ? '' : ' AND target_id = :target_id')
            . match ($forAgents) {
                null => '',
                true => ' AND actor_sign_in = \'' . self::NO_SESSION . '\'',
                false => ' AND actor_sign_in <> \'' . self::NO_SESSION . '\'',
            }
            . ' ORDER BY started_at DESC, id DESC LIMIT ' . max(1, min(500, $limit)),
            $targetId === null ? [] : ['target_id' => $targetId],
        )->fetchAll();

        return array_values(array_filter(array_map(self::act(...), $rows)));
    }

    private function forgetOld(\DateTimeImmutable $now): void
    {
        $before = ['before' => self::at($now->modify('-' . self::RETAIN_DAYS . ' days'))];
        // What was done goes with its act, never apart: an entry without the act names nobody.
        $this->orm->getQueryAdapter()->execute('DELETE FROM ' . self::EVENTS . ' WHERE act_id IN (SELECT id FROM ' . self::TABLE . ' WHERE started_at < :before)', $before);
        $this->orm->getQueryAdapter()->execute('DELETE FROM ' . self::TABLE . ' WHERE started_at < :before', $before);
    }

    /** @return array<string, string> what OWNER_ALLOWED asks with */
    private static function owner(string $actorId): array
    {
        return ['owner_bytes' => Uuid7::toBytes($actorId), 'owner_active' => UserStatus::Active->value, 'owner_role' => UserRole::Owner->value];
    }

    /**
     * @return array<string, mixed>|null
     */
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
            forAgent: ($row['actor_sign_in'] ?? null) === self::NO_SESSION,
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
