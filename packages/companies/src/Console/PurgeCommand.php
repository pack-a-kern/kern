<?php

declare(strict_types=1);

namespace Kern\Companies\Console;

use Illuminate\Console\Command;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Filesystem\Filesystem;
use Kern\Companies\CompaniesModule;
use Kern\Companies\CompaniesServiceProvider;
use Kern\Companies\Config\CompaniesConfig;
use Kern\Companies\Contracts\ObjectStore;
use Kern\Companies\Enums\RunStatus;
use Kern\Companies\Events\ModulePurged;
use Kern\Companies\Models\Company;
use Kern\Companies\Models\CompanyFinancial;
use Kern\Companies\Models\SeapContract;
use Kern\Companies\Models\SeapDirectAcquisition;
use Kern\Companies\Models\SourceRun;

/**
 * Removes the module and everything it holds (ADR 0033 §3) — `make workspace-purge NAME=companies` calls it twice (through `kern:workspace:purge`):
 *
 *  - `--check`, in the running application: what would be deleted, and a refusal while an import is running;
 *  - then, once the operator has typed the confirmation and the module is switched off, with `--confirmed` in
 *    the `migrate` service, the one connection allowed to drop a table.
 *
 * The tables go through their own migrations (each `down()`), so their rows in `migrations` go with them and a
 * later `make workspace-on NAME=companies` starts from nothing. Only this package's migrations are reset, whatever else has run.
 */
final class PurgeCommand extends Command
{
    public const string CONFIRMATION = 'delete companies';

    protected $signature = 'companies:purge
        {--check : Report what would be deleted, and refuse while an import is running; delete nothing}
        {--confirmed : The operator has already typed the confirmation (make workspace-purge asks it)}';

    protected $description = 'Delete the companies module: its tables, its migrations, its evidence files. Irreversible.';

    public function handle(
        CompaniesModule $module,
        DatabaseManager $db,
        Migrator $migrator,
        ObjectStore $evidence,
        CompaniesConfig $config,
        Filesystem $files,
        Dispatcher $events,
    ): int {
        if ($this->option('check')) {
            return $this->check($module, $db);
        }

        if ($module->enabled) {
            $this->error('The module is on. Switch it off first (make workspace-off NAME=companies): nothing may write while it is removed.');

            return self::FAILURE;
        }

        if (! $this->option('confirmed') && $this->ask('Type "' . self::CONFIRMATION . '" to delete every table, row and evidence file of the companies module') !== self::CONFIRMATION) {
            $this->warn('Not confirmed. Nothing was deleted.');

            return self::FAILURE;
        }

        $schema = $db->connection()->getSchemaBuilder();
        $before = $schema->getTableListing(schemaQualified: false);
        $reset = $migrator->repositoryExists() ? $migrator->reset([CompaniesServiceProvider::MIGRATIONS]) : [];
        $dropped = array_values(array_diff($before, $schema->getTableListing(schemaQualified: false)));
        $this->info(sprintf('%d migration(s) reset, %d table(s) dropped.', count($reset), count($dropped)));

        $objects = $evidence->deleteAll();
        $this->info("{$objects} evidence file(s) deleted.");

        $downloads = $config->storage->downloadPath($this->laravel->storagePath());

        if ($files->isDirectory($downloads)) {
            $files->deleteDirectory($downloads);
            $this->info("Download folder {$downloads} deleted.");
        }

        $events->dispatch(new ModulePurged($dropped, $objects));
        $this->info('The companies module is removed. make workspace-on NAME=companies would start it again from nothing.');

        return self::SUCCESS;
    }

    private function check(CompaniesModule $module, DatabaseManager $db): int
    {
        $schema = $db->connection()->getSchemaBuilder();

        if (! $schema->hasTable((new SourceRun())->getTable())) {
            $this->info('The companies tables do not exist: there is no data to delete, only files if any were kept.');

            return self::SUCCESS;
        }

        // Off, no worker can be running an import — the commands are not registered — so a run still marked as
        // running was cut off and holds nothing up.
        $running = $module->enabled ? SourceRun::query()->where('status', RunStatus::Running)->get(['source', 'started_at']) : collect();

        foreach ($running as $run) {
            $this->error("An import is running: {$run->source}, started {$run->started_at?->toDateTimeString()} UTC.");
        }

        if ($running->isNotEmpty()) {
            $this->line('Wait for it to finish, or switch the module off first (make workspace-off NAME=companies), which stops it.');

            return self::FAILURE;
        }

        $this->table(['What', 'Rows'], [
            ['Companies', Company::query()->count()],
            ['Financial statements (company × year)', CompanyFinancial::query()->count()],
            ['Public contracts', SeapContract::query()->count()],
            ['Direct acquisitions', SeapDirectAcquisition::query()->count()],
            ['Import runs (each with its evidence file)', SourceRun::query()->count()],
        ]);

        return self::SUCCESS;
    }
}
