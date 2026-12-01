<?php

declare(strict_types=1);

namespace Kern\Companies;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Filesystem\Factory as FilesystemFactory;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Kern\Companies\Config\AnafConfig;
use Kern\Companies\Config\CompaniesConfig;
use Kern\Companies\Config\DataGovConfig;
use Kern\Companies\Config\ELicitatieConfig;
use Kern\Companies\Config\EndpointsConfig;
use Kern\Companies\Config\PortalConfig;
use Kern\Companies\Config\ReferenceConfig;
use Kern\Companies\Config\ScheduleConfig;
use Kern\Companies\Config\SearchConfig;
use Kern\Companies\Console\FetchCompanyCasesCommand;
use Kern\Companies\Console\ImportAuthorizedCaenCommand;
use Kern\Companies\Console\ImportCaenCommand;
use Kern\Companies\Console\ImportFinancialsCommand;
use Kern\Companies\Console\ImportOnrcCommand;
use Kern\Companies\Console\ImportProcurementReportsCommand;
use Kern\Companies\Console\ImportSirutaCommand;
use Kern\Companies\Console\IngestProcurementCommand;
use Kern\Companies\Console\LoadCaenCommand;
use Kern\Companies\Console\LoadCaenMapCommand;
use Kern\Companies\Console\LoadSirutaCommand;
use Kern\Companies\Console\RefreshTaxStatusCommand;
use Kern\Companies\Console\RunCommand;
use Kern\Companies\Console\SearchCommand;
use Kern\Companies\Contracts\HttpFetcher;
use Kern\Companies\Contracts\ObjectStore;
use Kern\Companies\Http\AllowlistedHttpFetcher;
use Kern\Companies\Http\Controllers\CompanyController;
use Kern\Companies\Http\Controllers\ProcurementController;
use Kern\Companies\Http\Controllers\StatusController;
use Kern\Companies\Ingestion\IngestionLedger;
use Kern\Companies\Scheduling\AuthorizedCaenScheduledRunner;
use Kern\Companies\Scheduling\CaenScheduledRunner;
use Kern\Companies\Scheduling\ELicitatieDailyRunner;
use Kern\Companies\Scheduling\MfinanteScheduledRunner;
use Kern\Companies\Scheduling\OnrcScheduledRunner;
use Kern\Companies\Scheduling\ProcurementReportsScheduledRunner;
use Kern\Companies\Scheduling\SirutaScheduledRunner;
use Kern\Companies\Sources\DataGov\BulkFetch;
use Kern\Companies\Sources\DataGov\CkanClient;
use Kern\Companies\Sources\ELicitatie\ImportProcurementReports;
use Kern\Companies\Sources\ELicitatie\ProcurementStatsRefresher;
use Kern\Companies\Sources\Mfinante\ImportFinancials;
use Kern\Companies\Sources\Onrc\ImportAuthorizedCaen;
use Kern\Companies\Sources\Onrc\ImportCaenCodes;
use Kern\Companies\Sources\Onrc\ImportCompanies;
use Kern\Companies\Sources\Onrc\ImportCompanyStatus;
use Kern\Companies\Sources\Siruta\ImportSiruta;
use Kern\Companies\Storage\DiskObjectStore;

/**
 * The public record of a Romanian company (ADR 0032): its configuration, its tables, and — as the package
 * grows — its sources, its one scheduled task, its on-demand services and its read endpoints.
 *
 * The package depends on no concrete service: what it fetches with and stores raw answers in are the
 * {@see HttpFetcher} and {@see ObjectStore} contracts, bound here to the standalone implementations. An
 * installation that would rather fetch through its own client, or store on its own object storage, rebinds
 * them; nothing in the package's code names a binding.
 */
