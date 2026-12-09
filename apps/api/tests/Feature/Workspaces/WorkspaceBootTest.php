<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

/**
 * Each workspace on its own, and both, booted for real (ADR 0034 §4).
 *
 * A test process boots with every workspace installed (phpunit.xml), so what an installation without one looks
 * like can only be seen from a process started without it: the routes it serves, asked of `artisan` with
 * `KERN_WORKSPACES` set otherwise.
 */
function artisanWith(string $workspaces, string ...$arguments): Process
{
    $process = new Process(['php', 'artisan', ...$arguments], base_path(), ['KERN_WORKSPACES' => $workspaces]);
    $process->run();

    return $process;
}

/** @return list<string> */
function urisWith(string $workspaces): array
{
    $process = artisanWith($workspaces, 'route:list', '--json');
    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput() . $process->getOutput());

    /** @var list<array{uri: string}> $routes */
    $routes = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

    return array_map(static fn (array $route): string => $route['uri'], $routes);
}

/** @param list<string> $uris */
function servesAny(array $uris, string $pattern): bool
{
    return preg_grep($pattern, $uris) !== [];
}

it('serves only TaxOS where TaxOS alone is installed', function (): void {
    $uris = urisWith('taxos');

    expect(servesAny($uris, '#^dashboard$#'))->toBeTrue()
        ->and(servesAny($uris, '#^api/v1/subjects/#'))->toBeTrue()
        ->and(servesAny($uris, '#companies#'))->toBeFalse()
        ->and(servesAny($uris, '#^api/v1/data/#'))->toBeFalse();
});

it('serves only the company register where it alone is installed', function (): void {
    $uris = urisWith('companies');

    expect(servesAny($uris, '#^companies#'))->toBeTrue()
        ->and(servesAny($uris, '#^api/v1/data/#'))->toBeTrue()
        ->and(servesAny($uris, '#^(dashboard|documents|wallet|taxes|legislation|spv|taxpayers)#'))->toBeFalse()
        ->and(servesAny($uris, '#^api/v1/(subjects|fiscal-parameters|legislation|settings/platform-data)#'))->toBeFalse();
});

it('serves the shared pages whatever the installation runs', function (string $workspaces): void {
    $uris = urisWith($workspaces);

    foreach (['account', 'audit', 'admin/settings', 'admin/jobs', 'admin/tasks'] as $page) {
        expect($uris)->toContain($page);
    }
})->with(['taxos', 'companies', 'taxos,companies']);

it('administers people only where TaxOS is installed: a register alone has its operator and its API keys', function (string $workspaces, bool $administers): void {
    $uris = urisWith($workspaces);

    foreach (['admin/users', 'api/v1/admin/users', 'api/v1/admin/access', 'api/v1/admin/users/{user}/roles', 'api/v1/admin/users/{user}/impersonate'] as $uri) {
        expect(in_array($uri, $uris, true))->toBe($administers, $uri);
    }

    // Stopping an impersonation is not administering anyone: whoever is being impersonated must be able to.
    expect($uris)->toContain('api/v1/admin/impersonation/stop');
})->with([['taxos', true], ['taxos,companies', true], ['companies', false]]);

it('does not start without KERN_WORKSPACES', function (): void {
    $process = artisanWith('', 'about');

    expect($process->isSuccessful())->toBeFalse()
        ->and($process->getErrorOutput() . $process->getOutput())->toContain('KERN_WORKSPACES must list');
});
