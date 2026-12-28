<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Application\Console\Command;

use Semitexa\Core\Attribute\AsCommand;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Console\BaseCommand;
use Semitexa\Platform\User\Application\Db\MySQL\Repository\PlatformUserRepository;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;
use Semitexa\Platform\User\Application\Service\AccountEmail;
use Semitexa\Platform\User\Application\Service\DisabledAccount;
use Semitexa\Platform\User\Domain\Enum\AccountRefusal;
use Semitexa\Platform\User\Domain\Enum\UserStatus;
use Semitexa\Platform\User\Domain\Exception\EmailChangeRefusedException;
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

    #[InjectAsReadonly]
    protected DisabledAccount $disabled;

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
        if ($enable) {
            try {
                $this->disabled->beforeLettingIn($user, new \DateTimeImmutable());
            } catch (\Throwable $e) {
                $output->writeln('<error>Not enabled: what it had before it was disabled could not all be ended (' . $e->getMessage() . '). Run it again.</error>');

                return Command::FAILURE;
            }
        }
        $changed = $user->withStatus($enable ? UserStatus::Active : UserStatus::Disabled);
        try {
            if ($enable && AccountEmail::holder($this->users, $changed) !== null) {
                throw new EmailChangeRefusedException(AccountRefusal::EmailTaken);
            }
            $this->users->update($changed);
        } catch (EmailChangeRefusedException $e) {
            $output->writeln('<error>Not enabled: ' . $e->getMessage() . ' Give one of the two another address first (user:email).</error>');

            return Command::FAILURE;
        }
        if (!$enable) {
            try {
                $this->disabled->switchedOff($user, new \DateTimeImmutable(), AccountEmail::BY_CONSOLE);
            } catch (\Throwable $e) {
                // The account is disabled all the same.
                $output->writeln('<comment>What it had could not all be ended now (' . $e->getMessage() . '); its status refuses it, and --enable tries again first.</comment>');
            }
        }

        $output->writeln(sprintf(
            '<info>%s is now %s.</info>',
            $user->getEmail(),
            $enable ? 'active' : 'disabled',
        ));

        return Command::SUCCESS;
    }
}
