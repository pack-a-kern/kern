<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Kern\Companies\Contracts\HttpFetcher;
use Kern\Companies\Models\CompanyCase;
use Kern\Companies\Sources\Portal\FetchCompanyCases;

it('fetches, stores and attributes a company court cases without keeping party names', function (): void {
    Storage::fake('companies-test');
    app()->instance(HttpFetcher::class, fakePortal(portalXml()));

    $kept = app(FetchCompanyCases::class)->fetch('12345678', 'EXEMPLU HERASTRAU SRL');

    expect($kept)->toBe(2)
        ->and(CompanyCase::query()->count())->toBe(2);

    $case = CompanyCase::query()->where('case_number', '4443/3/2024')->sole();

    expect($case->cui)->toBe('12345678')
        ->and($case->company_role)->toBe('Debitor')
        ->and($case->party_count)->toBe(2)
        ->and($case->source)->toBe('portal');

    // The portal's answer itself is not kept: it names every party, private persons among them.
    expect(Storage::disk('companies-test')->allFiles())->toBe([]);
});

it('re-fetches a company without duplicating its cases', function (): void {
    Storage::fake('companies-test');
    app()->instance(HttpFetcher::class, fakePortal(portalXml()));

    $fetch = app(FetchCompanyCases::class);
    $fetch->fetch('12345678', 'EXEMPLU HERASTRAU SRL');
    $fetch->fetch('12345678', 'EXEMPLU HERASTRAU SRL');

    expect(CompanyCase::query()->count())->toBe(2);
});
