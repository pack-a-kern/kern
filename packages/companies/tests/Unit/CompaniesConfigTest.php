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
                'allowed_hosts' => 'E-licitatie.ro, e-licitatie.ro ,Istoric.e-licitatie.ro',
            ],
            'storage' => ['disk' => 'companies', 'prefix' => 'companies'],
            'elicitatie' => [
                'base_url' => 'http://e-licitatie.ro',
                'historic_base_url' => 'http://istoric.e-licitatie.ro',
                'page_size' => 2000,
                'write_chunk' => 500,
            ],
            'anaf' => [
                'tva_url' => 'https://webservicesp.anaf.ro/api/PlatitorTvaRest/v9/tva',
                'batch_size' => 100,
                'status_ttl_days' => 7,
            ],
            'portal' => ['query_url' => 'http://portalquery.just.ro/Query.asmx', 'max_cases' => 1000],
            'search' => ['max_results' => 50, 'profile_contracts' => 20],
            'schedule' => ['enabled' => true, 'time' => '05:30', 'sources' => 'elicitatie'],
            'reference' => ['load_chunk' => 1000],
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
        ->and($config->http->allowedHosts)->toBe(['e-licitatie.ro', 'istoric.e-licitatie.ro'])
        ->and($config->storage->disk)->toBe('companies');
});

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
    $config = CompaniesConfig::read(companiesConfig(['companies.schedule.sources' => 'elicitatie, elicitatie']));

    expect($config->schedule->enabled)->toBeTrue()
        ->and($config->schedule->time)->toBe('05:30')
        ->and($config->schedule->sources)->toHaveCount(1)
        ->and($config->schedule->runs(\Kern\Companies\Enums\SourceName::ELicitatie))->toBeTrue();
});

it('allows an empty schedule (nothing to run)', function (): void {
    $config = CompaniesConfig::read(companiesConfig(['companies.schedule.sources' => '']));

    expect($config->schedule->sources)->toBe([]);
});

it('fails on an unknown scheduled source', function (): void {
    expect(fn () => CompaniesConfig::read(companiesConfig(['companies.schedule.sources' => 'elicitatie,nope'])))
        ->toThrow(InvalidArgumentException::class, 'COMPANIES_SCHEDULE_SOURCES');
});

it('fails on a malformed schedule time', function (): void {
    expect(fn () => CompaniesConfig::read(companiesConfig(['companies.schedule.time' => '5am'])))
        ->toThrow(InvalidArgumentException::class, 'COMPANIES_SCHEDULE_TIME');
});
