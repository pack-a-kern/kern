<?php

declare(strict_types=1);

namespace App\Providers;

use App\Companies\CloseAbandonedImportSteps;
use App\Companies\CompaniesTasks;
use App\Companies\HideCompaniesAuditLines;
use App\Companies\RecordApiAccessChange;
use App\Companies\RemovePurgedModuleTraces;
use App\Observability\RequestQueries;
use App\Workspaces\InstalledWorkspaces;
use App\Workspaces\LoadedWorkspaces;
use App\Workspaces\Workspace;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;
use Kern\Audit\Contracts\RestrictedAuditLines;
use Kern\Companies\Access\Events\ApiAccessChanged;
use Kern\Companies\Events\ModulePurged;
use Kern\Operations\Events\TaskRunAbandoned;
use Kern\Operations\Tasks\TaskRegistry;
use Kern\Platform\Routing\ConfiguredRateLimit;
use Laravel\Horizon\Horizon;

final class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->keepTestsOffSharedServices();
        $this->app->scoped(RequestQueries::class);
        $this->app->bind(RestrictedAuditLines::class, HideCompaniesAuditLines::class);
        $this->app->singleton(InstalledWorkspaces::class, fn (): InstalledWorkspaces => $this->app->make(LoadedWorkspaces::class)->installed);
        $this->followTheWorkspaces();
    }

    /*
     * What the workspaces decide in the packages' own configuration, set before any of them boots.
     *
     * The register's switch is `KERN_WORKSPACES` now, not a variable of its own: `kern/companies` still reads
     * `companies.enabled`, as it does in any application that installs it, and here that is whether the register is
     * installed — off while it is only loaded to be purged, which is what its purge requires. Without TaxOS there is
     * no tenant: no table, so no foreign key into one and no taxpayer scope.
     */
    private function followTheWorkspaces(): void
    {
        $workspaces = $this->app->make(LoadedWorkspaces::class);
        $config = $this->app->make(ConfigRepository::class);

        $config->set('companies.enabled', $workspaces->installed->has(Workspace::Companies));

        if (! $workspaces->isLoaded(Workspace::TaxOs)) {
            $config->set('tenancy.table', null);
        }
    }

    public function boot(TaskRegistry $tasks): void
    {
        $this->closeHorizonsDashboard();
        $this->keepScriptsAsBuilt();
        $this->watchForSlowRequestsAndLazyLoads();

        $workspaces = $this->app->make(LoadedWorkspaces::class);

        if ($workspaces->isLoaded(Workspace::Companies)) {
            Event::listen(ModulePurged::class, RemovePurgedModuleTraces::class);
            Event::listen(ApiAccessChanged::class, RecordApiAccessChange::class);
            Event::listen(TaskRunAbandoned::class, CloseAbandonedImportSteps::class);
        }

        if ($workspaces->installed->has(Workspace::Companies)) {
            $tasks->register(...CompaniesTasks::all());
            // kern/companies' lookups, mounted in routes/api.php: one budget per account (config/company_lookups.php).
            ConfiguredRateLimit::register('company-lookups-per-user', 'company_lookups.rate_limits.per_user', ConfiguredRateLimit::perUser());
        }
    }

    /**
     * Two guards against the queries a page should not make.
     *
     * - A relation read lazily, one query per row, throws outside production: an N+1 is found by the test
     *   or the developer that makes it, not by a slow page later. Production only loses the warning.
     * - With `LOG_SLOW_REQUEST_MS` set, each query's time is added to the request's own, so a slow request
     *   is logged with the database's share of it ({@see \App\Http\Middleware\LogSlowRequests}).
     */
    private function watchForSlowRequestsAndLazyLoads(): void
    {
        Model::preventLazyLoading(! $this->app->isProduction());

        if (config()->integer('logging.slow_requests.threshold_ms') > 0) {
            DB::listen(function (QueryExecuted $query): void {
                $this->app->make(RequestQueries::class)->add($query->time ?? 0.0);
            });
        }
    }

    /**
     * The application's scripts run as Vite wrote them, whatever a proxy in front would rather do.
     *
     * Cloudflare's Rocket Loader rewrites every `<script>` it passes — `type="module"` becomes a type of
     * its own — and runs them later from a script of its own. The page then preloads `app.js` and the
     * browser warns it went unused, the nonce the policy allows is no longer on the script that runs,
     * and a module bundle that already loads deferred gains nothing. `data-cfasync="false"` is
     * Cloudflare's documented way for a page to say "leave this one alone"; on any other host it is an
     * attribute nothing reads.
     */
    private function keepScriptsAsBuilt(): void
    {
        Vite::useScriptTagAttributes(['data-cfasync' => 'false']);
    }

    /**
     * Horizon's own dashboard (`/horizon`, and the 22 routes under it) is shut to everyone.
     *
     * The package always registers it, with no setting to leave it out, and lets in whoever its auth
     * callback allows. Its default allows everyone when `APP_ENV` is `local` — signed out included —
     * and nobody otherwise. `compose.dev.yaml` makes `local` the value whenever `.env` has none, so one
     * missing line put every job's payload, and a button that re-runs jobs, on a public address.
     *
     * Nothing here uses the dashboard: the Operations screen reads the same queues and failed jobs
     * itself, under this application's permissions (`Kern\Operations`). So the answer is
     * no, for every request, in every environment. Horizon still runs the jobs; only its page is shut.
     */
    private function closeHorizonsDashboard(): void
    {
        Horizon::auth(static fn (): bool => false);
    }

    /**
     * The test suite never talks to Redis.
     *
     * `phpunit.xml` sets `CACHE_STORE=array`, `SESSION_DRIVER=array` and friends, but this
     * environment does not honour PHPUnit's `<env force="true">`: the container's own variables
     * win, and they point at Redis. A test then fails with `NOAUTH Authentication required`, which
     * says nothing about what the test was doing — and, worse, a suite that shares Redis with the
     * running application can evict its cache and its sessions.
     *
     * Done in `register()` rather than in the base TestCase because `RateLimiter` and Spatie's
     * `PermissionRegistrar` are singletons that capture their store when they are first resolved,
     * which happens while providers boot — anything set after that is too late for them.
     */
    private function keepTestsOffSharedServices(): void
    {
        if (! $this->app->environment('testing')) {
            return;
        }

        config([
            'cache.default' => 'array',
            'permission.cache.store' => 'array',
            'session.driver' => 'array',
            'queue.default' => 'sync',
            'broadcasting.default' => 'null',
        ]);
    }
}
