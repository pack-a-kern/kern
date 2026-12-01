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
