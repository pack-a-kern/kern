<?php

declare(strict_types=1);

namespace Kern\Companies;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Filesystem\Factory as FilesystemFactory;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\ServiceProvider;
use Kern\Companies\Access\Models\Account;
use Kern\Companies\Access\Models\ApiKey;
use Kern\Companies\Config\AnafConfig;
use Kern\Companies\Config\CompaniesConfig;
use Kern\Companies\Config\DataGovConfig;
use Kern\Companies\Config\ElicitatieConfig;
use Kern\Companies\Config\GeoNamesConfig;
use Kern\Companies\Config\HttpConfig;
use Kern\Companies\Config\PortalConfig;
use Kern\Companies\Config\ProcurementChecksConfig;
use Kern\Companies\Config\ScheduleConfig;
use Kern\Companies\Config\SearchConfig;
use Kern\Companies\Config\StatusConfig;
use Kern\Companies\Console\FetchCompanyCasesCommand;
use Kern\Companies\Console\FetchProcurementDetailsCommand;
use Kern\Companies\Console\ImportFinancialsCommand;
use Kern\Companies\Console\ImportOnrcActivitiesCommand;
use Kern\Companies\Console\ImportOnrcCommand;
use Kern\Companies\Console\ImportProcurementReportsCommand;
use Kern\Companies\Console\ImportReferencesCommand;
use Kern\Companies\Console\PurgeCommand;
use Kern\Companies\Console\RefreshStandingsCommand;
use Kern\Companies\Console\RefreshTaxStatusCommand;
use Kern\Companies\Console\RefreshTaxStatusesCommand;
use Kern\Companies\Console\RunCommand;
use Kern\Companies\Console\SearchCommand;
use Kern\Companies\Contracts\HttpFetcher;
use Kern\Companies\Contracts\ObjectStore;
use Kern\Companies\Http\AllowlistedHttpFetcher;
use Kern\Companies\Ingestion\BulkUpsert;
use Kern\Companies\Ingestion\CompanyStandings;
use Kern\Companies\Ingestion\IngestionLedger;
use Kern\Companies\Ingestion\SnapshotSync;
use Kern\Companies\Reference\PlaceNames;
use Kern\Companies\Reference\ReferenceData;
use Kern\Companies\Scheduling\CaenScheduledRunner;
use Kern\Companies\Scheduling\MfinanteScheduledRunner;
use Kern\Companies\Scheduling\OnrcScheduledRunner;
use Kern\Companies\Scheduling\PayersScheduledRunner;
use Kern\Companies\Scheduling\ProcurementReportsScheduledRunner;
use Kern\Companies\Scheduling\SirutaScheduledRunner;
use Kern\Companies\Sources\DataGov\BulkFetch;
use Kern\Companies\Sources\DataGov\CkanClient;
use Kern\Companies\Sources\GeoNames\ImportCoordinates;
use Kern\Companies\Sources\Mfinante\ImportFinancials;
use Kern\Companies\Sources\Mfinante\ImportPayers;
use Kern\Companies\Sources\Onrc\CompanyMerge;
use Kern\Companies\Sources\Onrc\ImportAuthorizedCaen;
use Kern\Companies\Sources\Onrc\ImportCaenCodes;
use Kern\Companies\Sources\Onrc\ImportCompanies;
use Kern\Companies\Sources\Onrc\ImportCompanyStatus;
use Kern\Companies\Sources\Seap\DirectAcquisitionValues;
use Kern\Companies\Sources\Seap\ImportSeapReports;
use Kern\Companies\Sources\Seap\ProcurementRollup;
use Kern\Companies\Sources\Seap\ProcurementStats;
use Kern\Companies\Sources\Seap\SeapContractAssembly;
use Kern\Companies\Sources\Seap\SeapReportLoader;
use Kern\Companies\Sources\Siruta\ImportSiruta;
use Kern\Companies\Storage\DiskObjectStore;
use Laravel\Sanctum\Sanctum;

