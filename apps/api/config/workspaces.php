<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Workspaces (ADR 0034)
|--------------------------------------------------------------------------
|
| What this installation runs: TaxOS, the company register, or both. Written by the installer and by
| `make workspace-on|off NAME=…`, never by the web application, and read strictly at boot
| (`App\Workspaces\InstalledWorkspaces`): no default.
|
*/

return [

    // `taxos`, `companies`, or `taxos,companies` — in the order the switcher offers them.
    'installed' => env('KERN_WORKSPACES'),

    // Set only on the one-off container `make workspace-purge` starts (`App\Workspaces\LoadedWorkspaces`).
    'purging' => env('KERN_PURGE_WORKSPACE'),

];
