<?php

declare(strict_types=1);

namespace App\Companies;

use App\Workspaces\RemoveWorkspaceTraces;
use Kern\Companies\CompaniesModule;
use Kern\Companies\Events\ModulePurged;

/**
 * After `companies:purge` has removed the module's own tables and files, what it left in this installation's
 * tables goes too: its two permissions and its tasks' history (`RemoveWorkspaceTraces`).
 */
final readonly class RemovePurgedModuleTraces
{
    public function __construct(private RemoveWorkspaceTraces $traces)
    {
    }

    public function handle(ModulePurged $event): void
    {
        $this->traces->remove([CompaniesModule::PERMISSION_VIEW, CompaniesModule::PERMISSION_MANAGE], CompaniesTasks::all());
    }
}
