<?php

declare(strict_types=1);

namespace Tests\Feature\Companies\ModuleVisibilityTest;

use App\Companies\RemovePurgedModuleTraces;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Testing\PendingCommand;
use Kern\Companies\Events\ModulePurged;
use Kern\Platform\Identity\Models\User;
use Kern\TaxRomania\Operations\Enums\OperationTask;
use Kern\TaxRomania\Operations\Enums\TaskRunTrigger;
use Kern\TaxRomania\Operations\Models\TaskRun;
use Kern\TaxRomania\Operations\Services\TaskRunRecorder;
use Laravel\Horizon\Contracts\JobRepository;
use Mockery;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/*
 * Nothing of the companies module reaches anyone but a super administrator (ADR 0033 §2): its tasks, their runs,
 * its permissions in the matrix. And once purged, nothing of it is left in the installation's own tables.
 */

beforeEach(function (): void {
    Artisan::call('kern:access:sync');
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

function person(string $role): User
{
    $user = User::factory()->create();
    $user->assignRole($role);

    return $user;
}

it('keeps a failed companies job on the Jobs screen, but not its error, from anyone who may not see the module', function (): void {
    // The list is Horizon's, read straight from Redis; one failed task job stands in for it.
    $job = (object) [
        'id' => 'job-1',
        'name' => 'Kern\\TaxRomania\\Operations\\Jobs\\RunOperationTask',
        'queue' => 'long',
        'connection' => 'redis',
        'status' => 'failed',
        'payload' => json_encode(['pushedAt' => '1765000000', 'data' => ['command' => 'O:1:"x":1:{s:4:"task";' . serialize(OperationTask::COMPANIES_IMPORT_ONRC) . '}']]),
        'failed_at' => '1765000100',
        'exception' => "RuntimeException: NORDIS HERASTRAU S.R.L. refused\n#0 /var/packages/…",
    ];
    $jobs = function (User $viewer) use ($job): array {
        $horizon = Mockery::mock(JobRepository::class);
        $horizon->shouldReceive('countRecent')->andReturn(1);
        $horizon->shouldReceive('getRecent')->andReturn(collect([$job]), collect());
        app()->instance(JobRepository::class, $horizon);

        return (array) $this->actingAs($viewer)->getJson('/api/v1/operations/jobs')->assertOk()
            ->assertJsonPath('jobs.0.id', 'job-1')->json('jobs.0');
    };

    expect($jobs(person('ADMIN'))['exception'])->toBeNull()
        ->and($jobs(person('SUPER_ADMIN'))['exception'])->toBe('RuntimeException: NORDIS HERASTRAU S.R.L. refused');
});

it('lists the module\'s tasks only on its own screen, and only to a super administrator', function (): void {
    $import = OperationTask::COMPANIES_IMPORT_REFERENCES->value;

    $keys = fn (User $user, string $query = ''): array => (array) $this->actingAs($user)->getJson('/api/v1/operations' . $query)
        ->assertOk()->json('tasks.*.key');

    expect($keys(person('SUPER_ADMIN')))->not->toContain($import)
        ->and($keys(person('SUPER_ADMIN'), '?module=companies'))->toContain($import)
        ->and($keys(person('ADMIN'), '?module=companies'))->toBe([]);
});

it('hides a module task\'s runs, run and switch from anyone without the module', function (): void {
    $task = OperationTask::COMPANIES_IMPORT_REFERENCES->value;
    $admin = person('ADMIN');
    verifySession();

    $this->actingAs($admin)->getJson("/api/v1/operations/tasks/{$task}/runs")->assertNotFound();
    $this->actingAs(person('SUPER_ADMIN'))->getJson("/api/v1/operations/tasks/{$task}/runs")->assertOk();
});

it('keeps the module\'s running tasks out of an administrator\'s activity', function (): void {
    app(TaskRunRecorder::class)->start(OperationTask::COMPANIES_IMPORT_REFERENCES, TaskRunTrigger::MANUAL, null);

    $this->actingAs(person('ADMIN'))->getJson('/api/v1/operations/activity')
        ->assertOk()->assertDontSee(OperationTask::COMPANIES_IMPORT_REFERENCES->value);
    $this->actingAs(person('SUPER_ADMIN'))->getJson('/api/v1/operations/activity')
        ->assertOk()->assertSee(OperationTask::COMPANIES_IMPORT_REFERENCES->value);
});

it('leaves the module\'s permissions out of the matrix an administrator reads', function (): void {
    $groups = fn (User $user): array => (array) $this->actingAs($user)->getJson('/api/v1/admin/access')->assertOk()->json('groups.*.group');

    expect($groups(person('ADMIN')))->not->toContain('companies')
        ->and($groups(person('SUPER_ADMIN')))->toContain('companies');
});

it('says whether a task is running, for the module switch to wait on', function (): void {
    $idle = $this->artisan('kern:operations:running');
    /** @var PendingCommand $idle */
    $idle->assertSuccessful()->run();

    app(TaskRunRecorder::class)->start(OperationTask::ACCESS_SYNC, TaskRunTrigger::MANUAL, null);

    $busy = $this->artisan('kern:operations:running');
    /** @var PendingCommand $busy */
    $busy->assertFailed()->run();
});

it('clears what the purged module left in the installation\'s tables', function (): void {
    $recorder = app(TaskRunRecorder::class);
    $recorder->start(OperationTask::COMPANIES_IMPORT_REFERENCES, TaskRunTrigger::MANUAL, null);
    $recorder->start(OperationTask::ACCESS_SYNC, TaskRunTrigger::MANUAL, null);

    app(RemovePurgedModuleTraces::class)->handle(new ModulePurged(['ext_companies'], 0));

    expect(Permission::query()->where('name', 'like', 'companies.%')->count())->toBe(0)
        ->and(TaskRun::query()->pluck('task_key')->all())->toBe([OperationTask::ACCESS_SYNC->value]);
});