/**
 * The public record of a Romanian company (ADR 0032): its configuration, its tables, and — as the package
 * grows — its sources, its one scheduled task and its on-demand services. Its HTTP endpoints are not
 * registered here: the installing application mounts them, see {@see \Kern\Companies\Http\CompaniesRoutes}.
 *
 * The package depends on no concrete service: what it fetches with and stores raw answers in are the
 * {@see HttpFetcher} and {@see ObjectStore} contracts, bound here to the standalone implementations. An
 * installation that would rather fetch through its own client, or store on its own object storage, rebinds
 * them; nothing in the package's code names a binding.
 */
final class CompaniesServiceProvider extends ServiceProvider
{
    /** Loaded only while the module is on; the purge reads them from here to drop the tables they made. */
    public const string MIGRATIONS = __DIR__ . '/../database/migrations';

    /** How an API key names the account that owns it, in `companies_api_keys.tokenable_type`. */
    public const string ACCOUNT_MORPH = 'companies_account';

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/companies.php', 'companies');

        // Sanctum is here for the API keys only, which this module checks itself (AuthenticateApiKey). Its SPA
        // cookie route is for a different way of signing in that nothing here uses: it is not registered.
        $this->app->make(ConfigRepository::class)->set('sanctum.routes', false);

        $this->app->singleton(
            CompaniesModule::class,
            static fn (Application $app): CompaniesModule => CompaniesModule::read($app->make(ConfigRepository::class)),
        );

        // Read and validated once, at first use; a value missing or out of range fails then, by name.
        $this->app->singleton(
            CompaniesConfig::class,
            static fn (Application $app): CompaniesConfig => CompaniesConfig::read($app->make(ConfigRepository::class)),
        );

        $this->app->singleton(HttpFetcher::class, static function (Application $app): HttpFetcher {
            $http = $app->make(CompaniesConfig::class)->http;

            return new AllowlistedHttpFetcher($app->make(HttpFactory::class), $http->allowedHosts, $http->userAgent, $http->timeoutSeconds, $http->downloadTimeoutSeconds, $http->maxRedirects, $http->maxDownloadBytes);
        });

        // A relative download directory sits under the application's storage directory — on disk, where the
        // installation keeps its files — and an absolute one is taken as given.
        $this->app->singleton(BulkFetch::class, static function (Application $app): BulkFetch {
            $storage = $app->make(CompaniesConfig::class)->storage;

            return new BulkFetch(
                $app->make(HttpFetcher::class),
                $app->make(ObjectStore::class),
                $storage->downloadPath($app->storagePath()),
                $storage->downloadOrphanHours * 3600,
                $storage->keepCopies,
            );
        });

        $this->app->singleton(ObjectStore::class, static function (Application $app): ObjectStore {
            $storage = $app->make(CompaniesConfig::class)->storage;

            return new DiskObjectStore($app->make(FilesystemFactory::class), $storage->disk, $storage->prefix);
        });

        // A source adapter is handed only the section of configuration it needs, not the whole object.
        $this->app->singleton(HttpConfig::class, static fn (Application $app): HttpConfig => $app->make(CompaniesConfig::class)->http);
        $this->app->singleton(GeoNamesConfig::class, static fn (Application $app): GeoNamesConfig => $app->make(CompaniesConfig::class)->geoNames);
        $this->app->singleton(AnafConfig::class, static fn (Application $app): AnafConfig => $app->make(CompaniesConfig::class)->anaf);
        $this->app->singleton(PortalConfig::class, static fn (Application $app): PortalConfig => $app->make(CompaniesConfig::class)->portal);
        $this->app->singleton(StatusConfig::class, static fn (Application $app): StatusConfig => $app->make(CompaniesConfig::class)->status);
        $this->app->singleton(SearchConfig::class, static fn (Application $app): SearchConfig => $app->make(CompaniesConfig::class)->search);
        $this->app->singleton(ScheduleConfig::class, static fn (Application $app): ScheduleConfig => $app->make(CompaniesConfig::class)->schedule);
        $this->app->singleton(DataGovConfig::class, static fn (Application $app): DataGovConfig => $app->make(CompaniesConfig::class)->dataGov);
        $this->app->singleton(ProcurementChecksConfig::class, static fn (Application $app): ProcurementChecksConfig => $app->make(CompaniesConfig::class)->procurementChecks);
        $this->app->singleton(ElicitatieConfig::class, static fn (Application $app): ElicitatieConfig => $app->make(CompaniesConfig::class)->elicitatie);

