<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Workspaces\LoadedWorkspaces;
use App\Workspaces\TaxOsPurge;
use App\Workspaces\Workspace;
use Illuminate\Console\Command;

/**
 * `kern:workspace:purge {workspace}` — a switched-off workspace and everything it holds, deleted (ADR 0034 §3).
 *
 * Run by `make workspace-purge NAME=…` alone, in a one-off container as the database owner, with
 * `KERN_PURGE_WORKSPACE` naming the workspace: its packages are loaded there and nowhere else, so its migrations,
 * configuration and models are at hand while no web, queue or scheduler process runs any of it. Anywhere else the
 * command refuses — a workspace that is installed is never purged under its users (`LoadedWorkspaces`).
 *
 * The register keeps its own purge (`companies:purge`), which this calls. TaxOS's is `TaxOsPurge`.
 */
final class PurgeWorkspaceCommand extends Command
{
    protected $signature = LoadedWorkspaces::PURGE_COMMAND . '
        {workspace : taxos or companies}
        {--check : Report what would be deleted; delete nothing}
        {--confirmed : The operator has already typed the confirmation (make workspace-purge asks it)}';

    protected $description = 'Delete a switched-off workspace: its tables, its files, its permissions, its tasks\' history. Irreversible.';

    public function handle(LoadedWorkspaces $loaded): int
    {
        $name = $this->argument('workspace');
        $workspace = is_string($name) ? Workspace::tryFrom($name) : null;

        if ($workspace === null) {
            $this->error('Name a workspace: taxos or companies.');

            return self::FAILURE;
        }

        if ($loaded->purging !== $workspace) {
            $this->error("Run this as make workspace-purge NAME={$workspace->value}: {$workspace->value} must be switched off, and is loaded for its purge in a container of its own.");

            return self::FAILURE;
        }

        if ($workspace === Workspace::Companies) {
            return $this->call('companies:purge', array_filter([
                '--check' => (bool) $this->option('check'),
                '--confirmed' => (bool) $this->option('confirmed'),
            ]));
        }

        $purge = $this->laravel->make(TaxOsPurge::class);

        if ($this->option('check')) {
            $this->table(['What', 'Deleted'], $purge->report());

            return self::SUCCESS;
        }

        $confirmation = "delete {$workspace->value}";

        if (! $this->option('confirmed') && $this->ask("Type \"{$confirmation}\" to delete every table, row and file of {$workspace->value}") !== $confirmation) {
            $this->warn('Not confirmed. Nothing was deleted.');

            return self::FAILURE;
        }

        foreach ($purge->purge() as $line) {
            $this->info($line);
        }

        $this->info("{$workspace->value} is removed. make workspace-on NAME={$workspace->value} would start it again from nothing.");

        return self::SUCCESS;
    }
}
