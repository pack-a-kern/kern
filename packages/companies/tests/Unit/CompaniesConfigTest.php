<?php

declare(strict_types=1);

use Illuminate\Config\Repository;
use Kern\Companies\Config\CompaniesConfig;

/** A whole, valid configuration; a test of a wrong value changes a single key of it. */
function companiesConfig(array $overrides = []): Repository
{
    $base = [
        'companies' => [
            'http' => [
                'user_agent' => 'TaxOS-Companies/1.0',
                'timeout_seconds' => 30,
                'download_timeout_seconds' => 1500,
                'max_redirects' => 3,
                'max_download_bytes' => 2147483648,
                'allowed_hosts' => 'Data.gov.ro, data.gov.ro ,WebServicesP.anaf.ro',
            ],
            'storage' => ['disk' => 'companies', 'prefix' => 'companies', 'download_dir' => 'app/companies-downloads', 'download_orphan_hours' => 24, 'keep_copies' => 3],
            'anaf' => [
                'tva_url' => 'https://webservicesp.anaf.ro/api/PlatitorTvaRest/v9/tva',
                'batch_size' => 100,
                'status_ttl_days' => 60,
                'refresh_per_run' => 5000,
                'request_interval_seconds' => 3,
                'live' => 'true',
                'live_wait_seconds' => 5,
            ],
            'elicitatie' => [
                'base_url' => 'https://www.e-licitatie.ro/', 'user_agent' => 'Mozilla/5.0 Chrome/143.0.0.0', 'referer' => 'https://www.e-licitatie.ro/',
                'request_interval_seconds' => 3, 'live' => 'true', 'live_wait_seconds' => 5, 'refresh_hours' => 24,
                'not_found_retry_days' => ' 1, 7,30', 'pause_minutes' => 60, 'max_failures' => 6, 'per_run' => 100,
            ],
            'portal' => ['query_url' => 'http://portalquery.just.ro/Query.asmx', 'max_cases' => 1000, 'refresh_hours' => 24, 'lookups_per_minute' => 30],
            'search' => ['max_results' => 50, 'profile_contracts' => 20, 'min_term_length' => 3],
            'status' => ['recent_runs' => 5, 'files_per_page' => 10],
            'api' => ['failed_keys_per_minute' => 30],
            'schedule' => ['enabled' => true, 'time' => '05:30', 'sources' => 'seap_od'],
            'reference' => ['load_chunk' => 1000],
            'datagov' => ['ckan_base_url' => 'https://data.gov.ro', 'search_rows' => 20, 'write_chunk' => 1000, 'snapshot_max_removed_percent' => 10],
            'onrc' => ['dataset_query' => 'Firme', 'nomenclature_query' => 'Nomenclatoare', 'format_preference' => 'csv', 'delimiter' => '^', 'publishers' => 'onrc'],
            'siruta' => ['dataset_query' => 'SIRUTA', 'format_preference' => 'csv,xlsx', 'delimiter' => ';', 'publishers' => 'institutul-national-de-statistica'],
            'geonames' => ['country_file_url' => 'https://download.geonames.org/export/dump/RO.zip', 'min_located_percent' => 90],
            'payers' => ['dataset_query' => 'Date de identificare plătitori', 'format_preference' => 'txt,csv', 'delimiter' => '^', 'publishers' => 'mfp'],
            'mfinante' => ['dataset_query' => 'Situațiile financiare', 'format_preference' => 'txt', 'delimiter' => ',', 'publishers' => ' MFP , mfp,', 'files' => ' WEB_UU_AN:web_uu_an , web_ir_an:web_ir_,'],
            'procurement' => ['dataset_query' => 'Achiziții publice', 'format_preference' => 'xlsx', 'delimiter' => ',', 'publishers' => 'agentia-pentru-agenda-digitala-a-romaniei', 'suspect_above_lei' => 1000000, 'correction_days' => 45],
        ],
    ];

    foreach ($overrides as $key => $value) {
        data_set($base, $key, $value);
    }

    return new Repository($base);
}

