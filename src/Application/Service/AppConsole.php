<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Application\Service;

use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Tenant\TenantDirectoryInterface;
use Semitexa\Core\Tool\AppAccessDecision;
use Semitexa\Core\Tool\AppAccessSubject;
use Semitexa\Core\Tool\AppSiteState;
use Semitexa\Platform\User\Application\Db\MySQL\Repository\PlatformUserRepository;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;
use Semitexa\Platform\User\Domain\Exception\AppAccessRefusedException;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * What app:list, app:site, app:grant, app:revoke and app:access do (tk-app-access-console): the
 * commands only read their options and hand them here, so a command that becomes a Payload DTO
 * keeps this class as it is.
 *
 * The console writes through {@see AppAccessStore} and reads the rule through
 * {@see CurrentAppAccess}: it holds no rule and no catalog of its own.
 *
 *  - The actor is the install's owner: whoever has the shell. It is recorded as `cli`, or as
 *    `cli:<label>` when the caller names itself with --by.
 *  - The site: an install without tenancy has one, ''. With tenancy --tenant names it, and its
 *    root site ('') is not addressable here. A site core's {@see TenantDirectoryInterface} does
 *    not know is refused, unless the caller says --unknown-tenant. An install that binds no
 *    directory cannot check: it goes on, and the answer says `tenant_checked: false`.
 *  - Exit codes: 0 done (also when nothing changed), 1 refused or invalid, 2 an internal failure.
 *
 * Nothing is kept between calls: a command may run inside a long process.
 */
#[AsService]
final class AppConsole
{
    public const DONE = 0;
    public const REFUSED = 1;
    public const INTERNAL = 2;

    private const LABEL = '/^[a-z0-9-]{1,32}\z/';
    private const MAX_EVENTS = 500;

    private const TABLES_MISSING = 'the app access tables are missing: every site keeps its module rule (run bin/semitexa orm:sync)';

    #[InjectAsReadonly]
    protected AppAccessStore $store;

    #[InjectAsReadonly]
    protected CurrentAppAccess $apps;

    #[InjectAsReadonly]
    protected RequestSite $site;

    #[InjectAsReadonly]
    protected PlatformUserRepositoryInterface $users;

    #[InjectAsReadonly]
    protected RoleStore $roles;

    /** Bound by semitexa/tenancy; absent in an install without it. */
    #[InjectAsReadonly(optional: true)]
    protected TenantDirectoryInterface $directory;

    /**
     * Run $work and print what it answered, as text or as one JSON object; a refusal, a bad
     * option and a failure are printed the same way and told apart by the exit code.
     *
     * @param \Closure(): array{exit: int, data: array<string, mixed>, text: list<string>} $work
     */
    public function answer(OutputInterface $output, bool $json, \Closure $work): int
    {
        try {
            $result = $work();
        } catch (AppAccessRefusedException $e) {
            return self::fail($output, $json, self::REFUSED, 'refused', $e->getMessage());
        } catch (\InvalidArgumentException $e) {
            return self::fail($output, $json, self::REFUSED, 'invalid', $e->getMessage());
        } catch (\Throwable $e) {
            return self::fail($output, $json, self::INTERNAL, 'internal', StoredAppAccess::isMissingTable($e)
                ? 'The app access tables are missing: run bin/semitexa orm:sync.'
                : $e->getMessage());
        }
        if ($json) {
            self::json($output, $result['data']);
        } else {
            foreach ($result['text'] as $line) {
                $output->writeln(OutputFormatter::escape($line));
            }
        }

        return $result['exit'];
    }

