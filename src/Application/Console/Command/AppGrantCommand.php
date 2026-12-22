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
 * A grant opens a restricted app to an account or a group of that site; it never lifts a role's
 * ceiling (tk-app-access-console). Granting what is granted already changes nothing and exits 0.
 */
#[AsCommand(name: 'app:grant', description: 'Grant an app of a site to an account (--user) or a group (--role).')]
final class AppGrantCommand extends BaseCommand
{
    #[InjectAsReadonly]
    protected AppConsole $console;

    protected function configure(): void
    {
        $this->setName('app:grant')
            ->setDescription('Grant an app of a site to an account (--user) or a group (--role).')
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
        return $this->console->answer($output, (bool) $input->getOption('json'), fn (): array => $this->console->grant(false, AppConsole::option($input->getOption('tenant')), AppConsole::option($input->getOption('app')), AppConsole::option($input->getOption('user')), AppConsole::option($input->getOption('role')), (bool) $input->getOption('shared'), AppConsole::option($input->getOption('by')), (bool) $input->getOption('unknown-tenant')));
    }
}
