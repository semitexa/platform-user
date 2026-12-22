<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Application\Console\Command;

use Semitexa\Core\Attribute\AsCommand;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Console\BaseCommand;
use Semitexa\Platform\User\Application\Service\AppConsole;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Takes a grant back; it only deletes, so it works for an app no site manages any more
 * (tk-app-access-console). Revoking what was not granted changes nothing and exits 0.
 */
#[AsCommand(name: 'app:revoke', description: 'Take back an app grant of a site from an account (--user) or a group (--role).')]
final class AppRevokeCommand extends BaseCommand
{
    #[InjectAsReadonly]
    protected AppConsole $console;

    protected function configure(): void
    {
        $this->setName('app:revoke')
            ->setDescription('Take back an app grant of a site from an account (--user) or a group (--role).')
            ->addOption('tenant', null, InputOption::VALUE_REQUIRED, 'The site (required when the install has more than one; left out when it has one)')
            ->addOption('app', null, InputOption::VALUE_REQUIRED, 'The name of the app, as app:list shows it')
            ->addOption('user', null, InputOption::VALUE_REQUIRED, 'An account of that site, by its address')
            ->addOption('role', null, InputOption::VALUE_REQUIRED, 'A group: a stored role of that site, or the shared one of that name')
            ->addOption('shared', null, InputOption::VALUE_NONE, 'With --role: the shared group of that name, not the one of the site')
            ->addOption('by', null, InputOption::VALUE_REQUIRED, 'Who is calling, a-z 0-9 and -, up to 32 characters: the change is recorded as cli:<label> (cli without it)')
            ->addOption('unknown-tenant', null, InputOption::VALUE_NONE, 'Go on when the install has no such site: one that is not there yet, or no longer')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Print one JSON object');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return $this->console->answer($output, (bool) $input->getOption('json'), fn (): array => $this->console->grant(true, AppConsole::option($input->getOption('tenant')), AppConsole::option($input->getOption('app')), AppConsole::option($input->getOption('user')), AppConsole::option($input->getOption('role')), (bool) $input->getOption('shared'), AppConsole::option($input->getOption('by')), (bool) $input->getOption('unknown-tenant')));
    }
}