final class CompaniesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/companies.php', 'companies');

        // Read and validated once, at first use; a value missing or out of range fails then, by name.
        $this->app->singleton(
            CompaniesConfig::class,
            static fn (Application $app): CompaniesConfig => CompaniesConfig::read($app->make(ConfigRepository::class)),
        );

        $this->app->singleton(HttpFetcher::class, static function (Application $app): HttpFetcher {
            $http = $app->make(CompaniesConfig::class)->http;

            return new AllowlistedHttpFetcher($app->make(HttpFactory::class), $http->allowedHosts, $http->userAgent, $http->timeoutSeconds);
        });

        $this->app->singleton(ObjectStore::class, static function (Application $app): ObjectStore {
            $storage = $app->make(CompaniesConfig::class)->storage;

            return new DiskObjectStore($app->make(FilesystemFactory::class), $storage->disk, $storage->prefix);
        });

        // A source adapter is handed only the section of configuration it needs, not the whole object.
        $this->app->singleton(ELicitatieConfig::class, static fn (Application $app): ELicitatieConfig => $app->make(CompaniesConfig::class)->elicitatie);
        $this->app->singleton(AnafConfig::class, static fn (Application $app): AnafConfig => $app->make(CompaniesConfig::class)->anaf);
        $this->app->singleton(PortalConfig::class, static fn (Application $app): PortalConfig => $app->make(CompaniesConfig::class)->portal);
        $this->app->singleton(SearchConfig::class, static fn (Application $app): SearchConfig => $app->make(CompaniesConfig::class)->search);
        $this->app->singleton(ScheduleConfig::class, static fn (Application $app): ScheduleConfig => $app->make(CompaniesConfig::class)->schedule);
        $this->app->singleton(ReferenceConfig::class, static fn (Application $app): ReferenceConfig => $app->make(CompaniesConfig::class)->reference);
        $this->app->singleton(DataGovConfig::class, static fn (Application $app): DataGovConfig => $app->make(CompaniesConfig::class)->dataGov);
        $this->app->singleton(EndpointsConfig::class, static fn (Application $app): EndpointsConfig => $app->make(CompaniesConfig::class)->endpoints);

        // The bulk importers are handed their own source's discovery recipe — not the whole configuration.
        $this->app->singleton(ImportCaenCodes::class, static fn (Application $app): ImportCaenCodes => new ImportCaenCodes(
            $app->make(CkanClient::class),
            $app->make(BulkFetch::class),
            $app->make(IngestionLedger::class),
            $app->make(DataGovConfig::class),
            $app->make(CompaniesConfig::class)->onrc,
        ));
        $this->app->singleton(ImportCompanies::class, static fn (Application $app): ImportCompanies => new ImportCompanies(
            $app->make(CkanClient::class),
            $app->make(BulkFetch::class),
            $app->make(IngestionLedger::class),
            $app->make(DataGovConfig::class),
            $app->make(CompaniesConfig::class)->onrc,
        ));
        $this->app->singleton(ImportCompanyStatus::class, static fn (Application $app): ImportCompanyStatus => new ImportCompanyStatus(
            $app->make(CkanClient::class),
            $app->make(BulkFetch::class),
            $app->make(IngestionLedger::class),
            $app->make(DataGovConfig::class),
            $app->make(CompaniesConfig::class)->onrc,
        ));
        $this->app->singleton(ImportSiruta::class, static fn (Application $app): ImportSiruta => new ImportSiruta(
            $app->make(CkanClient::class),
            $app->make(BulkFetch::class),
            $app->make(IngestionLedger::class),
            $app->make(DataGovConfig::class),
            $app->make(CompaniesConfig::class)->siruta,
        ));
        $this->app->singleton(ImportFinancials::class, static fn (Application $app): ImportFinancials => new ImportFinancials(
            $app->make(CkanClient::class),
            $app->make(BulkFetch::class),
            $app->make(IngestionLedger::class),
            $app->make(DataGovConfig::class),
            $app->make(CompaniesConfig::class)->mfinante,
        ));
        $this->app->singleton(ImportAuthorizedCaen::class, static fn (Application $app): ImportAuthorizedCaen => new ImportAuthorizedCaen(
            $app->make(CkanClient::class),
            $app->make(BulkFetch::class),
            $app->make(IngestionLedger::class),
            $app->make(DataGovConfig::class),
            $app->make(CompaniesConfig::class)->onrc,
        ));
        $this->app->singleton(ImportProcurementReports::class, static fn (Application $app): ImportProcurementReports => new ImportProcurementReports(
            $app->make(CkanClient::class),
            $app->make(BulkFetch::class),
            $app->make(IngestionLedger::class),
            $app->make(DataGovConfig::class),
            $app->make(ProcurementStatsRefresher::class),
            $app->make(CompaniesConfig::class)->procurement,
        ));

        // The scheduled sources, gathered under one tag; the watcher runs the set the configuration enables.
        // A new bulk source joins by being added here, with no change to the watcher.
        $this->app->tag([
            ELicitatieDailyRunner::class,
            OnrcScheduledRunner::class,
            CaenScheduledRunner::class,
            SirutaScheduledRunner::class,
            MfinanteScheduledRunner::class,
            AuthorizedCaenScheduledRunner::class,
            ProcurementReportsScheduledRunner::class,
        ], RunCommand::TAG);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');

        if ($this->app->runningInConsole()) {
            $this->commands([
                IngestProcurementCommand::class,
                RefreshTaxStatusCommand::class,
                FetchCompanyCasesCommand::class,
                SearchCommand::class,
                RunCommand::class,
                LoadSirutaCommand::class,
                LoadCaenCommand::class,
                LoadCaenMapCommand::class,
                ImportCaenCommand::class,
                ImportOnrcCommand::class,
                ImportSirutaCommand::class,
                ImportFinancialsCommand::class,
                ImportAuthorizedCaenCommand::class,
                ImportProcurementReportsCommand::class,
            ]);
        }

        $this->registerSchedule();
        $this->registerRoutes();
    }

    /**
     * Register the read endpoints, only when the configuration enables them — a standalone install that
     * reads the record through the query classes exposes no HTTP, and a test registers none unless it asks.
     * The prefix and the middleware are the installation's to set; the package names neither in code.
     */
    private function registerRoutes(): void
    {
        $endpoints = $this->app->make(EndpointsConfig::class);

        if (! $endpoints->enabled) {
            return;
        }

        Route::group(['prefix' => $endpoints->prefix, 'middleware' => $endpoints->middleware], static function (): void {
            // The literal routes come first, so a company CUI never captures them.
            Route::get('companies/status', [StatusController::class, 'index']);
            Route::get('companies/status/{source}', [StatusController::class, 'show']);
            Route::get('companies/procurement', [ProcurementController::class, 'index']);
            Route::get('companies/{cui}', [CompanyController::class, 'show'])->where('cui', '[A-Za-z0-9]+');
            Route::get('companies', [CompanyController::class, 'index']);
        });
    }

    /**
     * Register the one daily task — only when the configuration enables it, so a standalone install or a
     * test never schedules a fetch it did not ask for. The task is the watcher; it advances the enabled
     * scheduled sources.
     */
    private function registerSchedule(): void
    {
        $schedule = $this->app->make(ScheduleConfig::class);

        if (! $schedule->enabled || $schedule->sources === []) {
            return;
        }

        $this->app->booted(function () use ($schedule): void {
            $this->app->make(Schedule::class)
                ->command(RunCommand::class)
                ->dailyAt($schedule->time)
                ->withoutOverlapping()
                ->onOneServer();
        });
    }
}
