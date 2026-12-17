<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Auth\Event\MachineCredentialFirstUsed;
use Semitexa\Core\Auth\Event\MachineCredentialIssued;
use Semitexa\Core\Auth\Event\MachineCredentialRevoked;
use Semitexa\Orm\Application\Service\Uuid7;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\OrmManager;
use Semitexa\Platform\User\Application\Service\PersonalTokenJournal;
use Semitexa\Platform\User\Application\Service\SecurityJournal;
use Semitexa\Platform\User\Application\Service\TokenFirstUsedJournalListener;
use Semitexa\Platform\User\Application\Service\TokenIssuedJournalListener;
use Semitexa\Platform\User\Application\Service\TokenRevokedJournalListener;
use Semitexa\Platform\User\Domain\Enum\SecurityEventKind;

/**
 * A personal access token's issue, first use and revoke land in its account's journal once
 * each, however often the credential store reports them (tk-osbase-mcp-acts-as-member).
 */
final class PersonalTokenJournalTest extends TestCase
{
    private const ALICE = '0193b1f4-0000-7000-8000-00000000a11c';

    private OrmManager $orm;
    private SecurityJournal $journal;
    private PersonalTokenJournal $tokens;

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
        // Only the two columns the journal's account check reads.
        // BINARY(16) ids, as platform_user keeps them: a text id would match no row (review, platform-user#24).
        $this->orm->getAdapter()->execute('CREATE TABLE platform_user (id BLOB PRIMARY KEY, tenant_id VARCHAR(64) NOT NULL)');
        $this->orm->getAdapter()->execute('INSERT INTO platform_user (id, tenant_id) VALUES (:id, :site)', ['id' => Uuid7::toBytes(self::ALICE), 'site' => 'museum']);
        $this->tokens = new PersonalTokenJournal();
        (new \ReflectionProperty($this->tokens, 'journal'))->setValue($this->tokens, $this->journal);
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

        $issued->handle(new MachineCredentialIssued('cred-1', self::ALICE, 'museum', 'claude desktop'));
        $used->handle(new MachineCredentialFirstUsed('cred-1', self::ALICE, 'museum', 'claude desktop'));
        $used->handle(new MachineCredentialFirstUsed('cred-1', self::ALICE, 'museum', 'claude desktop'));
        $revoked->handle(new MachineCredentialRevoked('cred-1', self::ALICE, 'museum', 'claude desktop'));
        $revoked->handle(new MachineCredentialRevoked('cred-1', self::ALICE, 'museum', 'claude desktop'));

        $kinds = array_map(static fn ($e): SecurityEventKind => $e->kind, $this->journal->of(self::ALICE));
        sort($kinds);
        $expected = [SecurityEventKind::TokenIssued, SecurityEventKind::TokenFirstUsed, SecurityEventKind::TokenRevoked];
        sort($expected);
        self::assertEquals($expected, $kinds);
        foreach ($this->journal->of(self::ALICE) as $event) {
            self::assertSame(['name' => 'claude desktop'], $event->detail);
        }
        $raw = $this->orm->getAdapter()->execute('SELECT detail, client FROM platform_user_security_event')->fetchAll();
        self::assertCount(3, $raw);
        self::assertStringContainsString('claude desktop', json_encode($raw, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('cred-1', json_encode($raw, JSON_THROW_ON_ERROR));

        // A second token of the same account is its own entry.
        $issued->handle(new MachineCredentialIssued('cred-2', self::ALICE, 'museum', 'cli'));
        self::assertCount(4, $this->journal->of(self::ALICE));
    }

    /** A revoke reported after the account was deleted writes back nothing its deletion erased (review, platform-user#24). */
    #[Test]
    public function a_gone_account_or_another_site_s_gets_no_entry(): void
    {
        self::assertTrue($this->tokens->record(SecurityEventKind::TokenIssued, 'cred-1', self::ALICE, 'museum', 'cli'));

        self::assertFalse($this->tokens->record(SecurityEventKind::TokenRevoked, 'cred-1', self::ALICE, 'library', 'cli'), 'the token names another site');
        $this->orm->getAdapter()->execute('DELETE FROM platform_user WHERE id = :id', ['id' => Uuid7::toBytes(self::ALICE)]);
        self::assertFalse($this->tokens->record(SecurityEventKind::TokenRevoked, 'cred-1', self::ALICE, 'museum', 'cli'), 'the account is gone');
        self::assertCount(1, $this->journal->of(self::ALICE));
    }

    #[Test]
    public function a_credential_of_no_account_or_no_site_is_nobody_s_journal(): void
    {
        self::assertFalse($this->tokens->record(SecurityEventKind::TokenIssued, 'cred-9', null, 'museum', 'erp'));
        self::assertFalse($this->tokens->record(SecurityEventKind::TokenIssued, 'cred-9', self::ALICE, null, 'erp'));
        self::assertFalse($this->tokens->record(SecurityEventKind::TokenIssued, '', self::ALICE, 'museum', 'erp'));
        self::assertSame([], $this->journal->of(self::ALICE));
    }
}
