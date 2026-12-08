<?php

declare(strict_types=1);

use App\Workspaces\InstalledWorkspaces;
use App\Workspaces\LoadedWorkspaces;
use App\Workspaces\Workspace;
use Illuminate\Config\Repository;
use Kern\Companies\CompaniesServiceProvider;
use Kern\TaxRomania\TaxRomaniaServiceProvider;

/**
 * `KERN_WORKSPACES` (ADR 0034 §1): read strictly, with no default, and the one-off purge load refused anywhere it
 * could put a switched-off workspace back in front of its users.
 */
function loadedFrom(mixed $installed, mixed $purging = null, bool $inPurgeCommand = true): LoadedWorkspaces
{
    return LoadedWorkspaces::read(new Repository(['workspaces' => ['installed' => $installed, 'purging' => $purging]]), $inPurgeCommand);
}

it('reads the workspaces in the order they are listed', function (): void {
    $workspaces = InstalledWorkspaces::parse(' companies , taxos ');

    expect($workspaces->workspaces)->toBe([Workspace::Companies, Workspace::TaxOs])
        ->and($workspaces->names())->toBe(['companies', 'taxos']);
});

it('refuses to guess what an installation runs', function (mixed $value, string $message): void {
    expect(fn () => InstalledWorkspaces::parse($value))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'missing' => [null, 'must list the workspaces'],
    'empty' => ['', 'must list the workspaces'],
    'blank' => ['  ', 'must list the workspaces'],
    'a boolean' => [true, 'must list the workspaces'],
    'unknown' => ['taxos,payroll', '"payroll", which is not a workspace'],
    'an empty name' => ['taxos,', '"", which is not a workspace'],
    'uppercase' => ['TAXOS', '"TAXOS", which is not a workspace'],
    'twice' => ['taxos,taxos', 'names taxos twice'],
]);

it('registers only the providers of the installed workspaces', function (): void {
    expect(loadedFrom('companies')->providers())->toBe([CompaniesServiceProvider::class])
        ->and(loadedFrom('taxos')->providers())->toContain(TaxRomaniaServiceProvider::class)
        ->not->toContain(CompaniesServiceProvider::class);
});

it('loads a switched-off workspace in the console, to purge it, without installing it', function (): void {
    $loaded = loadedFrom('companies', 'taxos');

    expect($loaded->purging)->toBe(Workspace::TaxOs)
        ->and($loaded->isLoaded(Workspace::TaxOs))->toBeTrue()
        ->and($loaded->installed->has(Workspace::TaxOs))->toBeFalse()
        ->and($loaded->providers())->toContain(TaxRomaniaServiceProvider::class);
});

it('never loads a workspace to purge it outside the purge command — not in a web process, a worker or the scheduler', function (): void {
    expect(fn () => loadedFrom('companies', 'taxos', inPurgeCommand: false))
        ->toThrow(InvalidArgumentException::class, 'for the purge command alone');
});

it('never purges a workspace that is installed', function (): void {
    expect(fn () => loadedFrom('taxos,companies', 'companies'))
        ->toThrow(InvalidArgumentException::class, 'companies is installed');
});

it('refuses a purge that names no workspace', function (mixed $purging): void {
    expect(fn () => loadedFrom('taxos', $purging))->toThrow(InvalidArgumentException::class, 'must name one workspace');
})->with(['unknown' => 'payroll', 'two' => 'taxos,companies', 'not a string' => [['taxos']]]);
