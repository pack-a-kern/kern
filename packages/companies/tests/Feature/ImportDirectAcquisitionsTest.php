<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Kern\Companies\Contracts\HttpFetcher;
use Kern\Companies\Enums\ProcurementKind;
use Kern\Companies\Http\FetchResponse;
use Kern\Companies\Models\CompanyProcurement;
use Kern\Companies\Models\CompanyProcurementStat;
use Kern\Companies\Sources\ELicitatie\ImportDirectAcquisitions;

/** A fetcher that answers every POST with one fixed page, and counts the calls. */
function fakeELicitatie(string $body): HttpFetcher
{
    return new class ($body) implements HttpFetcher {
        public int $calls = 0;

        public function __construct(private string $body)
        {
        }

        public function get(string $url, array $headers = []): FetchResponse
        {
            throw new RuntimeException('not used');
        }

        public function download(string $url, string $destPath, array $headers = []): FetchResponse
        {
            file_put_contents($destPath, $this->body);

            return new FetchResponse(200, '');
        }

        public function post(string $url, string $body, array $headers = []): FetchResponse
        {
            $this->calls++;

            return new FetchResponse(200, $this->body);
        }
    };
}

function elicitatiePage(): string
{
    return json_encode([
        'total' => 2,
        'items' => [
            [
                'directAcquisitionId' => 103014624,
                'directAcquisitionName' => 'Lucrari de reparatii',
                'sysDirectAcquisitionState' => ['text' => 'Conditii refuzate'],
                'uniqueIdentificationCode' => 'DA22736318',
                'cpvCode' => '45453000-7 - Lucrari de reparatii (Rev.2)',
                'publicationDate' => '2020-07-15T10:00:00+03:00',
                'finalizationDate' => '2020-07-15T12:00:00+03:00',
                'supplier' => 'RO24749102 CIOCOIU CONSTRUCT S.R.L.',
                'contractingAuthority' => '2613923 COLEGIUL TEHNIC DANUBIANA',
                'estimatedValueRon' => 22438.2,
                'closingValue' => 200000,
            ],
            [
                'directAcquisitionId' => 103014625,
                'directAcquisitionName' => 'Servicii de consultanta',
                'sysDirectAcquisitionState' => ['text' => 'Finalizata'],
                'uniqueIdentificationCode' => 'DA22736319',
                'cpvCode' => '79400000-8 - Consultanta',
                'finalizationDate' => '2020-07-15T13:00:00+03:00',
                'supplier' => 'N/A',
                'contractingAuthority' => '2613923 COLEGIUL TEHNIC DANUBIANA',
                'estimatedValueRon' => 100.5,
                'closingValue' => null,
            ],
        ],
    ], JSON_THROW_ON_ERROR);
}

it('ingests a day: rows, evidence and the per-company roll-up', function (): void {
    Storage::fake('companies-test');
    $fetcher = fakeELicitatie(elicitatiePage());
    app()->instance(HttpFetcher::class, $fetcher);

    $written = app(ImportDirectAcquisitions::class)->importDay('2020-07-15');

    expect($written)->toBe(2)
        ->and($fetcher->calls)->toBe(1)
        ->and(CompanyProcurement::query()->count())->toBe(2);

    $record = CompanyProcurement::query()->where('external_id', '103014624')->sole();

    expect($record->kind)->toBe(ProcurementKind::DirectAcquisition)
        ->and($record->supplier_cui)->toBe('24749102')
        ->and($record->supplier_name)->toBe('CIOCOIU CONSTRUCT S.R.L.')
        ->and($record->cpv_code)->toBe('45453000-7')
        ->and($record->estimated_value_bani)->toBe(2243820)
        ->and($record->closing_value_bani)->toBe(20000000)
        ->and($record->source)->toBe('elicitatie')
        ->and($record->raw_object_key)->toBe('elicitatie/direct/2020-07-15/page-0.json');

    Storage::disk('companies-test')->assertExists('companies/elicitatie/direct/2020-07-15/page-0.json');

    // Only the record with a supplier CUI rolls up; "N/A" has none.
    expect(CompanyProcurementStat::query()->count())->toBe(1);
    $stat = CompanyProcurementStat::query()->sole();
    expect($stat->cui)->toBe('24749102')
        ->and($stat->contracts_count)->toBe(1)
        ->and($stat->total_value_bani)->toBe(2243820);
});

it('re-reads a day without duplicating', function (): void {
    Storage::fake('companies-test');
    app()->instance(HttpFetcher::class, fakeELicitatie(elicitatiePage()));

    $import = app(ImportDirectAcquisitions::class);
    $import->importDay('2020-07-15');
    $import->importDay('2020-07-15');

    expect(CompanyProcurement::query()->count())->toBe(2)
        ->and(CompanyProcurementStat::query()->where('cui', '24749102')->sole()->contracts_count)->toBe(1);
});
