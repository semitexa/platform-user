<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Application\Console\Command;

use Semitexa\Core\Attribute\AsCommand;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Console\BaseCommand;
use Semitexa\Orm\Exception\StaleAggregateException;
use Semitexa\Platform\User\Application\Db\MySQL\Repository\PlatformUserRepository;
use Semitexa\Platform\User\Application\Service\AccountEmail;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;
use Semitexa\Platform\User\Domain\Exception\EmailChangeRefusedException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/** Change the address an account signs in with, keeping the account: its password, rights and history. */
#[AsCommand(
    name: 'user:email',
    description: 'Change the email a user signs in with (the account stays the same).',
)]
final class UserEmailCommand extends BaseCommand
{
    #[InjectAsReadonly]
    protected PlatformUserRepositoryInterface $users;

    #[InjectAsReadonly]
    protected AccountEmail $emails;

    protected function configure(): void
    {
        $this->setName('user:email')
            ->setDescription('Change the email a user signs in with (the account stays the same).')
            ->addOption('email', null, InputOption::VALUE_REQUIRED, 'The address the account has now')
            ->addOption('new', null, InputOption::VALUE_REQUIRED, 'The address it signs in with from now on')
            ->addOption('tenant', null, InputOption::VALUE_REQUIRED, 'Tenant id, when the address exists for more than one', '');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $text = static fn (string $option): string => is_string($value = $input->getOption($option)) ? trim($value) : '';
        $tenant = $text('tenant');
        $user = $this->users->findByEmail(PlatformUserRepository::normalizeEmail($text('email')), $tenant === '' ? null : $tenant);
        if ($user === null) {
            $output->writeln('<error>No single account matches that address. Pass --tenant when the same address administers more than one site.</error>');

            return Command::FAILURE;
        }

        $new = PlatformUserRepository::normalizeEmail($text('new'));
        try {
            $this->emails->change($user, $new, null, new \DateTimeImmutable());
        } catch (EmailChangeRefusedException $e) {
            $output->writeln('<error>Not changed: ' . $e->getMessage() . '</error>');

            return Command::FAILURE;
        } catch (StaleAggregateException) {
            // By id: the address asked for may be another account's by now.
            $now = $this->users->findById($user->getId());
            $output->writeln('<error>Not changed: someone changed this account (' . $user->getId() . ') meanwhile. ' . ($now === null
                ? 'It is gone.'
                : 'It signs in as ' . $now->getEmail() . ' now. Check in user:list that this address is still the same account before you run it again.') . '</error>');

            return Command::FAILURE;
        }

        $output->writeln($new === $user->getEmail()
            ? sprintf('<info>%s already has this email.</info>', $user->getEmail())
            : sprintf('<info>%s now signs in as %s. Password-reset links sent before no longer work.</info>', $user->getEmail(), $new));

        return Command::SUCCESS;
    }
}
