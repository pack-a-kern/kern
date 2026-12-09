<?php

declare(strict_types=1);

namespace Kern\Companies\Tests;

use Kern\Companies\CompaniesServiceProvider;
use Kern\Companies\Http\CompaniesRoutes;
use Kern\Companies\Tests\Support\OperatorGate;
use Orchestra\Testbench\TestCase as Testbench;

/**
 * The package on its own — the standalone binding, nothing of the stack. It runs on SQLite in memory, so
 * the record's schema and models are shown to stand up with no platform, no legislation and no Postgres.
 * The Postgres-only trigram indexes are guarded off here; the embedded suite, which runs on Postgres,
 * covers those.
 */
abstract class TestCase extends Testbench
{
    /** @return list<class-string> */
    protected function getPackageProviders($app): array
    {
        return [CompaniesServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);
        $app['config']->set('cache.default', 'array');
        $app['config']->set('queue.default', 'sync');

        // The package's configuration, as .env.example sets it — the suite runs on this, never on the
        // stack's environment. A test of a missing or wrong value changes a single key of it.
        $app['config']->set('companies.enabled', true);
        $app['config']->set('companies.http.user_agent', 'TaxOS-Companies-Test/1.0');
        $app['config']->set('companies.http.timeout_seconds', 30);
        $app['config']->set('companies.http.download_timeout_seconds', 1500);
        $app['config']->set('companies.http.max_redirects', 3);
        $app['config']->set('companies.http.max_download_bytes', 1048576);
        $app['config']->set('companies.http.allowed_hosts', 'example.test,webservicesp.anaf.ro,data.gov.ro,e-licitatie.ro');
        $app['config']->set('companies.storage.disk', 'companies-test');
        $app['config']->set('companies.storage.prefix', 'companies');
        $app['config']->set('companies.storage.download_dir', sys_get_temp_dir() . '/companies-test-downloads');
        $app['config']->set('companies.storage.download_orphan_hours', 24);
        $app['config']->set('companies.storage.keep_copies', 3);
        $app['config']->set('companies.anaf.tva_url', 'https://webservicesp.anaf.ro/api/PlatitorTvaRest/v9/tva');
        $app['config']->set('companies.anaf.batch_size', 100);
        $app['config']->set('companies.anaf.status_ttl_days', 60);
        $app['config']->set('companies.anaf.refresh_per_run', 5000);
        $app['config']->set('companies.anaf.request_interval_seconds', 1);
        // Off, so opening a company in a test never reaches out; the tests of the live check turn it on.
        $app['config']->set('companies.anaf.live', false);
        $app['config']->set('companies.anaf.live_wait_seconds', 0);
        $app['config']->set('companies.elicitatie.base_url', 'https://www.e-licitatie.ro');
        $app['config']->set('companies.elicitatie.user_agent', 'Mozilla/5.0 (Test) Chrome/143.0.0.0');
        $app['config']->set('companies.elicitatie.referer', 'https://www.e-licitatie.ro/');
        $app['config']->set('companies.elicitatie.request_interval_seconds', 1);
        // Off, so opening a record in a test never reaches out; the tests of the live read turn it on.
        $app['config']->set('companies.elicitatie.live', false);
        $app['config']->set('companies.elicitatie.live_wait_seconds', 0);
        $app['config']->set('companies.elicitatie.refresh_hours', 24);
        $app['config']->set('companies.elicitatie.not_found_retry_days', '1,7,30');
        $app['config']->set('companies.elicitatie.pause_minutes', 60);
        $app['config']->set('companies.elicitatie.max_failures', 3);
        $app['config']->set('companies.elicitatie.per_run', 100);
        $app['config']->set('companies.portal.query_url', 'http://portalquery.just.ro/Query.asmx');
        $app['config']->set('companies.portal.max_cases', 1000);
        $app['config']->set('companies.portal.refresh_hours', 24);
        $app['config']->set('companies.portal.lookups_per_minute', 30);
        $app['config']->set('companies.search.max_results', 50);
        $app['config']->set('companies.search.min_term_length', 3);
        $app['config']->set('companies.status.recent_runs', 5);
        $app['config']->set('companies.status.files_per_page', 10);
        $app['config']->set('companies.api.failed_keys_per_minute', 30);
        $app['config']->set('companies.search.profile_contracts', 20);
        $app['config']->set('companies.schedule.enabled', true);
        $app['config']->set('companies.schedule.time', '05:30');
        $app['config']->set('companies.schedule.sources', 'siruta');
        $app['config']->set('companies.datagov.ckan_base_url', 'https://data.gov.ro');
        $app['config']->set('companies.datagov.search_rows', 20);
        $app['config']->set('companies.datagov.write_chunk', 1000);
        $app['config']->set('companies.datagov.snapshot_max_removed_percent', 10);
        $app['config']->set('companies.onrc.dataset_query', 'Firme înregistrate la Registrul Comerțului');
        $app['config']->set('companies.onrc.nomenclature_query', 'Nomenclatoare utilizate în decodificarea stării firmei');
        $app['config']->set('companies.onrc.format_preference', 'csv');
        $app['config']->set('companies.onrc.delimiter', '^');
        $app['config']->set('companies.onrc.publishers', 'onrc');
        $app['config']->set('companies.siruta.dataset_query', 'SIRUTA');
        $app['config']->set('companies.siruta.format_preference', 'csv');
        $app['config']->set('companies.siruta.delimiter', ';');
        $app['config']->set('companies.siruta.publishers', 'institutul-national-de-statistica');
        $app['config']->set('companies.geonames.country_file_url', 'https://download.geonames.org/export/dump/RO.zip');
        $app['config']->set('companies.geonames.min_located_percent', 90);
        $app['config']->set('companies.mfinante.dataset_query', 'Situațiile financiare');
        $app['config']->set('companies.mfinante.format_preference', 'txt');
        $app['config']->set('companies.mfinante.delimiter', ',');
        $app['config']->set('companies.mfinante.publishers', 'mfp');
        $app['config']->set('companies.mfinante.files', 'web_uu_an:web_uu,web_ir:web_ir');
        $app['config']->set('companies.payers.dataset_query', 'Date de identificare plătitori');
        $app['config']->set('companies.payers.format_preference', 'txt,csv');
        $app['config']->set('companies.payers.delimiter', '^');
        $app['config']->set('companies.payers.publishers', 'mfp');
        $app['config']->set('companies.procurement.dataset_query', 'Achiziții publice');
        $app['config']->set('companies.procurement.format_preference', 'xlsx,ods');
        $app['config']->set('companies.procurement.delimiter', ',');
        $app['config']->set('companies.procurement.publishers', 'agentia-pentru-agenda-digitala-a-romaniei');
        $app['config']->set('companies.procurement.write_chunk', 2);   // tiny, so every import crosses several batches
        $app['config']->set('companies.procurement.suspect_above_lei', 1000000);
        $app['config']->set('companies.procurement.correction_days', 45);
        $app['router']->aliasMiddleware('companies-test-operator', OperatorGate::class);
    }

    /**
     * The endpoints mounted as an installation would: under a prefix of its choosing, the status behind its
     * own operator check (here {@see OperatorGate}), the lookups open — and again behind an API key.
     */
    protected function defineRoutes($router): void
    {
        $router->prefix('api/companies')->group(static fn () => CompaniesRoutes::summary());
        $router->prefix('api/companies')->group(static fn () => CompaniesRoutes::lookups());
        $router->prefix('api/companies')->middleware('companies-test-operator')->group(static fn () => CompaniesRoutes::status());
        $router->prefix('api/keyed/companies')->middleware(CompaniesRoutes::API_KEY_MIDDLEWARE)->group(static fn () => CompaniesRoutes::lookups());
    }
}
