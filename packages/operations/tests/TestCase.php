<?php

declare(strict_types=1);

namespace Kern\Operations\Tests;

use Kern\Audit\AuditServiceProvider;
use Kern\Notifications\NotificationsServiceProvider;
use Kern\Operations\OperationsServiceProvider;
use Kern\Platform\KeyManagement\Contracts\KeyManagementService;
use Kern\Platform\KeyManagement\Contracts\SubjectDekRepository;
use Kern\Platform\PlatformServiceProvider;
use Kern\Platform\Tenancy\Contracts\TenantGate;
use Kern\Platform\Tenancy\Contracts\TenantNames;
use Kern\Platform\Testing\ArrayTenantNames;
use Kern\Platform\Testing\EveryoneIsAMember;
use Kern\Platform\Testing\InMemoryDekRepository;
use Kern\Platform\Testing\InMemoryKeyManagementService;
use Orchestra\Testbench\TestCase as Testbench;
use Spatie\Permission\Middleware\PermissionMiddleware;

/**
 * The operations engine installed with the core it requires — the platform, the audit chain and the
 * notifications the platform sends — and nothing else: no taxpayer, no workspace, no other package's task.
 */
abstract class TestCase extends Testbench
{
    /** @return list<class-string> */
    protected function getPackageProviders($app): array
    {
        return [
            AuditServiceProvider::class,
            NotificationsServiceProvider::class,
            PlatformServiceProvider::class,
            OperationsServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        // In memory, never the stack's Redis: these tests run inside the app container, whose
        // CACHE_STORE, SESSION_DRIVER and QUEUE_CONNECTION name it, and this skeleton's Redis
        // configuration knows nothing of its TLS.
        $app['config']->set('cache.default', 'array');
        $app['config']->set('session.driver', 'array');
        $app['config']->set('queue.default', 'sync');
        // A key of its own, made for this run: inside the app container APP_KEY is set, on a bare CI runner
        // nothing is, and the routes' web middleware (cookies, session) refuses to run without one.
        $app['config']->set('app.key', 'base64:' . base64_encode(random_bytes(32)));
        $app['config']->set('database.default', 'pgsql');
        $app['config']->set('database.connections.pgsql', [
            'driver' => 'pgsql',
            'host' => env('DB_HOST', 'postgres'),
            'port' => env('DB_PORT', '5432'),
            'database' => env('KERN_PACKAGE_TEST_DATABASE', 'kern_pkg_test'),
            'username' => env('DB_USERNAME', 'kern'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => 'utf8',
            'prefix' => '',
            'search_path' => 'public',
            'sslmode' => 'prefer',
        ]);

        $app->instance(KeyManagementService::class, new InMemoryKeyManagementService());
        $app->instance(SubjectDekRepository::class, new InMemoryDekRepository());
        $app->bind(TenantGate::class, EveryoneIsAMember::class);
        $app->bind(TenantNames::class, ArrayTenantNames::class);

        // The alias the routes name, registered by the application as `bootstrap/app.php` does.
        $app['router']->aliasMiddleware('permission', PermissionMiddleware::class);
    }
}
