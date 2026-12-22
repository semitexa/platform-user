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
 * Reads only: the states and grants a site keeps, and for a named account the answer of the same
 * rule every door asks (tk-app-access-console). That answer is the site's word; a role's ceilings
 * still apply where the app is opened.
 */
#[AsCommand(name: 'app:access', description: 'Who has an app on a site and why: the state of the site, its grants, and what the rule answers --user.')]
final class AppAccessCommand extends BaseCommand
{
    #[InjectAsReadonly]
    protected AppConsole $console;

    protected function configure(): void
    {
        $this->setName('app:access')
            ->setDescription('Who has an app on a site and why: the state of the site, its grants, and what the rule answers --user.')
            ->addOption('tenant', null, InputOption::VALUE_REQUIRED, 'The site (required when the install has more than one; left out when it has one)')
            ->addOption('app', null, InputOption::VALUE_REQUIRED, 'Only this app')
            ->addOption('user', null, InputOption::VALUE_REQUIRED, 'Also say what the rule answers this account of the site, by its address')
            ->addOption('events', null, InputOption::VALUE_REQUIRED, 'Also show the last N changes (1 to 500)')
            ->addOption('unknown-tenant', null, InputOption::VALUE_NONE, 'Go on when the install has no such site: one that is not there yet, or no longer')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Print one JSON object');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return $this->console->answer($output, (bool) $input->getOption('json'), fn (): array => $this->console->access(AppConsole::option($input->getOption('tenant')), AppConsole::option($input->getOption('app')), AppConsole::option($input->getOption('user')), AppConsole::option($input->getOption('events')), (bool) $input->getOption('unknown-tenant')));
    }
}