it('reads a valid configuration, lower-casing and de-duplicating hosts', function (): void {
    $config = CompaniesConfig::read(companiesConfig());

    expect($config->http->userAgent)->toBe('TaxOS-Companies/1.0')
        ->and($config->http->timeoutSeconds)->toBe(30)
        ->and($config->http->allowedHosts)->toBe(['data.gov.ro', 'webservicesp.anaf.ro'])
        ->and($config->storage->disk)->toBe('companies');
});

it('reads e-licitatie\'s settings: the base without its trailing slash, the not-found retries in order', function (): void {
    $config = CompaniesConfig::read(companiesConfig())->elicitatie;

    expect($config->baseUrl)->toBe('https://www.e-licitatie.ro')
        ->and($config->live)->toBeTrue()
        ->and($config->notFoundRetryDays)->toBe([1, 7, 30])
        ->and(CompaniesConfig::read(companiesConfig(['companies.elicitatie.not_found_retry_days' => '']))->elicitatie->notFoundRetryDays)->toBe([]);
});

it('fails on not-found retries that are not days from 1 to 365', function (string $days): void {
    expect(fn () => CompaniesConfig::read(companiesConfig(['companies.elicitatie.not_found_retry_days' => $days])))
        ->toThrow(InvalidArgumentException::class, 'COMPANIES_ELICITATIE_NOT_FOUND_RETRY_DAYS');
})->with(['0', '1,,7', '400', '1;7', '-1', '1.5']);

it('fails naming a missing variable', function (): void {
    expect(fn () => CompaniesConfig::read(companiesConfig(['companies.http.user_agent' => null])))
        ->toThrow(InvalidArgumentException::class, 'COMPANIES_HTTP_USER_AGENT');
});

it('fails when the timeout is out of range', function (): void {
    expect(fn () => CompaniesConfig::read(companiesConfig(['companies.http.timeout_seconds' => 0])))
        ->toThrow(InvalidArgumentException::class, 'COMPANIES_HTTP_TIMEOUT_SECONDS');
});

it('fails when no host is allowed', function (): void {
    expect(fn () => CompaniesConfig::read(companiesConfig(['companies.http.allowed_hosts' => '  '])))
        ->toThrow(InvalidArgumentException::class, 'COMPANIES_HTTP_ALLOWED_HOSTS');
});

it('reads the schedule, its sources as a de-duplicated source set', function (): void {
    $config = CompaniesConfig::read(companiesConfig(['companies.schedule.sources' => 'seap_od, seap_od']));

    expect($config->schedule->enabled)->toBeTrue()
        ->and($config->schedule->time)->toBe('05:30')
        ->and($config->schedule->sources)->toHaveCount(1)
        ->and($config->schedule->runs(\Kern\Companies\Enums\SourceName::SeapOpenData))->toBeTrue();
});

it('allows an empty schedule (nothing to run)', function (): void {
    $config = CompaniesConfig::read(companiesConfig(['companies.schedule.sources' => '']));

    expect($config->schedule->sources)->toBe([]);
});

it('fails on an unknown scheduled source', function (): void {
    expect(fn () => CompaniesConfig::read(companiesConfig(['companies.schedule.sources' => 'seap_od,nope'])))
        ->toThrow(InvalidArgumentException::class, 'COMPANIES_SCHEDULE_SOURCES');
});

it('fails on a malformed schedule time', function (): void {
    expect(fn () => CompaniesConfig::read(companiesConfig(['companies.schedule.time' => '5am'])))
        ->toThrow(InvalidArgumentException::class, 'COMPANIES_SCHEDULE_TIME');
});

it('reads a bulk source recipe, its format preference in order', function (): void {
    $config = CompaniesConfig::read(companiesConfig());

    expect($config->onrc->datasetQuery)->toBe('Firme')
        ->and($config->onrc->nomenclatureQuery)->toBe('Nomenclatoare')
        ->and($config->siruta->nomenclatureQuery)->toBeNull()
        ->and($config->onrc->delimiter)->toBe('^')
        ->and($config->siruta->formatPreference)->toBe(['csv', 'xlsx'])
        ->and($config->dataGov->ckanBaseUrl)->toBe('https://data.gov.ro');
});