        // The bulk importers are handed their own source's discovery recipe — not the whole configuration.
        $this->app->singleton(ImportCaenCodes::class, static fn (Application $app): ImportCaenCodes => new ImportCaenCodes(
            $app->make(CkanClient::class),
            $app->make(BulkFetch::class),
            $app->make(IngestionLedger::class),
            $app->make(BulkUpsert::class),
            $app->make(DataGovConfig::class),
            $app->make(CompaniesConfig::class)->onrc,
        ));
        $this->app->singleton(ImportCompanies::class, static fn (Application $app): ImportCompanies => new ImportCompanies(
            $app->make(CkanClient::class),
            $app->make(BulkFetch::class),
            $app->make(IngestionLedger::class),
            $app->make(CompanyMerge::class),
            $app->make(DataGovConfig::class),
            $app->make(CompaniesConfig::class)->onrc,
            $app->make(PlaceNames::class),
            $app->make(ReferenceData::class),
            $app->make(CompanyStandings::class),
        ));
        $this->app->singleton(ImportCompanyStatus::class, static fn (Application $app): ImportCompanyStatus => new ImportCompanyStatus(
            $app->make(CkanClient::class),
            $app->make(BulkFetch::class),
            $app->make(IngestionLedger::class),
            $app->make(SnapshotSync::class),
            $app->make(DataGovConfig::class),
            $app->make(CompaniesConfig::class)->onrc,
            $app->make(ReferenceData::class),
            $app->make(CompanyStandings::class),
        ));
        $this->app->singleton(ImportSiruta::class, static fn (Application $app): ImportSiruta => new ImportSiruta(
            $app->make(CkanClient::class),
            $app->make(BulkFetch::class),
            $app->make(IngestionLedger::class),
            $app->make(BulkUpsert::class),
            $app->make(DataGovConfig::class),
            $app->make(CompaniesConfig::class)->siruta,
            $app->make(ImportCoordinates::class),
            $app->make(PlaceNames::class),
        ));
        $this->app->singleton(ImportFinancials::class, static fn (Application $app): ImportFinancials => new ImportFinancials(
            $app->make(CkanClient::class),
            $app->make(BulkFetch::class),
            $app->make(IngestionLedger::class),
            $app->make(BulkUpsert::class),
            $app->make(DataGovConfig::class),
            $app->make(CompaniesConfig::class)->mfinante,
            $app->make(CompaniesConfig::class)->financialFiles,
            $app->make(ReferenceData::class),
        ));
        $this->app->singleton(ImportPayers::class, static fn (Application $app): ImportPayers => new ImportPayers(
            $app->make(CkanClient::class),
            $app->make(BulkFetch::class),
            $app->make(IngestionLedger::class),
            $app->make(BulkUpsert::class),
            $app->make(DataGovConfig::class),
            $app->make(CompaniesConfig::class)->payers,
            $app->make(PlaceNames::class),
        ));
        $this->app->singleton(ImportAuthorizedCaen::class, static fn (Application $app): ImportAuthorizedCaen => new ImportAuthorizedCaen(
            $app->make(CkanClient::class),
            $app->make(BulkFetch::class),
            $app->make(IngestionLedger::class),
            $app->make(SnapshotSync::class),
            $app->make(DataGovConfig::class),
            $app->make(CompaniesConfig::class)->onrc,
            $app->make(ReferenceData::class),
        ));
        $this->app->singleton(SeapReportLoader::class, static fn (Application $app): SeapReportLoader => new SeapReportLoader(
            $app->make(DatabaseManager::class),
            $app->make(BulkUpsert::class),
            $app->make(DataGovConfig::class),
            $app->make(CompaniesConfig::class)->procurement,
            $app->make(SeapContractAssembly::class),
        ));
        $this->app->singleton(ImportSeapReports::class, static fn (Application $app): ImportSeapReports => new ImportSeapReports(
            $app->make(CkanClient::class),
            $app->make(BulkFetch::class),
            $app->make(IngestionLedger::class),
            $app->make(BulkUpsert::class),
            $app->make(SeapReportLoader::class),
            $app->make(DirectAcquisitionValues::class),
            $app->make(ProcurementStats::class),
            $app->make(ProcurementRollup::class),
            $app->make(PlaceNames::class),
            $app->make(DatabaseManager::class),
            $app->make(CompaniesConfig::class)->procurement,
            $app->make(ReferenceData::class),
        ));

