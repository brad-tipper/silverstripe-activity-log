<?php

namespace BradTipper\ActivityLog\Tasks;

use BradTipper\ActivityLog\ActivityLogger;
use SilverStripe\Dev\BuildTask;
use SilverStripe\PolyExecution\PolyOutput;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

class PruneActivityLogTask extends BuildTask
{
    protected static string $commandName = 'prune-activity-log';

    protected string $title = 'Prune the activity log';

    protected static string $description = 'Deletes activity log entries older than ActivityLogger.retention_days';

    protected function execute(InputInterface $input, PolyOutput $output): int
    {
        $option = $input->getOption('days');
        if ($option !== null && !ctype_digit((string) $option)) {
            $output->writeln('--days must be a whole number');
            return Command::INVALID;
        }
        $days = (int) ($option ?? ActivityLogger::config()->get('retention_days'));
        if ($days <= 0) {
            $output->writeln('Retention is unlimited; nothing deleted.');
            return Command::SUCCESS;
        }

        $deleted = ActivityLogger::singleton()->prune($days);
        $output->writeln("Deleted {$deleted} entries older than {$days} days.");
        return Command::SUCCESS;
    }

    public function getOptions(): array
    {
        return [
            new InputOption('days', null, InputOption::VALUE_REQUIRED, 'Keep this many days instead of retention_days'),
        ];
    }
}
