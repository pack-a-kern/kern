<?php

declare(strict_types=1);

use App\Workspaces\Workspace;
use Illuminate\Config\Repository;
use Kern\Companies\CompaniesServiceProvider;
use Kern\Platform\Access\Services\AccessCatalogue;
use Kern\TaxRomania\TaxRomaniaServiceProvider;

/**
 * A package declares its own permissions, only where it is installed, and a role holds a permission only where
 * one is declared (ADR 0034 §4): an installation without TaxOS creates none of TaxOS's, and gives none to a role.
 */
function catalogueWithout(string ...$groups): AccessCatalogue
{
    $config = new Repository(['access' => config('access')]);

    foreach ($groups as $group) {
        $config->set("access.permissions.{$group}", null);
        $config->set('access.permissions', array_filter((array) $config->get('access.permissions'), is_array(...)));
    }

    return new AccessCatalogue($config);
}

it('has each TaxOS package declare its own group', function (): void {
    $groups = app(AccessCatalogue::class)->groups();

    expect($groups['fiscal'])->toBe(['fiscal.parameters.view', 'fiscal.parameters.approve'])
        ->and($groups['spv'])->toBe(['spv.connect'])
        ->and($groups['documents'])->toBe(['documents.view', 'documents.decrypt'])
        ->and(app(AccessCatalogue::class)->isEnforced('spv.connect'))->toBeFalse()
        ->and(app(AccessCatalogue::class)->isEnforced('fiscal.parameters.approve'))->toBeTrue();
});

it('gives a role only the permissions that are declared', function (): void {
    $catalogue = catalogueWithout('fiscal', 'spv', 'documents');

    expect($catalogue->permissionsFor('ADMIN'))->toBe(['system.settings.view', 'audit.view', 'users.view', 'operations.view'])
        ->and($catalogue->permissionsFor('SUPER_ADMIN'))->not->toContain('fiscal.parameters.approve');
});

it('refuses a group declared twice, or an unenforced permission it does not declare', function (): void {
    $config = new Repository(['access' => ['permissions' => ['spv' => ['spv.connect']], 'not_enforced' => []]]);

    expect(fn () => AccessCatalogue::declare($config, TaxRomaniaServiceProvider::class, 'spv', ['spv.connect']))
        ->toThrow(RuntimeException::class, 'declared twice')
        ->and(fn () => AccessCatalogue::declare($config, TaxRomaniaServiceProvider::class, 'fiscal', ['fiscal.parameters.view'], notEnforced: ['spv.connect']))
        ->toThrow(RuntimeException::class, 'does not declare');
});

it('has the core declare two roles, and TaxOS add its own and give the core\'s its permissions', function (): void {
    $catalogue = app(AccessCatalogue::class);
    /** @var array{roles: array<string, list<string>>} $file */
    $file = require base_path('../../packages/platform/config/access.php');

    expect(array_keys($file['roles']))->toBe(['SUPER_ADMIN', 'ADMIN'])
        ->and($catalogue->roles())->toEqualCanonicalizing(['SUPER_ADMIN', 'ADMIN', 'ACCOUNTANT', 'VIEWER'])
        ->and($catalogue->permissionsFor('ADMIN'))->toEqualCanonicalizing([
            'system.settings.view', 'audit.view', 'users.view', 'operations.view',
            'fiscal.parameters.view', 'documents.view', 'documents.decrypt', 'spv.connect',
        ])
        ->and($catalogue->permissionsFor('ACCOUNTANT'))->toEqualCanonicalizing(['fiscal.parameters.view', 'documents.view', 'documents.decrypt', 'spv.connect'])
        ->and($catalogue->permissionsFor('VIEWER'))->toBe(['documents.view'])
        // What TaxOS takes away with it: the roles it made, never the core's it added to.
        ->and($catalogue->rolesOwnedBy(Workspace::TaxOs->providers()))->toEqualCanonicalizing(['ACCOUNTANT', 'VIEWER'])
        ->and($catalogue->rolesOwnedBy(Workspace::Companies->providers()))->toBe([]);
});

it('refuses to give a role a permission the group does not declare', function (): void {
    $config = new Repository(['access' => ['permissions' => [], 'not_enforced' => [], 'roles' => ['ADMIN' => []]]]);

    expect(fn () => AccessCatalogue::declare($config, TaxRomaniaServiceProvider::class, 'spv', ['spv.connect'], roles: ['ADMIN' => ['users.manage']]))
        ->toThrow(RuntimeException::class, 'a permission it does not declare');
});

it('knows which package declared each group, so a workspace takes its own away and nothing else', function (): void {
    expect(array_keys(app(AccessCatalogue::class)->groupsOwnedBy(Workspace::TaxOs->providers())))->toBe(['documents', 'fiscal', 'spv'])
        ->and(app(AccessCatalogue::class)->groupsOwnedBy(Workspace::Companies->providers()))->toBe([]);
});

it('refuses a group declared twice, and a permission marked unenforced that the group does not declare', function (): void {
    $config = new Repository(['access' => ['permissions' => ['spv' => ['spv.connect']], 'not_enforced' => [], 'roles' => []]]);

    expect(fn () => AccessCatalogue::declare($config, TaxRomaniaServiceProvider::class, 'spv', ['spv.connect']))
        ->toThrow(RuntimeException::class, 'declared twice')
        ->and(fn () => AccessCatalogue::declare($config, TaxRomaniaServiceProvider::class, 'fiscal', ['fiscal.parameters.view'], ['spv.connect']))
        ->toThrow(RuntimeException::class, 'does not declare');
});

it('keeps a created role while any package outside the removed ones still gives it something', function (): void {
    $config = new Repository(['access' => ['permissions' => [], 'not_enforced' => [], 'roles' => ['ADMIN' => []]]]);
    AccessCatalogue::declare($config, TaxRomaniaServiceProvider::class, 'spv', ['spv.connect'], roles: ['VIEWER' => ['spv.connect']]);
    AccessCatalogue::declare($config, TaxRomaniaServiceProvider::class, 'fiscal', ['fiscal.view'], roles: ['VIEWER' => ['fiscal.view']]);
    AccessCatalogue::declare($config, CompaniesServiceProvider::class, 'companies', ['companies.view'], roles: ['VIEWER' => ['companies.view']]);
    $catalogue = new AccessCatalogue($config);

    // Named once however often a package grants it.
    expect($config->get('access.role_owners.VIEWER'))->toBe([TaxRomaniaServiceProvider::class, CompaniesServiceProvider::class])
        ->and($catalogue->rolesOwnedBy([TaxRomaniaServiceProvider::class]))->toBe([])
        ->and($catalogue->rolesOwnedBy([TaxRomaniaServiceProvider::class, CompaniesServiceProvider::class]))->toBe(['VIEWER']);
});

it('has every role TaxOS created given permissions only by TaxOS, so its purge takes nothing another workspace needs', function (): void {
    $owners = (array) config('access.role_owners');

    foreach (app(AccessCatalogue::class)->rolesOwnedBy(Workspace::TaxOs->providers()) as $role) {
        expect(array_diff(array_filter((array) $owners[$role], is_string(...)), Workspace::TaxOs->providers()))->toBe([]);
    }

    expect(array_keys($owners))->toEqualCanonicalizing(['ACCOUNTANT', 'VIEWER']);
});
