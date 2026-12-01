<?php

declare(strict_types=1);

namespace Kern\Companies\Console;

use Illuminate\Console\Command;
use Kern\Companies\Config\ScheduleConfig;
use Kern\Companies\Enums\SourceName;
use Kern\Companies\Scheduling\ScheduledRunner;
use Throwable;

/**
 * The one watcher (ADR 0032): the scheduled task's entry point and the manual one. It advances every
 * scheduled source the configuration enables and a runner exists for; --only=<source> runs just one. A
 * runner that fails is reported and does not stop the others, so one bad source never blocks the rest.
 */
final class RunCommand extends Command
{
    protected $signature = 'companies:run {--only= : advance only this source (e.g. elicitatie)}';

    protected $description = 'Advance the scheduled sources (the daily watcher).';

    public const TAG = 'companies.scheduled';

    public function handle(ScheduleConfig $schedule): int
    {
        $only = $this->option('only');
        $only = is_string($only) && $only !== '' ? SourceName::tryFrom($only) : null;

        $failed = false;
        $ran = 0;

        /** @var iterable<ScheduledRunner> $runners */
        $runners = $this->laravel->tagged(self::TAG);

        foreach ($runners as $runner) {
            $source = $runner->source();

            if ($only !== null ? $source !== $only : ! $schedule->runs($source)) {
                continue;
            }

            try {
                $written = $runner->runIncremental();
                $this->info("{$source->value}: {$written} record(s).");
                $ran++;
            } catch (Throwable $exception) {
                $this->error("{$source->value}: {$exception->getMessage()}");
                $failed = true;
            }
        }

        if ($ran === 0 && ! $failed) {
            $this->warn('No scheduled source to run.');
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
