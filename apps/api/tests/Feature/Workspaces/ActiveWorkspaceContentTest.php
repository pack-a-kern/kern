<?php

declare(strict_types=1);

use App\Workspaces\ActiveWorkspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Kern\Platform\Identity\Models\User;
use Kern\Platform\Settings\Enums\SettingGroup;
use Tests\TestCase;

/**
 * With both workspaces installed, each shows only its own and the core's (ADR 0034 §5): in the register no notice
 * switch, setting or AI task of TaxOS's, and a change to one is refused there. All of it still applies — this is
 * what a person is shown and may change where they are.
 */
uses(RefreshDatabase::class);

function bothWorkspacesAdmin(): User
{
    $admin = settingsAdminUser();
    $admin->assignRole('SUPER_ADMIN');

    return $admin;
}

/** @return list<string> the `$column` of each row under `$field` that `$uri` answers in `$workspace` */
function shownIn(TestCase $test, string $workspace, string $uri, string $field, string $column = 'key'): array
{
    $response = $test->actingAs(bothWorkspacesAdmin())->withSession([ActiveWorkspace::SESSION_KEY => $workspace])->getJson($uri)->assertOk();

    return array_column((array) $response->json($field), $column);
}

it('lists TaxOS\'s notice switches in TaxOS and none in the register, refusing a change to one there', function (): void {
    expect(shownIn($this, 'taxos', '/api/v1/notifications/preferences', 'types'))->toContain('deposit-maturity')
        ->and(shownIn($this, 'companies', '/api/v1/notifications/preferences', 'types'))->not->toContain('deposit-maturity');

    $this->actingAs(bothWorkspacesAdmin())->withSession([ActiveWorkspace::SESSION_KEY => 'companies'])
        ->patchJson('/api/v1/notifications/preferences', ['type' => 'deposit-maturity', 'enabled' => false])
        ->assertUnprocessable();
});

it('shows TaxOS\'s settings in TaxOS and only the core\'s in the register, refusing a change to one there', function (): void {
    expect(shownIn($this, 'taxos', '/api/v1/settings', 'groups', 'group'))->toContain(SettingGroup::FX->value, SettingGroup::SPV->value, SettingGroup::DOCUMENTS->value)
        ->and(shownIn($this, 'companies', '/api/v1/settings', 'groups', 'group'))
        ->toEqualCanonicalizing([SettingGroup::AI->value, SettingGroup::BROWSER->value, SettingGroup::SECURITY->value]);

    $inRegister = $this->actingAs(bothWorkspacesAdmin())->withSession([ActiveWorkspace::SESSION_KEY => 'companies']);
    $inRegister->putJson('/api/v1/settings/group/fx', ['settings' => ['fx.decimal_scale' => 6]])->assertNotFound();
    $inRegister->putJson('/api/v1/settings/group/ai', ['settings' => ['ai.extraction_max_tokens' => 4000]])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('settings.ai.extraction_max_tokens');
});

it('lists TaxOS\'s AI tasks in TaxOS and none in the register', function (): void {
    expect(shownIn($this, 'taxos', '/api/v1/settings/ai/task-models', 'tasks', 'id'))->toContain('document_read', 'id_card', 'law_reader')
        ->and(shownIn($this, 'companies', '/api/v1/settings/ai/task-models', 'tasks', 'id'))->toBe([]);
});

it('lists every role and permission group of TaxOS where its people are administered', function (): void {
    $catalogue = (array) $this->actingAs(bothWorkspacesAdmin())
        ->withSession([ActiveWorkspace::SESSION_KEY => 'taxos'])->getJson('/api/v1/admin/access')->assertOk()->json();

    expect($catalogue['roles'])->toContain('ACCOUNTANT', 'VIEWER')
        ->and(array_column((array) $catalogue['groups'], 'group'))->toContain('documents');
});

it('decides what is shown on every request, carrying nothing from the one before', function (): void {
    // The register's request first, in the same application: TaxOS's request after it still sees everything.
    expect(shownIn($this, 'companies', '/api/v1/settings', 'groups', 'group'))->not->toContain(SettingGroup::FX->value)
        ->and(shownIn($this, 'taxos', '/api/v1/settings', 'groups', 'group'))->toContain(SettingGroup::FX->value)
        ->and(shownIn($this, 'taxos', '/api/v1/notifications/preferences', 'types'))->toContain('deposit-maturity');
});