    /**
     * Every app of the code with its ceilings; with a site, also what that site says and how many
     * grants it holds. A catalog with a problem fails: the apps it names open for nobody.
     *
     * @return array{exit: int, data: array<string, mixed>, text: list<string>}
     */
    public function list(?string $tenant, bool $unknownTenant = false): array
    {
        $site = $this->siteOf($tenant, false, $unknownTenant);
        $notices = $site['notices'];
        $states = $grants = [];
        if ($site['id'] !== null) {
            $siteId = $site['id'];
            $states = $this->states($siteId, $notices);
            foreach ($this->grants($siteId, null, $notices) as $grant) {
                $grants[$grant['app']] = ($grants[$grant['app']] ?? 0) + 1;
            }
        }

        $catalog = CurrentAppAccess::catalog();
        $apps = $text = [];
        foreach ($catalog->apps() as $name => $entry) {
            $app = $entry['app'];
            $row = [
                'name' => $name,
                'title' => $app->title,
                'class' => $entry['class'],
                'entry' => $app->entry,
                'audience' => $app->audience->value,
                'operator_only' => $app->operatorOnly,
                'essential' => $app->essential,
                'allowed' => $app->resolvedAllowed,
                'managed' => AppAccessStore::managedBySites($app),
            ];
            $line = sprintf('%-24s %-8s %s', $name, $app->audience->value, match (true) {
                !$app->resolvedAllowed => 'not allowed',
                $app->operatorOnly => 'operator only',
                $app->essential => 'essential',
                default => 'managed',
            });
            if ($site['id'] !== null) {
                $state = ($states[$name] ?? null)?->value;
                $row['state'] = $state;
                $row['grants'] = $grants[$name] ?? 0;
                $line .= sprintf('  %s, %d grant(s)', $state ?? 'module rule', $row['grants']);
            }
            $apps[] = $row;
            $text[] = $line;
        }
        if ($apps === []) {
            $text[] = 'No apps in this install.';
        }
        $problems = $catalog->problems();
        foreach ($problems as $class => $problem) {
            $text[] = sprintf('PROBLEM %s: %s', $class, $problem);
        }

        return [
            'exit' => $problems === [] ? self::DONE : self::REFUSED,
            'data' => ['ok' => $problems === [], 'tenant' => $site['id'], 'tenant_checked' => $site['checked'], 'apps' => $apps, 'problems' => $problems === [] ? new \stdClass() : $problems, 'notices' => $notices],
            'text' => [...$text, ...$notices],
        ];
    }

    /**
     * Set what a site says about an app (on, off, restricted), or take its word back ($clear):
     * the module rule decides again.
     *
     * @return array{exit: int, data: array<string, mixed>, text: list<string>}
     */
    public function setState(?string $tenant, ?string $app, ?string $state, bool $clear, ?string $by, bool $unknownTenant = false): array
    {
        $site = $this->siteOf($tenant, true, $unknownTenant);
        $app = self::app($app);
        if (($state !== null) === $clear) {
            throw new \InvalidArgumentException('Say one of --state=on|off|restricted, or --clear to take the site\'s word back.');
        }
        $word = $state === null ? null : AppSiteState::tryFrom($state);
        if ($state !== null && $word === null) {
            throw new \InvalidArgumentException(sprintf("--state is on, off or restricted, not '%s'; --clear takes the site's word back.", $state));
        }
        $actor = self::actor($by);

        $changed = $this->store->setState($actor, (string) $site['id'], $app, $word);

        return [
            'exit' => self::DONE,
            'data' => ['ok' => true, 'tenant' => $site['id'], 'tenant_checked' => $site['checked'], 'app' => $app, 'state' => $word?->value, 'changed' => $changed, 'actor' => $actor->accountId, 'notices' => $site['notices']],
            'text' => [
                sprintf("%s on %s: %s%s (by %s).", $app, self::siteName($site['id']), $word === null ? 'the module rule' : $word->value, $changed ? '' : ', as it was', $actor->accountId),
                ...$site['notices'],
            ],
        ];
    }

