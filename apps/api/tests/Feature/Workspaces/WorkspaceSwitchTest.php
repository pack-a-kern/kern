<?php

declare(strict_types=1);

use App\Workspaces\ActiveWorkspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;

/**
 * The active workspace is session state (ADR 0034 §5): switched by a POST the server checks, kept to on every
 * page of a workspace, and never a way into one the person may not enter.
 *
 * The suite runs with both installed (phpunit.xml), TaxOS first. The register is SUPER_ADMIN's alone
 * (`settingsAdminUser()`); everyone else has TaxOS only.
 */
uses(RefreshDatabase::class);

it('puts a person in the first workspace they may enter', function (): void {
    $this->actingAs(settingsAdminUser())->get('/workspace')->assertRedirect('/dashboard');
    $this->actingAs(ordinaryUser())->get('/workspace')->assertRedirect('/dashboard');
});

it('switches into another workspace, and opens its home', function (): void {
    $this->actingAs(settingsAdminUser())
        ->post('/workspace/companies')
        ->assertRedirect('/companies')
        ->assertSessionHas(ActiveWorkspace::SESSION_KEY, 'companies');

    $this->get('/companies')->assertOk();
    $this->get('/workspace')->assertRedirect('/companies');
});

it('answers a page of the other workspace with the active one\'s home, and names it once', function (): void {
    $this->actingAs(settingsAdminUser())->post('/workspace/companies');

    $this->get('/dashboard')
        ->assertRedirect('/companies')
        ->assertSessionHas(ActiveWorkspace::CROSSED_KEY, 'taxos');

    $this->get('/companies')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('workspaces.active', 'companies')
        ->where('workspaces.enterable', ['taxos', 'companies'])
        ->where('workspaces.crossed', 'taxos'));

    $this->get('/companies')->assertInertia(fn (AssertableInertia $page) => $page->where('workspaces.crossed', null));
});

it('keeps the shared pages open from either workspace', function (string $workspace): void {
    $this->actingAs(settingsAdminUser())->post("/workspace/{$workspace}");

    foreach (['/account', '/audit', '/admin/settings', '/admin/jobs', '/admin/tasks'] as $page) {
        $this->get($page)->assertOk();
    }
})->with(['companies']);

it('keeps the people who work in TaxOS to TaxOS: from the register, the page and its API say so', function (): void {
    verifySession();
    $admin = settingsAdminUser();
    $admin->assignRole('SUPER_ADMIN');
    $this->actingAs($admin)->post('/workspace/companies');

    $this->get('/admin/users')->assertRedirect('/companies');
    $this->getJson('/api/v1/admin/users')->assertStatus(409)->assertJsonPath('workspace', 'taxos');
    $this->getJson('/api/v1/admin/access')->assertStatus(409);
    $this->postJson('/api/v1/admin/users', ['email' => 'someone@example.test', 'roles' => ['ADMIN']])->assertStatus(409);

    $this->post('/workspace/taxos');
    $this->get('/admin/users')->assertOk();
    $this->getJson('/api/v1/admin/users')->assertOk();
});

it('never lets a person into a workspace they may not enter, nor tells them it is there', function (): void {
    $this->actingAs(ordinaryUser());

    $this->post('/workspace/companies')->assertNotFound()->assertSessionMissing(ActiveWorkspace::SESSION_KEY);
    $this->get('/companies')->assertNotFound();
    $this->get('/companies/search')->assertNotFound();
    $this->get('/dashboard')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('workspaces.enterable', ['taxos'])
        ->where('workspaces.active', 'taxos'));
});

it('takes a person out of a workspace whose permission they lost', function (): void {
    $user = settingsAdminUser();
    $this->actingAs($user)->post('/workspace/companies');

    $user->syncRoles([]);

    $this->get('/companies')->assertNotFound();
    $this->get('/workspace')->assertRedirect('/dashboard');
});

it('switches only into a workspace that exists, and only by a POST', function (): void {
    $this->actingAs(settingsAdminUser());

    $this->post('/workspace/payroll')->assertNotFound();
    $this->get('/workspace/companies')->assertStatus(405);
});

it('sends a guest to sign in, and conceals the register from them', function (): void {
    $this->get('/dashboard')->assertRedirect('/login');
    $this->get('/workspace')->assertRedirect('/login');
    $this->post('/workspace/companies')->assertRedirect('/login');
    $this->get('/companies')->assertNotFound();
});

it('opens the front page for a guest, and the workspace for someone signed in', function (): void {
    $this->get('/')->assertOk();
    $this->actingAs(ordinaryUser())->get('/')->assertRedirect('/workspace');
    $this->get('/login')->assertRedirect('/workspace');
});
