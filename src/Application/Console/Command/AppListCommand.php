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
 * The apps of the running code, as the access rule reads them (tk-app-access-console). Exits 1
 * when the catalog has a problem: two apps of one name, or a part of no app, open for nobody.
 */
#[AsCommand(name: 'app:list', description: 'Every app of this install with its ceilings; with --tenant, what that site says about each.')]
final class AppListCommand extends BaseCommand
{
    #[InjectAsReadonly]
    protected AppConsole $console;

    protected function configure(): void
    {
        $this->setName('app:list')
            ->setDescription('Every app of this install with its ceilings; with --tenant, what that site says about each.')
            ->addOption('tenant', null, InputOption::VALUE_REQUIRED, 'The site (required when the install has more than one; left out when it has one)')
            ->addOption('unknown-tenant', null, InputOption::VALUE_NONE, 'Go on when the install has no such site: one that is not there yet, or no longer')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Print one JSON object');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return $this->console->answer($output, (bool) $input->getOption('json'), fn (): array => $this->console->list(AppConsole::option($input->getOption('tenant')), (bool) $input->getOption('unknown-tenant')));
    }
}
