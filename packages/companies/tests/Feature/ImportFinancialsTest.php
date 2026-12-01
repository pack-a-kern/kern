<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Kern\Companies\Contracts\HttpFetcher;
use Kern\Companies\Http\FetchResponse;
use Kern\Companies\Models\CompanyFinancial;
use Kern\Companies\Sources\Mfinante\ImportFinancials;

function financialsTxt(): string
{
    $header = ['CUI', 'CAEN', 'I1', 'I2', 'I3', 'I4', 'I5', 'I6', 'I7', 'I8', 'I9', 'I10',
        'I11', 'I12', 'I13', 'I14', 'I15', 'I16', 'I17', 'I18', 'I19', 'I20'];

    $rows = [
        // NORDIS: turnover (I13)=800884, net profit (I18)=104292, equity (I10)=196299, liabilities (I7)=-57091, employees (I20)=2
        ['43314643', '4110', '52408', '153399', '1570', '144257', '7572', '', '-57091', '66599', '', '196299', '200', '', '800884', '900000', '795708', '104292', '0', '104292', '0', '2'],
        // A filing with no fiscal code — skipped.
        ['0', '111', '1', '2', '3', '4', '5', '', '7', '', '', '10', '', '', '13', '14', '15', '16', '', '18', '', '3'],
    ];

    return implode(',', $header) . "\n" . implode("\n", array_map(static fn (array $r): string => implode(',', $r), $rows)) . "\n";
}

function financialsFetcher(): HttpFetcher
{
    return new class () implements HttpFetcher {
        public function get(string $url, array $headers = []): FetchResponse
        {
            return new FetchResponse(200, json_encode(['result' => ['results' => [[
                'id' => 'ds-sf', 'title' => 'Situațiile financiare 2024', 'metadata_modified' => '2025-07-23T00:00:00',
                'resources' => [
                    ['id' => 'uu', 'format' => 'TXT', 'url' => 'https://data.gov.ro/d/x/resource/uu/download/WEB_UU_AN2024.txt', 'last_modified' => '2025-07-23T00:00:00', 'size' => 100],
                ],
            ]]]], JSON_THROW_ON_ERROR));
        }

        public function post(string $url, string $body, array $headers = []): FetchResponse
        {
            throw new RuntimeException('not used');
        }

        public function download(string $url, string $destPath, array $headers = []): FetchResponse
        {
            file_put_contents($destPath, financialsTxt());

            return new FetchResponse(200, '');
        }
    };
}

it('imports the yearly company accounts, skipping filings with no CUI', function (): void {
    Storage::fake('companies-test');
    app()->instance(HttpFetcher::class, financialsFetcher());

    $run = app(ImportFinancials::class)->import();

    expect($run->rows_written)->toBe(1)
        ->and(CompanyFinancial::query()->count())->toBe(1);

    $accounts = CompanyFinancial::query()->where('cui', '43314643')->sole();

    expect($accounts->fiscal_year)->toBe(2024)
        ->and($accounts->caen_code)->toBe('4110')
        ->and($accounts->turnover_lei)->toBe(800884)
        ->and($accounts->net_profit_lei)->toBe(104292)
        ->and($accounts->equity_lei)->toBe(196299)
        ->and($accounts->liabilities_lei)->toBe(-57091)   // signed figures are kept
        ->and($accounts->employees)->toBe(2);

    expect(Storage::disk('companies-test')->allFiles('companies/datagov/mfinante'))->not->toBeEmpty();
});
