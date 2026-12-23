<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Application\Console\Command;

use Semitexa\Core\Attribute\AsCommand;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Console\BaseCommand;
use Semitexa\Platform\User\Application\Db\MySQL\Repository\PlatformUserRepository;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;
use Semitexa\Platform\User\Application\Service\ActingAsUser;
use Semitexa\Platform\User\Application\Service\SecurityJournal;
use Semitexa\Platform\User\Application\Service\SignInRegistry;
use Semitexa\Platform\User\Domain\Enum\SecurityEventKind;
use Semitexa\Platform\User\Domain\Enum\UserStatus;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Revoke (or restore) access without losing who did what: the row stays, so the
 * audit trail still resolves to a name.
 */
#[AsCommand(
    name: 'user:disable',
    description: 'Disable a user account (--enable restores it).',
)]
final class UserDisableCommand extends BaseCommand
{
    #[InjectAsReadonly]
    protected PlatformUserRepositoryInterface $users;

    /** Unset where the command is built by hand (tests): no session is ended, nothing journaled. */
    #[InjectAsReadonly]
    protected SignInRegistry $signIns;

    #[InjectAsReadonly]
    protected SecurityJournal $journal;

    /** Unset where the command is built by hand (tests), like the registry. */
    #[InjectAsReadonly]
    protected ActingAsUser $acting;

    protected function configure(): void
    {
        $this->setName('user:disable')
            ->setDescription('Disable a user account (--enable restores it).')
            ->addOption('email', null, InputOption::VALUE_REQUIRED, 'Whose access to change')
            ->addOption('tenant', null, InputOption::VALUE_REQUIRED, 'Tenant id, when the address exists for more than one', '')
            ->addOption('enable', null, InputOption::VALUE_NONE, 'Restore access instead of revoking it');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $email = PlatformUserRepository::normalizeEmail((string) $input->getOption('email'));
        $tenant = (string) $input->getOption('tenant');

        $user = $this->users->findByEmail($email, $tenant === '' ? null : $tenant);
        if ($user === null) {
            $output->writeln('<error>No single account matches that address. Pass --tenant when the same address administers more than one site.</error>');

            return Command::FAILURE;
        }

        $enable = (bool) $input->getOption('enable');
        // Already active: its sessions are live ones, not leftovers of a disable.
        if ($enable && $user->getStatus() === UserStatus::Active) {
            $output->writeln(sprintf('<info>%s is already active.</info>', $user->getEmail()));

            return Command::SUCCESS;
        }
        // A disable whose sweep failed, or that died after the status write,
        // left sessions open; the status refused them, and enabling would let
        // them back. They end first, or access is not restored.
        if ($enable && ($failed = $this->endSessions($user->getId(), new \DateTimeImmutable())['failed']) !== null) {
            $output->writeln('<error>Not enabled: its earlier sessions could not be ended (' . $failed . '). Run it again.</error>');

            return Command::FAILURE;
        }
        $this->users->update($user->withStatus($enable ? UserStatus::Active : UserStatus::Disabled));
        if (!$enable) {
            // Out at once, not at the session's next status read; the journal
            // says it happened, never who did it.
            $now = new \DateTimeImmutable();
            ['ended' => $ended, 'failed' => $failed] = $this->endSessions($user->getId(), $now);
            if ($failed !== null) {
                // The account is disabled all the same: a disabled status refuses every session.
                $output->writeln('<comment>Its sessions could not all be ended now (' . $failed . '); its status refuses them.</comment>');
            }
            if (isset($this->journal)) {
                $this->journal->record($user->getId(), $user->getTenantId(), SecurityEventKind::Disabled, '', $now, ['sessions_ended' => $ended]);
            }
        }

        $output->writeln(sprintf(
            '<info>%s is now %s.</info>',
            $user->getEmail(),
            $enable ? 'active' : 'disabled',
        ));

        return Command::SUCCESS;
    }

    /**
     * The account's own sessions and every owner acting as it, each whether or not the other could be ended.
     *
     * @return array{ended: int, failed: ?string} how many of its own ended, and why not all did
     */
    private function endSessions(string $userId, \DateTimeImmutable $now): array
    {
        $ended = 0;
        $failed = null;
        try {
            $ended = isset($this->signIns) ? $this->signIns->endAll($userId, SignInRegistry::ENDED_DISABLED, $now) : 0;
        } catch (\Throwable $e) {
            $failed = $e->getMessage();
        }
        try {
            if (isset($this->acting)) {
                $this->acting->endAllAs($userId, ActingAsUser::ENDED_DISABLED, $now);
            }
        } catch (\Throwable $e) {
            $failed ??= $e->getMessage();
        }

        return ['ended' => $ended, 'failed' => $failed];
    }
}
