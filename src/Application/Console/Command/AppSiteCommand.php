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
 * What a site says about an app: the install owner's word, and the shell is the owner's
 * (tk-app-access-console). Recorded with its actor: cli, or cli:<label> with --by.
 */
#[AsCommand(name: 'app:site', description: 'Turn an app on, off or restricted on a site (--state), or take that word back (--clear).')]
final class AppSiteCommand extends BaseCommand
{
    #[InjectAsReadonly]
    protected AppConsole $console;

    protected function configure(): void
    {
        $this->setName('app:site')
            ->setDescription('Turn an app on, off or restricted on a site (--state), or take that word back (--clear).')
            ->addOption('tenant', null, InputOption::VALUE_REQUIRED, 'The site (required when the install has more than one; left out when it has one)')
            ->addOption('app', null, InputOption::VALUE_REQUIRED, 'The name of the app, as app:list shows it')
            ->addOption('state', null, InputOption::VALUE_REQUIRED, 'on, off or restricted')
            ->addOption('clear', null, InputOption::VALUE_NONE, 'Take the word of the site back: the module rule decides again')
            ->addOption('by', null, InputOption::VALUE_REQUIRED, 'Who is calling, a-z 0-9 and -, up to 32 characters: the change is recorded as cli:<label> (cli without it)')
            ->addOption('unknown-tenant', null, InputOption::VALUE_NONE, 'Go on when the install has no such site: one that is not there yet, or no longer')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Print one JSON object');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return $this->console->answer($output, (bool) $input->getOption('json'), fn (): array => $this->console->setState(AppConsole::option($input->getOption('tenant')), AppConsole::option($input->getOption('app')), AppConsole::option($input->getOption('state')), (bool) $input->getOption('clear'), AppConsole::option($input->getOption('by')), (bool) $input->getOption('unknown-tenant')));
    }
}
