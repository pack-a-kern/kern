<?php

declare(strict_types=1);

namespace Kern\Companies\Tests;

use Kern\Companies\CompaniesServiceProvider;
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
        $app['config']->set('companies.http.user_agent', 'TaxOS-Companies-Test/1.0');
        $app['config']->set('companies.http.timeout_seconds', 30);
        $app['config']->set('companies.http.allowed_hosts', 'example.test,e-licitatie.ro,data.gov.ro');
        $app['config']->set('companies.storage.disk', 'companies-test');
        $app['config']->set('companies.storage.prefix', 'companies');
        $app['config']->set('companies.elicitatie.base_url', 'http://e-licitatie.ro');
        $app['config']->set('companies.elicitatie.historic_base_url', 'http://istoric.e-licitatie.ro');
        $app['config']->set('companies.elicitatie.page_size', 2000);
        $app['config']->set('companies.elicitatie.write_chunk', 500);
        $app['config']->set('companies.anaf.tva_url', 'https://webservicesp.anaf.ro/api/PlatitorTvaRest/v9/tva');
        $app['config']->set('companies.anaf.batch_size', 100);
        $app['config']->set('companies.anaf.status_ttl_days', 7);
        $app['config']->set('companies.portal.query_url', 'http://portalquery.just.ro/Query.asmx');
        $app['config']->set('companies.portal.max_cases', 1000);
        $app['config']->set('companies.search.max_results', 50);
        $app['config']->set('companies.search.profile_contracts', 20);
        $app['config']->set('companies.schedule.enabled', true);
        $app['config']->set('companies.schedule.time', '05:30');
        $app['config']->set('companies.schedule.sources', 'elicitatie');
        $app['config']->set('companies.reference.load_chunk', 1000);
        $app['config']->set('companies.datagov.ckan_base_url', 'https://data.gov.ro');
        $app['config']->set('companies.datagov.search_rows', 20);
        $app['config']->set('companies.datagov.write_chunk', 1000);
        $app['config']->set('companies.onrc.dataset_query', 'Firme înregistrate la Registrul Comerțului');
        $app['config']->set('companies.onrc.nomenclature_query', 'Nomenclatoare utilizate în decodificarea stării firmei');
        $app['config']->set('companies.onrc.format_preference', 'csv');
        $app['config']->set('companies.onrc.delimiter', '^');
        $app['config']->set('companies.siruta.dataset_query', 'SIRUTA');
        $app['config']->set('companies.siruta.format_preference', 'csv');
        $app['config']->set('companies.siruta.delimiter', ';');
        $app['config']->set('companies.mfinante.dataset_query', 'Situațiile financiare');
        $app['config']->set('companies.mfinante.format_preference', 'txt');
        $app['config']->set('companies.mfinante.delimiter', ',');
        $app['config']->set('companies.procurement.dataset_query', 'Achiziții publice');
        $app['config']->set('companies.procurement.format_preference', 'xlsx');
        $app['config']->set('companies.procurement.delimiter', ',');
        $app['config']->set('companies.endpoints.enabled', true);
        $app['config']->set('companies.endpoints.prefix', 'api');
        $app['config']->set('companies.endpoints.middleware', '');
    }
}
