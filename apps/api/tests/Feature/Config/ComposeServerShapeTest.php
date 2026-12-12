<?php

declare(strict_types=1);

namespace Tests\Feature\Config\ComposeServerShapeTest;

/**
 * What the server's compose files must keep, read as text: the files are not mounted in the development container,
 * so this skips there and runs in CI, like the other compose checks.
 */
function composeFile(string $name): ?string
{
    $file = base_path("../../{$name}");

    return is_file($file) ? (string) file_get_contents($file) : null;
}

it('names the PHP containers that import, so a recreated one still knows its own leftover downloads', function (): void {
    // BulkFetch names a download after the machine that made it; with the container id for a name, a recreate made
    // every leftover a stranger's, kept for a day — 700 MB of a killed import's firm register.
    $compose = composeFile('compose.yaml');

    if ($compose === null) {
        $this->markTestSkipped('compose.yaml is not visible here (only apps/api is mounted); CI checks it.');
    }

    foreach (['app', 'queue', 'scheduler'] as $service) {
        expect(preg_match("/^  {$service}:\\n(?:    .*\\n)*?    hostname: {$service}\\n/m", $compose))
            ->toBe(1, "{$service} has no fixed hostname");
    }
});

it('takes the database\'s limits from the environment, so Companies can raise them on a server', function (): void {
    // Only the development overlay had room for the companies register; servers ran it in 1 GB.
    $postgres = composeFile('compose.services/postgres.yaml');

    if ($postgres === null) {
        $this->markTestSkipped('compose.services/postgres.yaml is not visible here (only apps/api is mounted); CI checks it.');
    }

    expect($postgres)->toContain('memory: ${POSTGRES_MEMORY_LIMIT:-1024M}')
        ->and($postgres)->toContain('cpus: "${POSTGRES_CPUS:-2.00}"');
});
