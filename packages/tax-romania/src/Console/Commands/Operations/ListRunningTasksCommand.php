<?php

declare(strict_types=1);

namespace Kern\TaxRomania\Console\Commands\Operations;

use Illuminate\Console\Command;
use Kern\TaxRomania\Operations\Models\TaskRun;
use Kern\TaxRomania\Operations\Repositories\TaskRunRepository;

/**
 * The tasks running now, for a server script about to restart the workers: it fails while any is, so
 * `kern:operations:running && docker compose up -d --force-recreate queue` cannot cut an import off half-way.
 */
final class ListRunningTasksCommand extends Command
{
    protected $signature = 'kern:operations:running';

    protected $description = 'List the tasks running now; fails while any is, so a restart can wait for them.';

    public function handle(TaskRunRepository $runs): int
    {
        $running = $runs->running();

        if ($running === []) {
            $this->info('No task is running.');

            return self::SUCCESS;
        }

        $this->table(
            ['Task', 'Started (UTC)'],
            array_map(static fn (TaskRun $run): array => [$run->task_key, $run->started_at->toDateTimeString()], $running),
        );
        $this->error('Wait for these to finish before restarting the workers.');

        return self::FAILURE;
    }
}