    /**
     * Grant an app of a site to an account (by address) or a group (a stored role, by name), or
     * take that grant back.
     *
     * @return array{exit: int, data: array<string, mixed>, text: list<string>}
     */
    public function grant(bool $revoke, ?string $tenant, ?string $app, ?string $user, ?string $role, bool $shared, ?string $by, bool $unknownTenant = false): array
    {
        $site = $this->siteOf($tenant, true, $unknownTenant);
        $siteId = (string) $site['id'];
        $app = self::app($app);
        if (($user !== null) === ($role !== null)) {
            throw new \InvalidArgumentException('Say whom: --user=<email> for an account, or --role=<name> for a group.');
        }
        if ($shared && $role === null) {
            throw new \InvalidArgumentException('--shared goes with --role: it names the shared group of that name.');
        }
        $actor = self::actor($by);
        if ($user !== null) {
            $account = $this->account($user, $siteId);
            $subject = ['type' => AppAccessStore::USER, 'id' => $account->getId(), 'name' => $account->getEmail()];
        } else {
            $found = $this->role((string) $role, $siteId, $shared);
            $subject = ['type' => AppAccessStore::ROLE, 'id' => $found['id'], 'name' => $found['name']];
        }

        $changed = $revoke
            ? $this->store->revoke($actor, $siteId, $app, $subject['type'], $subject['id'])
            : $this->store->grant($actor, $siteId, $app, $subject['type'], $subject['id']);

        return [
            'exit' => self::DONE,
            'data' => ['ok' => true, 'tenant' => $site['id'], 'tenant_checked' => $site['checked'], 'app' => $app, 'action' => $revoke ? 'revoke' : 'grant', 'subject' => $subject, 'changed' => $changed, 'actor' => $actor->accountId, 'notices' => $site['notices']],
            'text' => [
                sprintf('%s on %s: %s %s %s (by %s).', $app, self::siteName($site['id']), $subject['type'], $subject['name'], match (true) {
                    $revoke && $changed => 'no longer holds it',
                    $revoke => 'did not hold it',
                    $changed => 'now holds it',
                    default => 'held it already',
                }, $actor->accountId),
                ...$site['notices'],
            ],
        ];
    }

    /**
     * Who has an app on a site and why: what the site says, whom it is granted to, and, for a
     * named account, the rule's own answer. That answer is the site's word only: the ceilings of
     * the account's role still apply wherever the app is opened.
     *
     * @return array{exit: int, data: array<string, mixed>, text: list<string>}
     */
    public function access(?string $tenant, ?string $app, ?string $user, ?string $events, bool $unknownTenant = false): array
    {
        $site = $this->siteOf($tenant, true, $unknownTenant);
        $siteId = (string) $site['id'];
        $notices = $site['notices'];
        $limit = 0;
        if ($events !== null) {
            if (preg_match('/^[1-9][0-9]{0,2}\z/', $events) !== 1 || (int) $events > self::MAX_EVENTS) {
                throw new \InvalidArgumentException(sprintf('--events is how many of the last changes to show, 1 to %d.', self::MAX_EVENTS));
            }
            $limit = (int) $events;
        }
        $account = $user === null ? null : $this->account($user, $siteId);
        $subject = $account === null ? null : AppAccessSubjects::forUser($account, $siteId, !$this->site->hasTenancy() || $account->getTenantId() === $siteId);

        $catalog = CurrentAppAccess::catalog();
        $states = $this->states($siteId, $notices);
        $grants = $this->grants($siteId, $app, $notices);
        // The apps of the code, and whatever the site still keeps a word or a grant for.
        $names = array_keys($catalog->apps());
        foreach ([...array_keys($states), ...array_column($grants, 'app')] as $kept) {
            if (!in_array($kept, $names, true)) {
                $names[] = $kept;
            }
        }
        if ($app !== null) {
            $names = [$app];
        }
        $roleNames = [];
        foreach ($grants === [] ? [] : $this->roles->all($siteId) as $role) {
            $roleNames[$role['id']] = $role['name'];
        }

        $rows = $text = [];
        foreach ($names as $name) {
            $found = $catalog->find($name);
            $row = [
                'app' => $name,
                'in_catalog' => $found !== null,
                'managed' => $found !== null && AppAccessStore::managedBySites($found),
                'state' => ($states[$name] ?? null)?->value,
                'grants' => [],
            ];
            $text[] = sprintf('%s: %s%s', $name, $row['state'] ?? 'module rule', match (true) {
                $found === null => ' (no such app in this install)',
                !$row['managed'] => ' (no site manages it)',
                default => '',
            });
            foreach ($grants as $grant) {
                if ($grant['app'] !== $name) {
                    continue;
                }
                $label = $grant['subject_type'] === AppAccessStore::USER
                    ? $this->users->findById($grant['subject_id'])?->getEmail()
                    : ($roleNames[$grant['subject_id']] ?? null);
                $row['grants'][] = ['type' => $grant['subject_type'], 'id' => $grant['subject_id'], 'name' => $label, 'by' => $grant['created_by'], 'at' => $grant['created_at']];
                $text[] = sprintf('  granted to %s %s (by %s, %s)', $grant['subject_type'], $label ?? $grant['subject_id'], $grant['created_by'], $grant['created_at']);
            }
            if ($subject !== null && $account !== null) {
                $row['verdict'] = self::word($this->apps->decideAs($name, $subject, $siteId));
                $text[] = sprintf('  %s: %s', $account->getEmail(), $row['verdict']);
            }
            $rows[] = $row;
        }

        $data = ['ok' => true, 'tenant' => $site['id'], 'tenant_checked' => $site['checked'], 'apps' => $rows];
        if ($subject !== null && $account !== null) {
            $data['user'] = ['id' => $account->getId(), 'email' => $account->getEmail(), 'role' => $account->getRole()->value, 'as' => match (true) {
                $subject->owner => 'owner',
                $subject->administers($siteId) => 'admin',
                default => 'account',
            }];
            $data['verdict_is'] = $text[] = 'The verdict is the site\'s word (granted, refused, or unmanaged: the module rule decides); the ceilings of the account\'s role still apply.';
        }
        if ($limit > 0) {
            $data['events'] = $this->events($siteId, $limit, $app, $notices);
            foreach ($data['events'] as $event) {
                $text[] = sprintf('%s  %s %s %s (by %s)', $event['occurred_at'], $event['app'], $event['action'], $event['detail'], $event['actor_id']);
            }
        }
        $data['notices'] = $notices;

        return ['exit' => self::DONE, 'data' => $data, 'text' => [...$text, ...$notices]];
    }

