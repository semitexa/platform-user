<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Query\Operator;
use Semitexa\Orm\OrmManager;
use Semitexa\Orm\Repository\DomainRepository;
use Semitexa\Platform\User\Application\Db\MySQL\Model\PlatformUserResourceModel;
use Semitexa\Platform\User\Application\Db\MySQL\Repository\PlatformUserRepository;
use Semitexa\Platform\User\Application\Service\UserAdministration;
use Semitexa\Platform\User\Auth\UserPrincipal;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Model\PlatformUser;

/**
 * Review, platform-user#28: whom maySee() lets see nobody, scope() gives no row, a site named like
 * the old stand-in for "no site" included. On the orm:sync'ed table.
 */
final class UserAdministrationScopeMySqlTest extends TestCase
{
    private const string SITE = '#none';

    private OrmManager $orm;
    private PlatformUserRepository $users;
    private string $email;

    protected function setUp(): void
    {
        $this->orm = new OrmManager();
        self::assertSame('mysql', $this->orm->getDriver(), 'bin/semitexa test:run runs on MySQL');
        $this->users = new PlatformUserRepository();
        (new \ReflectionProperty($this->users, 'orm'))->setValue($this->users, $this->orm);
        $this->email = 'scope-' . bin2hex(random_bytes(6)) . '@example.test';
    }

    protected function tearDown(): void
    {
        $this->orm->getAdapter()->execute('DELETE FROM platform_user WHERE email = :e', ['e' => $this->email]);
        $this->orm->shutdown();
    }

    #[Test]
    public function who_may_see_nobody_gets_no_row(): void
    {
        $this->users->save(new PlatformUser(id: '', email: $this->email, passwordHash: 'x', tenantId: self::SITE, role: UserRole::Member));

        $found = [];
        foreach (['no one' => null, 'no site' => self::as(''), 'their site' => self::as(self::SITE)] as $who => $actor) {
            /** @var DomainRepository $repository */
            $repository = (new \ReflectionMethod($this->users, 'repository'))->invoke($this->users);
            // Only this test's user: the shared table may hold others on that site.
            $query = $repository->query()->where(PlatformUserResourceModel::column('email'), Operator::Equals, $this->email);
            $found[$who] = [
                UserAdministration::maySee($actor, 'member', self::SITE),
                count(UserAdministration::scope($query, $actor)->fetchAllAs(PlatformUser::class, $this->orm->getMapperRegistry())),
            ];
        }

        self::assertSame(['no one' => [false, 0], 'no site' => [false, 0], 'their site' => [true, 1]], $found);
    }

    private static function as(string $site): UserPrincipal
    {
        return new UserPrincipal(new PlatformUser(id: 'a', email: 'admin@example.test', passwordHash: 'x', tenantId: $site, role: UserRole::Admin));
    }
}
