<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\OrmManager;
use Semitexa\Platform\User\Application\Db\MySQL\Repository\PlatformUserRepository;
use Semitexa\Platform\User\Application\Service\ActingAsUser;
use Semitexa\Platform\User\Application\Service\SecurityJournal;
use Semitexa\Platform\User\Application\Service\SignInRegistry;
use Semitexa\Platform\User\Domain\Enum\SecurityEventKind;
use Semitexa\Platform\User\Domain\Enum\SignInState;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Enum\UserStatus;
use Semitexa\Platform\User\Domain\Model\PlatformUser;

/** The act against the orm:sync'ed MySQL tables: column sizes, dates and the two-account read are the server's. */
final class ActingAsUserMySqlTest extends TestCase
{
    private OrmManager $orm;
    private string $site;
    /** @var list<string> */
    private array $ids = [];

    protected function setUp(): void
    {
        $this->orm = new OrmManager();
        self::assertSame('mysql', $this->orm->getDriver(), 'bin/semitexa test:run runs on MySQL');
        $this->site = 'test-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        $db = $this->orm->getAdapter();
        foreach ($this->ids as $id) {
            $db->execute('DELETE FROM platform_user_act_event WHERE act_id IN (SELECT id FROM platform_user_act WHERE actor_id = :id)', ['id' => $id]);
            $db->execute('DELETE FROM platform_user_act WHERE actor_id = :id', ['id' => $id]);
            $db->execute('DELETE FROM platform_user_sign_in WHERE user_id = :id', ['id' => $id]);
            $db->execute('DELETE FROM platform_user_security_event WHERE user_id = :id', ['id' => $id]);
        }
        $db->execute('DELETE FROM platform_user WHERE email LIKE :mail', ['mail' => '%@' . $this->site . '.test']);
        $this->orm->shutdown();
    }

    #[Test]
    public function an_act_runs_from_its_link_to_its_end(): void
    {
        $users = $this->with(new PlatformUserRepository());
        $journal = $this->with(new SecurityJournal());
        $signIns = $this->with(new SignInRegistry());
        $acting = $this->with(new ActingAsUser());
        (new \ReflectionProperty($acting, 'users'))->setValue($acting, $users);
        (new \ReflectionProperty($acting, 'journal'))->setValue($acting, $journal);
        (new \ReflectionProperty($acting, 'signIns'))->setValue($acting, $signIns);
        $owner = $this->user($users, 'owner', UserRole::Owner, '');
        $anna = $this->user($users, 'anna', UserRole::Admin, $this->site);
        $now = new \DateTimeImmutable();
        $session = $signIns->open($owner, 'Firefox on Linux', 3600, $now);

        ['act' => $act, 'token' => $token] = $acting->start($owner, $session, 3600, $anna, str_repeat('ї', 500), 30, $now);
        self::assertNull($acting->accept($token, strtoupper($this->site), 'Firefox on Linux', $now), 'MySQL compares the site without case');
        $handle = $acting->accept($token, $this->site, 'Firefox on Linux', $now);
        self::assertIsString($handle);
        self::assertNull($acting->accept($token, $this->site, 'Firefox on Linux', $now));

        $live = $acting->check($handle, $now->modify('+20 minutes'));
        self::assertSame(SignInState::Live, $live->state);
        self::assertSame([$owner->getId(), $anna->getId(), str_repeat('ї', 500)], [$live->actor?->getId(), $live->target?->getId(), $live->act?->reason]);

        $acting->record($act->id, 'POST /' . str_repeat('ї', 300), $now);
        self::assertSame(255, mb_strlen($acting->done($act->id)[0]['action']));
        self::assertSame([SecurityEventKind::OwnerSignedInAs], array_map(static fn ($e) => $e->kind, $journal->of($anna->getId())));

        $agent = $acting->startForAgent($act, 'Claude Code', 90, $now);
        self::assertTrue($acting->end($act->id, ActingAsUser::ENDED_BY_ACTOR, $now));
        self::assertSame(SignInState::None, $acting->check($handle, $now)->state);
        self::assertSame(ActingAsUser::ENDED_BY_ACTOR, $acting->acts($anna->getId(), forAgents: false)[0]->endedReason);

        $signIns->endAll($owner->getId(), 'signed_out', $now);
        $later = $now->modify('+89 days');
        self::assertSame([$agent->id, true], [$acting->checkId($agent->id, $later)->act?->id, $acting->checkId($agent->id, $later)->act?->forAgent], 'the agent needs no session');
        $acting->record($agent->id, 'POST /mcp', $later);
        $this->orm->getQueryAdapter()->execute('UPDATE platform_user SET tenant_id = :site WHERE email = :email', ['site' => strtoupper($this->site), 'email' => $anna->getEmail()]);
        try {
            $acting->record($agent->id, 'POST /mcp', $later);
            self::fail('recorded for a user of another site');
        } catch (\RuntimeException) {
            self::assertCount(1, $acting->done($agent->id));
        }
        $this->orm->getQueryAdapter()->execute('UPDATE platform_user SET tenant_id = :site WHERE email = :email', ['site' => $this->site, 'email' => $anna->getEmail()]);
        $users->update($owner->withStatus(UserStatus::Disabled));
        try {
            $acting->record($agent->id, 'POST /mcp', $later);
            self::fail('recorded for a disabled owner');
        } catch (\RuntimeException) {
            self::assertCount(1, $acting->done($agent->id));
        }
        self::assertSame(SignInState::None, $acting->checkId($agent->id, $later)->state);
    }

    /**
     * @template T of object
     * @param T $service
     * @return T
     */
    private function with(object $service): object
    {
        (new \ReflectionProperty($service, 'orm'))->setValue($service, $this->orm);

        return $service;
    }

    private function user(PlatformUserRepository $users, string $name, UserRole $role, string $site): PlatformUser
    {
        $mail = $name . '@' . $this->site . '.test';
        $users->save(new PlatformUser(id: '', email: $mail, passwordHash: 'x', tenantId: $site, role: $role));
        $user = $users->findByEmail($mail, $site);
        self::assertNotNull($user);
        $this->ids[] = $user->getId();

        return $user;
    }
}