        // The scheduled sources, gathered under one tag; the watcher runs the set the configuration enables.
        // A new bulk source joins by being added here, with no change to the watcher.
        $this->app->tag([
            SirutaScheduledRunner::class,
            CaenScheduledRunner::class,
            PayersScheduledRunner::class,
            OnrcScheduledRunner::class,
            MfinanteScheduledRunner::class,
            ProcurementReportsScheduledRunner::class,
        ], RunCommand::TAG);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            // The purge is the one command the module keeps while off: it is how a switched-off module is removed.
            $this->commands([PurgeCommand::class]);
        }

        if (! $this->app->make(CompaniesModule::class)->enabled) {
            return;
        }

        $this->loadMigrationsFrom(self::MIGRATIONS);
        $this->declarePermissions();

        // API keys live in the module's own table, and name their owner by a stable alias, not a class name.
        Sanctum::usePersonalAccessTokenModel(ApiKey::class);
        Relation::morphMap([self::ACCOUNT_MORPH => Account::class]);

        if ($this->app->runningInConsole()) {
            $this->commands([
                RefreshTaxStatusCommand::class,
                RefreshStandingsCommand::class,
                RefreshTaxStatusesCommand::class,
                FetchProcurementDetailsCommand::class,
                FetchCompanyCasesCommand::class,
                SearchCommand::class,
                RunCommand::class,
                ImportOnrcCommand::class,
                ImportOnrcActivitiesCommand::class,
                ImportReferencesCommand::class,
                ImportFinancialsCommand::class,
                ImportProcurementReportsCommand::class,
            ]);
        }

        $this->registerSchedule();
    }

    /**
     * The module's permissions join the installation's catalogue (`access.permissions`, read by
     * `kern:access:sync`) as a group of their own, only while the module is on. No role names them: SUPER_ADMIN
     * holds them through its `*`, and no other role is meant to see the companies at all.
     */
    private function declarePermissions(): void
    {
        $config = $this->app->make(ConfigRepository::class);

        if (! is_array($config->get('access.permissions'))) {
            return;
        }

        $config->set('access.permissions.companies', [CompaniesModule::PERMISSION_VIEW, CompaniesModule::PERMISSION_MANAGE]);
    }

    /**
     * Register the one daily task — only when the configuration enables it, so a standalone install or a
     * test never schedules a fetch it did not ask for. The task is the watcher; it advances the enabled
     * scheduled sources.
     */
    private function registerSchedule(): void
    {
        // When the schedule is built, not at boot: only `schedule:*` resolves it, so only they read and
        // validate the schedule's configuration.
        $this->callAfterResolving(Schedule::class, function (Schedule $scheduler): void {
            $schedule = $this->app->make(ScheduleConfig::class);

            if (! $schedule->enabled || $schedule->sources === []) {
                return;
            }

            $scheduler->command(RunCommand::class)
                ->dailyAt($schedule->time)
                ->withoutOverlapping()
                ->onOneServer();
        });
    }
}
