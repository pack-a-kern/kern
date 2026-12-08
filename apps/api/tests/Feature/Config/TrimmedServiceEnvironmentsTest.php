<?php

declare(strict_types=1);

/**
 * A service that boots the application on a trimmed environment still gets every variable the boot refuses
 * to go without.
 *
 * `reverb` takes `env_file: []` and names the few variables it needs (compose.yaml), because it is the one PHP
 * process the internet reaches directly. A variable read strictly at boot and missing from that list does not
 * fail a test, a build or a deploy: the container crash-loops, and the browsers' live updates fail with
 * nothing but a WebSocket error. That is how `COMPANIES_ENABLED` (`CompaniesModule::read()`), now
 * `KERN_WORKSPACES`, first shipped.
 *
 * The file is read where it is: in CI the whole repository is checked out; inside the dev container only
 * `apps/api` is mounted, so there the test says it cannot look rather than passing on nothing.
 */
const BOOT_REQUIRED_VARIABLES = ['KERN_WORKSPACES'];

it('gives every trimmed-environment service the variables the boot requires', function (): void {
    $file = base_path('../../compose.yaml');

    if (! is_file($file)) {
        $this->markTestSkipped('compose.yaml is not visible here (only apps/api is mounted); CI checks it.');
    }

    $compose = (string) file_get_contents($file);

    // Each top-level service: two-space indented name, up to the next one.
    preg_match_all('/^  ([a-z][a-z0-9-]*):\n(.*?)(?=^  [a-z][a-z0-9-]*:\n|^\S|\z)/ms', $compose, $services, PREG_SET_ORDER);

    $trimmed = array_filter($services, static fn (array $service): bool => str_contains($service[2], 'env_file: []'));

    expect($trimmed)->not->toBeEmpty();

    $missing = [];

    foreach ($trimmed as [, $name, $body]) {
        foreach (BOOT_REQUIRED_VARIABLES as $variable) {
            if (preg_match('/^\s+- ' . $variable . '(=|$)/m', $body) !== 1) {
                $missing[] = "{$name}: {$variable}";
            }
        }
    }

    expect($missing)->toBe([]);
});
