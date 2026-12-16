<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Auth\Event\MachineCredentialFirstUsed;
use Semitexa\Core\Auth\Event\MachineCredentialIssued;
use Semitexa\Core\Auth\Event\MachineCredentialRevoked;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\OrmManager;
use Semitexa\Platform\User\Application\Service\PersonalTokenJournal;
use Semitexa\Platform\User\Application\Service\SecurityJournal;
use Semitexa\Platform\User\Application\Service\TokenFirstUsedJournalListener;
use Semitexa\Platform\User\Application\Service\TokenIssuedJournalListener;
use Semitexa\Platform\User\Application\Service\TokenRevokedJournalListener;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;
use Semitexa\Platform\User\Domain\Enum\SecurityEventKind;
use Semitexa\Platform\User\Domain\Model\PlatformUser;

/**
 * A personal access token's issue, first use and revoke land in its account's journal once
 * each, however often the credential store reports them (tk-osbase-mcp-acts-as-member).
 */
final class PersonalTokenJournalTest extends TestCase
{
    private OrmManager $orm;
    private SecurityJournal $journal;
    private PersonalTokenJournal $tokens;
    private TokenJournalUsers $users;

    protected function setUp(): void
    {
        $this->orm = new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true));
        $this->orm->getAdapter()->execute(
            'CREATE TABLE platform_user_security_event (
                id CHAR(32) PRIMARY KEY, user_id VARCHAR(36) NOT NULL, tenant_id VARCHAR(64) NOT NULL,
                kind VARCHAR(32) NOT NULL, at DATETIME NOT NULL, client VARCHAR(64) NOT NULL, detail TEXT NOT NULL
            )',
        );
        $this->journal = new SecurityJournal();
        (new \ReflectionProperty($this->journal, 'orm'))->setValue($this->journal, $this->orm);
        $this->users = new TokenJournalUsers();
        $this->users->save(new PlatformUser(id: 'alice', email: 'alice@museum.test', passwordHash: 'x', tenantId: 'museum'));
        $this->tokens = new PersonalTokenJournal();
        (new \ReflectionProperty($this->tokens, 'journal'))->setValue($this->tokens, $this->journal);
        (new \ReflectionProperty($this->tokens, 'users'))->setValue($this->tokens, $this->users);
    }

    protected function tearDown(): void
    {
        $this->orm->shutdown();
    }

    #[Test]
    public function a_token_s_life_is_journaled_once_per_kind_with_its_name_and_never_its_id(): void
    {
        $issued = new TokenIssuedJournalListener();
        $used = new TokenFirstUsedJournalListener();
        $revoked = new TokenRevokedJournalListener();
        foreach ([$issued, $used, $revoked] as $listener) {
            (new \ReflectionProperty($listener, 'tokens'))->setValue($listener, $this->tokens);
        }

        $issued->handle(new MachineCredentialIssued('cred-1', 'alice', 'museum', 'claude desktop'));
        $used->handle(new MachineCredentialFirstUsed('cred-1', 'alice', 'museum', 'claude desktop'));
        $used->handle(new MachineCredentialFirstUsed('cred-1', 'alice', 'museum', 'claude desktop'));
        $revoked->handle(new MachineCredentialRevoked('cred-1', 'alice', 'museum', 'claude desktop'));
        $revoked->handle(new MachineCredentialRevoked('cred-1', 'alice', 'museum', 'claude desktop'));

        $kinds = array_map(static fn ($e): SecurityEventKind => $e->kind, $this->journal->of('alice'));
        sort($kinds);
        $expected = [SecurityEventKind::TokenIssued, SecurityEventKind::TokenFirstUsed, SecurityEventKind::TokenRevoked];
        sort($expected);
        self::assertEquals($expected, $kinds);
        foreach ($this->journal->of('alice') as $event) {
            self::assertSame(['name' => 'claude desktop'], $event->detail);
        }
        $raw = $this->orm->getAdapter()->execute('SELECT detail, client FROM platform_user_security_event')->fetchAll();
        self::assertCount(3, $raw);
        self::assertStringContainsString('claude desktop', json_encode($raw, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('cred-1', json_encode($raw, JSON_THROW_ON_ERROR));

        // A second token of the same account is its own entry.
        $issued->handle(new MachineCredentialIssued('cred-2', 'alice', 'museum', 'cli'));
        self::assertCount(4, $this->journal->of('alice'));
    }

    /** A revoke reported after the account was deleted writes back nothing its deletion erased (review, platform-user#24). */
    #[Test]
    public function a_gone_account_or_another_site_s_gets_no_entry(): void
    {
        self::assertTrue($this->tokens->record(SecurityEventKind::TokenIssued, 'cred-1', 'alice', 'museum', 'cli'));

        self::assertFalse($this->tokens->record(SecurityEventKind::TokenRevoked, 'cred-1', 'alice', 'library', 'cli'), 'the token names another site');
        $this->users->delete('alice');
        self::assertFalse($this->tokens->record(SecurityEventKind::TokenRevoked, 'cred-1', 'alice', 'museum', 'cli'), 'the account is gone');
        self::assertCount(1, $this->journal->of('alice'));
    }

    #[Test]
    public function a_credential_of_no_account_or_no_site_is_nobody_s_journal(): void
    {
        self::assertFalse($this->tokens->record(SecurityEventKind::TokenIssued, 'cred-9', null, 'museum', 'erp'));
        self::assertFalse($this->tokens->record(SecurityEventKind::TokenIssued, 'cred-9', 'alice', null, 'erp'));
        self::assertFalse($this->tokens->record(SecurityEventKind::TokenIssued, '', 'alice', 'museum', 'erp'));
        self::assertSame([], $this->journal->of('alice'));
    }
}

final class TokenJournalUsers implements PlatformUserRepositoryInterface
{
    /** @var array<string, PlatformUser> */
    private array $byId = [];

    public function findById(string $id): ?PlatformUser { return $this->byId[$id] ?? null; }
    public function findByEmail(string $email, ?string $tenantId = null): ?PlatformUser { return null; }
    public function findAll(?string $tenantId = null, bool $includeDisabled = false): array { return array_values($this->byId); }
    public function save(PlatformUser $user): void { $this->byId[$user->getId()] = $user; }
    public function update(PlatformUser $user): void { $this->byId[$user->getId()] = $user; }
    public function delete(string $id): void { unset($this->byId[$id]); }
}