    /** An option as the commands hand it over: its text, or null when it was not given. */
    public static function option(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    /**
     * The site a command is about.
     *
     * @return array{id: ?string, checked: bool, notices: list<string>} id null: no site was named (app:list of a tenancy install)
     */
    private function siteOf(?string $tenant, bool $required, bool $unknownTenant): array
    {
        if (!$this->site->hasTenancy()) {
            if ($tenant !== null && $tenant !== '') {
                throw new \InvalidArgumentException('This install has one site: leave --tenant out.');
            }

            return ['id' => '', 'checked' => true, 'notices' => []];
        }
        if ($tenant === null) {
            if ($required) {
                throw new \InvalidArgumentException('--tenant=<site id> is required: this install has more than one site (its root site is not addressable here).');
            }

            return ['id' => null, 'checked' => true, 'notices' => []];
        }
        if ($tenant === '') {
            throw new \InvalidArgumentException('The root site of an install with more than one site is not addressable here: name a site with --tenant=<site id>.');
        }
        if (strlen($tenant) > 64 || trim($tenant) !== $tenant) {
            throw new \InvalidArgumentException(sprintf("'%s' is not a site id (at most 64 characters, no surrounding spaces).", $tenant));
        }

        if (!isset($this->directory)) {
            return ['id' => $tenant, 'checked' => false, 'notices' => [sprintf("site '%s' was not checked against the install's sites", $tenant)]];
        }
        // Suspended is known: its access is set up before it is served again.
        if ($this->directory->exists($tenant)) {
            return ['id' => $tenant, 'checked' => true, 'notices' => []];
        }
        if (!$unknownTenant) {
            throw new AppAccessRefusedException(sprintf("This install has no site '%s'. tenant:list shows them; --unknown-tenant goes on with a site that is not there yet, or no longer.", $tenant));
        }

        return ['id' => $tenant, 'checked' => true, 'notices' => [sprintf("this install has no site '%s'", $tenant)]];
    }

    private static function actor(?string $by): AppAccessSubject
    {
        if ($by === null) {
            return AppAccessSubject::owner(AppAccessStore::CLI_ACTOR);
        }
        if (preg_match(self::LABEL, $by) !== 1) {
            throw new \InvalidArgumentException(sprintf(
                "--by is a label of 1 to 32 characters (a-z, 0-9, -), not '%s': it is recorded as cli:<label>, which must fit 36 characters.",
                $by,
            ));
        }

        return AppAccessSubject::owner(AppAccessStore::CLI_ACTOR . ':' . $by);
    }

    private static function app(?string $app): string
    {
        return $app ?? throw new \InvalidArgumentException('--app=<name> is required. app:list shows the apps.');
    }

    private function account(string $email, string $siteId): PlatformUser
    {
        // With tenancy the address is looked up on that site only; without, the one account it names.
        return $this->users->findByEmail(PlatformUserRepository::normalizeEmail($email), $this->site->hasTenancy() ? $siteId : null)
            ?? throw new AppAccessRefusedException(sprintf("No single account of %s has the address '%s'. user:list shows them.", self::siteName($siteId), $email));
    }

    /** @return array{id: string, tenant_id: string, name: string, permissions: list<string>} */
    private function role(string $name, string $siteId, bool $shared): array
    {
        // The site's own group first, then the shared one of that name; --shared names the shared one.
        $role = $shared ? $this->roles->find('', $name) : $this->roles->find($siteId, $name) ?? $this->roles->find('', $name);

        return $role ?? throw new AppAccessRefusedException(sprintf("No group '%s' of %s%s. role:list shows them.", $name, self::siteName($siteId), $shared ? ' is shared' : ' and no shared one'));
    }

    /**
     * The reads below answer with nothing, and say so, in an install that has not run orm:sync yet.
     *
     * @param list<string> $notices
     * @return array<string, AppSiteState>
     */
    private function states(string $siteId, array &$notices): array
    {
        try {
            return $this->store->states($siteId);
        } catch (\Throwable $e) {
            self::tablesMissing($e, $notices);

            return [];
        }
    }

    /**
     * @param list<string> $notices
     * @return list<array{app: string, subject_type: string, subject_id: string, created_by: string, created_at: string}>
     */
    private function grants(string $siteId, ?string $app, array &$notices): array
    {
        try {
            return $this->store->grants($siteId, $app);
        } catch (\Throwable $e) {
            self::tablesMissing($e, $notices);

            return [];
        }
    }

    /**
     * @param list<string> $notices
     * @return list<array{app: string, action: string, detail: string, actor_id: string, occurred_at: string}>
     */
    private function events(string $siteId, int $limit, ?string $app, array &$notices): array
    {
        try {
            return $this->store->events($siteId, $limit, $app);
        } catch (\Throwable $e) {
            // Only the history is unread: what the sites keep was read on its own (review, platform-user#28).
            self::tablesMissing($e, $notices, in_array(self::TABLES_MISSING, $notices, true) ? self::TABLES_MISSING : 'the app access history is missing: no change is shown (run bin/semitexa orm:sync)');

            return [];
        }
    }

    /**
     * Anything but a table that is not there yet is thrown again.
     *
     * @param list<string> $notices
     */
    private static function tablesMissing(\Throwable $e, array &$notices, string $notice = self::TABLES_MISSING): void
    {
        if (!StoredAppAccess::isMissingTable($e)) {
            throw $e;
        }
        if (!in_array($notice, $notices, true)) {
            $notices[] = $notice;
        }
    }

    private static function word(AppAccessDecision $decision): string
    {
        return match ($decision) {
            AppAccessDecision::Granted => 'granted',
            AppAccessDecision::Refused => 'refused',
            AppAccessDecision::Unmanaged => 'unmanaged',
        };
    }

    private static function siteName(?string $siteId): string
    {
        return $siteId === null || $siteId === '' ? 'this install\'s site' : "site '{$siteId}'";
    }

    private static function fail(OutputInterface $output, bool $json, int $exit, string $kind, string $message): int
    {
        if ($json) {
            self::json($output, ['ok' => false, 'kind' => $kind, 'error' => $message]);
        } else {
            $output->writeln('<error>' . OutputFormatter::escape($message) . '</error>');
        }

        return $exit;
    }

    /** @param array<string, mixed> $data */
    private static function json(OutputInterface $output, array $data): void
    {
        $output->writeln(json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
    }
}