it('reads a wide source\'s own write batch, and refuses one out of range', function (): void {
    expect(CompaniesConfig::read(companiesConfig(['companies.procurement.write_chunk' => '5000']))->procurement->writeChunk)->toBe(5000)
        ->and(CompaniesConfig::read(companiesConfig())->onrc->writeChunk)->toBeNull()
        ->and(fn () => CompaniesConfig::read(companiesConfig(['companies.procurement.write_chunk' => '0'])))
        ->toThrow(InvalidArgumentException::class, 'COMPANIES_PROCUREMENT_WRITE_CHUNK');
});

it('refuses a format preference that names the unstreamable .xls', function (): void {
    expect(fn () => CompaniesConfig::read(companiesConfig(['companies.siruta.format_preference' => 'csv,xls'])))
        ->toThrow(InvalidArgumentException::class, 'COMPANIES_SIRUTA_FORMAT_PREFERENCE');
});

it('fails on a multi-character delimiter', function (): void {
    expect(fn () => CompaniesConfig::read(companiesConfig(['companies.siruta.delimiter' => '::'])))
        ->toThrow(InvalidArgumentException::class, 'COMPANIES_SIRUTA_DELIMITER');
});

it('reads the Ministry of Finance files as data:dictionary pairs, and refuses a malformed one', function (): void {
    $files = CompaniesConfig::read(companiesConfig())->financialFiles;

    expect(array_map(static fn ($file): array => [$file->data, $file->dictionary], $files))
        ->toBe([['web_uu_an', 'web_uu_an'], ['web_ir_an', 'web_ir_']]);

    foreach (['web_uu_an', 'web_uu_an:', 'a:b:c', 'web/../x:y', ' , '] as $bad) {
        expect(fn () => CompaniesConfig::read(companiesConfig(['companies.mfinante.files' => $bad])))
            ->toThrow(InvalidArgumentException::class, 'COMPANIES_MFINANTE_FILES');
    }
});

it('reads a source\'s publishers as a trimmed, lower-cased, de-duplicated list, and requires one', function (): void {
    expect(CompaniesConfig::read(companiesConfig())->mfinante->publishers)->toBe(['mfp']);

    expect(fn () => CompaniesConfig::read(companiesConfig(['companies.siruta.publishers' => ' , '])))
        ->toThrow(InvalidArgumentException::class, 'COMPANIES_SIRUTA_PUBLISHERS must name at least one publisher');
});

it('refuses a storage prefix or download folder that is not the module\'s own, since the purge empties it', function (string $key, string $value, string $var): void {
    expect(fn () => CompaniesConfig::read(companiesConfig([$key => $value])))
        ->toThrow(InvalidArgumentException::class, $var);
})->with([
    'the prefix as a dot' => ['companies.storage.prefix', '.', 'COMPANIES_STORAGE_PREFIX'],
    'the prefix climbing out' => ['companies.storage.prefix', 'companies/../other', 'COMPANIES_STORAGE_PREFIX'],
    'the prefix absolute' => ['companies.storage.prefix', '/companies', 'COMPANIES_STORAGE_PREFIX'],
    'the downloads at the root' => ['companies.storage.download_dir', '/', 'COMPANIES_STORAGE_DOWNLOAD_DIR'],
    'the downloads in /tmp itself' => ['companies.storage.download_dir', '/tmp', 'COMPANIES_STORAGE_DOWNLOAD_DIR'],
    'the downloads as the storage folder' => ['companies.storage.download_dir', '.', 'COMPANIES_STORAGE_DOWNLOAD_DIR'],
    'the downloads climbing out' => ['companies.storage.download_dir', 'app/../..', 'COMPANIES_STORAGE_DOWNLOAD_DIR'],
]);

it('takes a dedicated download folder, relative or two folders deep', function (string $value): void {
    expect(CompaniesConfig::read(companiesConfig(['companies.storage.download_dir' => $value]))->storage->downloadDir)->toBe($value);
})->with(['app/companies-downloads', '/tmp/companies-downloads']);

it('reads the invalid-key allowance, and refuses none', function (): void {
    expect(CompaniesConfig::read(companiesConfig())->api->failedKeysPerMinute)->toBe(30)
        ->and(fn () => CompaniesConfig::read(companiesConfig(['companies.api.failed_keys_per_minute' => 0])))
        ->toThrow(InvalidArgumentException::class, 'COMPANIES_API_FAILED_KEYS_PER_MINUTE');
});
