<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Application\Console\Command;

use Semitexa\Core\Attribute\AsCommand;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Console\BaseCommand;
use Semitexa\Platform\User\Application\Service\AccountUsage;
use Semitexa\Platform\User\Domain\Enum\UsagePeriod;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The operator's view of usage: every account of every site, per metric,
 * for one period (AccountUsage::report()).
 */
#[AsCommand(name: 'usage:show', description: 'Usage per account and metric for a period (day, month or all), across every site.')]
final class UsageShowCommand extends BaseCommand
{
    #[InjectAsReadonly]
    protected AccountUsage $usage;

    protected function configure(): void
    {
        $this->setName('usage:show')
            ->setDescription('Usage per account and metric for a period (day, month or all), across every site.')
            ->addOption('period', null, InputOption::VALUE_REQUIRED, 'day, month or all', 'month')
            ->addOption('metric', null, InputOption::VALUE_REQUIRED, 'Only this metric')
            ->addOption('at', null, InputOption::VALUE_REQUIRED, 'A moment inside the period to read, such as 2026-11-15 (UTC); now by default')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Print JSON');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $periodOption = $input->getOption('period');
        $period = is_string($periodOption) ? UsagePeriod::tryFrom($periodOption) : null;
        if ($period === null) {
            $output->writeln('<error>--period is day, month or all.</error>');

            return Command::INVALID;
        }
        $metric = $input->getOption('metric');
        $metric = is_string($metric) && $metric !== '' ? $metric : null;
        $atOption = $input->getOption('at');
        $at = null;
        if (is_string($atOption) && $atOption !== '') {
            $at = \DateTimeImmutable::createFromFormat('!Y-m-d', $atOption, new \DateTimeZone('UTC'));
            // 2026-02-30 parses as 2 March with a warning: a day that does not exist is refused.
            if ($at === false || $at->format('Y-m-d') !== $atOption) {
                $output->writeln('<error>--at is a date, such as 2026-11-15.</error>');

                return Command::INVALID;
            }
        }

        try {
            $rows = $this->usage->report($period, $metric, $at);
        } catch (\InvalidArgumentException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return Command::INVALID;
        }

        if ((bool) $input->getOption('json')) {
            $output->writeln(json_encode(['period' => $period->value, 'rows' => $rows], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);

            return Command::SUCCESS;
        }
        if ($rows === []) {
            $output->writeln('No usage recorded for this period.');

            return Command::SUCCESS;
        }
        foreach ($rows as $row) {
            $output->writeln(sprintf('%-30s %-38s %d', $row['metric'], $row['account'], $row['used']));
        }

        return Command::SUCCESS;
    }
}
