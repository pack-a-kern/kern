<?php

declare(strict_types=1);

use App\Workspaces\Workspace;
use Illuminate\Config\Repository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Kern\Platform\Settings\Enums\SettingGroup;
use Kern\Platform\Settings\Enums\SettingKey;
use Kern\Platform\Settings\Repositories\SettingsRepository;
use Kern\Platform\Settings\Services\InstalledSettings;
use Kern\Platform\Settings\Services\StoredSettingsOverlay;
use Symfony\Component\Process\Process;

/**
 * An installation has only the settings, AI tasks and roles of the packages it loads (ADR 0034): a
 * Companies-only one has no FX, SPV, document or legislation settings, no AI tasks, and no TaxOS roles.
 */
uses(RefreshDatabase::class);

/** @return list<SettingKey> */
function coreSettings(): array
{
    return array_values(array_filter(SettingKey::cases(), static fn (SettingKey $key): bool => ! Workspace::TaxOs->ownsConfig($key->configPath())));
}

/** This process's configuration, without anything a TaxOS package's config files define. */
function configWithoutTaxOs(): Repository
{
    $all = config()->all();

    foreach (SettingKey::cases() as $key) {
        if (Workspace::TaxOs->ownsConfig($key->configPath())) {
            Arr::forget($all, $key->configPath());
        }
    }

    return new Repository($all);
}

/** @return array{keys: list<string>, tasks: list<string>, roles: list<string>} what a process started with only these workspaces has */
function settingsBootedWith(string $workspaces): array
{
    $code = <<<'PHP'
        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        echo json_encode([
            'keys' => array_map(static fn ($key) => $key->value, $app->make(Kern\Platform\Settings\Services\InstalledSettings::class)->keys()),
            'tasks' => array_keys((array) config('ai.tasks', [])),
            'roles' => $app->make(Kern\Platform\Access\Services\AccessCatalogue::class)->roles(),
        ]);
        PHP;

    $process = new Process(['php', '-r', $code], base_path(), ['KERN_WORKSPACES' => $workspaces]);
    $process->run();
    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput() . $process->getOutput());

    /** @var array{keys: list<string>, tasks: list<string>, roles: list<string>} $booted */
    $booted = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

    return $booted;
}

it('has every setting and every AI task where TaxOS is installed', function (): void {
    expect(app(InstalledSettings::class)->keys())->toBe(SettingKey::cases());

    $booted = settingsBootedWith('taxos');

    expect($booted['keys'])->toBe(array_map(static fn (SettingKey $key): string => $key->value, SettingKey::cases()))
        ->and($booted['tasks'])->toEqualCanonicalizing(['document_read', 'statement_mapping', 'statement_classification', 'id_card', 'law_reader', 'law_second_reader'])
        ->and($booted['roles'])->toEqualCanonicalizing(['SUPER_ADMIN', 'ADMIN', 'ACCOUNTANT', 'VIEWER']);
});

it('has only the core\'s settings and roles, and no AI task, where Companies alone is installed', function (): void {
    $booted = settingsBootedWith('companies');

    expect($booted['keys'])->toBe(array_map(static fn (SettingKey $key): string => $key->value, coreSettings()))
        ->and($booted['keys'])->toContain('ai.provider', 'browser_worker.proxy_enabled', 'browser_worker.timeout_seconds', 'security.session_lifetime_minutes')
        ->and($booted['tasks'])->toBe([])
        ->and($booted['roles'])->toBe(['SUPER_ADMIN', 'ADMIN']);
});

it('lists no group left empty, and refuses to save one or a setting not installed', function (): void {
    app()->instance(InstalledSettings::class, InstalledSettings::from(configWithoutTaxOs()));
    $admin = settingsAdminUser();

    $groups = $this->actingAs($admin)->getJson('/api/v1/settings')->assertOk();

    expect(array_column((array) $groups->json('groups'), 'group'))->toEqualCanonicalizing([SettingGroup::AI->value, SettingGroup::BROWSER->value, SettingGroup::SECURITY->value])
        ->and($groups->json('known_groups'))->toEqualCanonicalizing([SettingGroup::AI->value, SettingGroup::BROWSER->value, SettingGroup::SECURITY->value]);

    $this->actingAs($admin)->putJson('/api/v1/settings/group/fx', ['settings' => ['fx.decimal_scale' => 6]])->assertNotFound();
    $this->actingAs($admin)->putJson('/api/v1/settings/group/ai', ['settings' => ['ai.extraction_max_tokens' => 4000]])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('settings.ai.extraction_max_tokens');
});

it('keeps a saved value of a package not installed, without putting it into the configuration', function (): void {
    $key = SettingKey::FX_DECIMAL_SCALE;
    $config = configWithoutTaxOs();
    app(SettingsRepository::class)->set($key, '9', null);
    StoredSettingsOverlay::forget();

    (new StoredSettingsOverlay($config, InstalledSettings::from($config)))->apply();

    expect($config->has($key->configPath()))->toBeFalse()
        ->and(app(SettingsRepository::class)->stored([$key])[$key->value]['value'] ?? null)->toBe('9');
});
