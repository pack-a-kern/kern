<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Kern\Companies\Contracts\HttpFetcher;
use Kern\Companies\Http\FetchResponse;
use Kern\Companies\Models\CompanyFinancial;
use Kern\Companies\Sources\Mfinante\ImportFinancials;

/**
 * The dictionary the Ministry ships beside the data (no header, `label;iN`). To prove the import maps by
 * the dictionary rather than by a hard-coded position, turnover is deliberately put on `i2` here (not the
 * usual `i13`) and current assets on `i13`.
 */
function financialsDict(): string
{
    return implode("\n", [
        'cui;cui',
        'caen;caen',
        'ACTIVE IMOBILIZATE - TOTAL ;i1',
        'Cifra de afaceri neta;i2',            // turnover → i2 (not the usual i13)
        'Stocuri;i3',
        'Creante;i4',
        'Casa si conturi la banci;i5',
        'CHELTUIELI IN AVANS;i6',
        'DATORII ;i7',
        'VENITURI IN AVANS;i8',
        'PROVIZIOANE;i9',
        'CAPITALURI - TOTAL, din care:;i10',
        'Capital subscris varsat;i11',
        'Patrimoniul regiei;i12',
        'ACTIVE CIRCULANTE - TOTAL, din care:;i13',   // current assets → i13
        'VENITURI TOTALE;i14',
        'CHELTUIELI TOTALE;i15',
        'Profit brut;i16',
        'Pierdere bruta;i17',
        'Profit net;i18',
        'Pierdere  neta;i19',
        'Numar mediu de salariati;i20',
    ]) . "\n";
}

function financialsTxt(): string
{
    $header = ['CUI', 'CAEN', 'I1', 'I2', 'I3', 'I4', 'I5', 'I6', 'I7', 'I8', 'I9', 'I10',
        'I11', 'I12', 'I13', 'I14', 'I15', 'I16', 'I17', 'I18', 'I19', 'I20'];

    $rows = [
        // I2 = turnover 800884 (per the dictionary), I13 = current assets 153399, I18 = net profit 104292,
        // I10 = equity 196299, I7 = liabilities -57091, I20 = employees 2.
        ['43314643', '4110', '52408', '800884', '1570', '144257', '7572', '', '-57091', '66599', '', '196299', '200', '', '153399', '900000', '795708', '61123', '0', '104292', '0', '2'],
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
                    ['id' => 'uud', 'format' => 'CSV', 'url' => 'https://data.gov.ro/d/x/resource/uud/download/WEB_UU_AN2024.csv', 'last_modified' => '2025-07-23T00:00:00', 'size' => 5],
                ],
            ]]]], JSON_THROW_ON_ERROR));
        }

        public function post(string $url, string $body, array $headers = []): FetchResponse
        {
            throw new RuntimeException('not used');
        }

        public function download(string $url, string $destPath, array $headers = []): FetchResponse
        {
            file_put_contents($destPath, stripos($url, '.csv') !== false ? financialsDict() : financialsTxt());

            return new FetchResponse(200, '');
        }
    };
}

it('maps the I-columns through the dictionary and skips filings with no CUI', function (): void {
    Storage::fake('companies-test');
    app()->instance(HttpFetcher::class, financialsFetcher());

    $run = app(ImportFinancials::class)->import();

    expect($run->rows_written)->toBe(1)
        ->and(CompanyFinancial::query()->count())->toBe(1);

    $accounts = CompanyFinancial::query()->where('cui', '43314643')->sole();

    expect($accounts->fiscal_year)->toBe(2024)
        ->and($accounts->caen_code)->toBe('4110')
        ->and($accounts->turnover_lei)->toBe(800884)        // read from i2 per the dictionary, not i13
        ->and($accounts->current_assets_lei)->toBe(153399)  // read from i13 per the dictionary
        ->and($accounts->net_profit_lei)->toBe(104292)
        ->and($accounts->equity_lei)->toBe(196299)
        ->and($accounts->liabilities_lei)->toBe(-57091)     // signed figures are kept
        ->and($accounts->employees)->toBe(2);

    expect(Storage::disk('companies-test')->allFiles('companies/datagov/mfinante'))->not->toBeEmpty();
});
