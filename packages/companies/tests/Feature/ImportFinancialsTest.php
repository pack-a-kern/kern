<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Kern\Companies\Contracts\HttpFetcher;
use Kern\Companies\Http\FetchResponse;
use Kern\Companies\Models\CompanyFinancial;
use Kern\Companies\Models\SourceRun;
use Kern\Companies\Sources\Mfinante\ImportFinancials;

/**
 * The dictionary the Ministry ships beside the data (no header, `label;iN`). To prove the import maps by
 * the dictionary rather than by a hard-coded position, turnover is deliberately put on `i2` here (not the
 * usual `i13`) and current assets on `i13`.
 */
beforeEach(fn () => referencesLoaded());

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

/**
 * The IFRS kind's dictionary as the Ministry ships it: named `web_ir_{year}.csv` (no `_an`), not UTF-8, and
 * with the large companies' spelling `Profitul net`.
 */
function financialsIrDict(): string
{
    return implode("\n", [
        'CUI;CUI',
        'CAEN;CAEN',
        "Casa si conturi la b\xE2nci;i5",
        'Cifra de afaceri neta;i13',
        'Profitul brut;i16',
        'Profitul net;i18',
        'Numar mediu de salariati;i20',
    ]) . "\n";
}

function financialsIrTxt(): string
{
    return "CUI,CAEN,I1,I2,I3,I4,I5,I6,I7,I8,I9,I10,I11,I12,I13,I14,I15,I16,I17,I18,I19,I20\n"
        . "RO1590082,6419,,,,,5,,,,,,,,9000000000,,,1200000000,,1000000000,,15000\n";
}

function financialsTxt(): string
{
    $header = ['CUI', 'CAEN', 'I1', 'I2', 'I3', 'I4', 'I5', 'I6', 'I7', 'I8', 'I9', 'I10',
        'I11', 'I12', 'I13', 'I14', 'I15', 'I16', 'I17', 'I18', 'I19', 'I20'];

    $rows = [
        // I2 = turnover 800884 (per the dictionary), I13 = current assets 153399, I18 = net profit 104292,
        // I10 = equity 196299, I7 = liabilities -57091, I20 = employees 2.
        ['12345674', '4110', '52408', '800884', '1570', '144257', '7572', '', '-57091', '66599', '', '196299', '200', '', '153399', '900000', '795708', '61123', '0', '104292', '0', '2'],
        // Mistyped figures: a head count no column holds, a turnover past any integer — each read as blank.
        ['14399840', '4711', '1', '99999999999999999999', '3', '4', '5', '', '7', '', '', '10', '', '', '13', '14', '15', '16', '', '18', '', '111111111111111'],
        // A filing with no fiscal code — skipped.
        ['0', '111', '1', '2', '3', '4', '5', '', '7', '', '', '10', '', '', '13', '14', '15', '16', '', '18', '', '3'],
    ];

    return implode(',', $header) . "\n" . implode("\n", array_map(static fn (array $r): string => implode(',', $r), $rows)) . "\n";
}

/**
 * @param  bool  $withIfrs  whether the year's dataset carries the IFRS kind too
 */
function financialsFetcher(bool $withIfrs = true): HttpFetcher
{
    return new class ($withIfrs) implements HttpFetcher {
        public function __construct(private bool $withIfrs)
        {
        }

        public function get(string $url, array $headers = []): FetchResponse
        {
            $resources = [
                ['id' => 'uu', 'format' => 'TXT', 'url' => 'https://data.gov.ro/d/x/resource/uu/download/WEB_UU_AN2024.txt', 'last_modified' => '2025-07-23T00:00:00', 'size' => 100],
                ['id' => 'uud', 'format' => 'CSV', 'url' => 'https://data.gov.ro/d/x/resource/uud/download/WEB_UU_AN2024.csv', 'last_modified' => '2025-07-23T00:00:00', 'size' => 5],
                // A kind not configured — never read.
                ['id' => 'ong', 'format' => 'TXT', 'url' => 'https://data.gov.ro/d/x/resource/ong/download/web_ong_an2024.txt', 'last_modified' => '2025-07-23T00:00:00', 'size' => 50],
            ];

            if ($this->withIfrs) {
                $resources[] = ['id' => 'ir', 'format' => 'TXT', 'url' => 'https://data.gov.ro/d/x/resource/ir/download/web_ir_an2024.txt', 'last_modified' => '2025-07-23T00:00:00', 'size' => 10];
                $resources[] = ['id' => 'ird', 'format' => 'CSV', 'url' => 'https://data.gov.ro/d/x/resource/ird/download/web_ir_2024.csv', 'last_modified' => '2025-07-23T00:00:00', 'size' => 5];
            }

            return new FetchResponse(200, json_encode(['result' => ['results' => [[
                'id' => 'ds-sf', 'title' => 'Situațiile financiare 2024', 'metadata_modified' => '2025-07-23T00:00:00', 'organization' => ['name' => 'mfp'],
                'resources' => $resources,
            ]]]], JSON_THROW_ON_ERROR));
        }

        public function post(string $url, string $body, array $headers = []): FetchResponse
        {
            throw new RuntimeException('not used');
        }

        public function download(string $url, string $destPath, array $headers = []): FetchResponse
        {
            $body = match (true) {
                str_contains($url, 'web_ong') => throw new RuntimeException('the non-profits file is not configured'),
                str_ends_with($url, 'web_ir_2024.csv') => financialsIrDict(),
                str_ends_with($url, 'web_ir_an2024.txt') => financialsIrTxt(),
                stripos($url, '.csv') !== false => financialsDict(),
                default => financialsTxt(),
            };

            file_put_contents($destPath, $body);

            return new FetchResponse(200, '');
        }
    };
}

it('maps the I-columns through the dictionary and skips filings with no CUI', function (): void {
    Storage::fake('companies-test');
    app()->instance(HttpFetcher::class, financialsFetcher());

    [$run] = app(ImportFinancials::class)->import();

    expect($run->rows_written)->toBe(2)
        ->and(CompanyFinancial::query()->where('raw_object_key', $run->evidence_key)->count())->toBe(2)
        ->and(CompanyFinancial::query()->where('cui', '14399840')->sole()->only(['turnover_lei', 'employees', 'net_profit_lei']))
        ->toBe(['turnover_lei' => null, 'employees' => null, 'net_profit_lei' => 18]);

    $accounts = CompanyFinancial::query()->where('cui', '12345674')->sole();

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

it('reads every configured kind of filer, each its own run, through its own dictionary', function (): void {
    Storage::fake('companies-test');
    app()->instance(HttpFetcher::class, financialsFetcher());

    $runs = app(ImportFinancials::class)->import();

    expect(array_map(static fn ($run): ?string => $run->resource_name, $runs))->toBe(['WEB_UU_AN2024.txt', 'web_ir_an2024.txt'])
        ->and(CompanyFinancial::query()->count())->toBe(3);

    // The IFRS dictionary is named web_ir_2024.csv, is not UTF-8 and spells it "Profitul net".
    $bank = CompanyFinancial::query()->where('cui', '1590082')->sole();

    expect($bank->fiscal_year)->toBe(2024)
        ->and($bank->turnover_lei)->toBe(9000000000)
        ->and($bank->gross_profit_lei)->toBe(1200000000)
        ->and($bank->net_profit_lei)->toBe(1000000000)
        ->and($bank->employees)->toBe(15000)
        ->and($bank->equity_lei)->toBeNull();        // not in that dictionary — blank, never zero
});

it('skips each unchanged file on the next run', function (): void {
    Storage::fake('companies-test');
    app()->instance(HttpFetcher::class, financialsFetcher());

    app(ImportFinancials::class)->import();
    $again = app(ImportFinancials::class)->import();

    expect(array_map(static fn ($run): string => $run->status->value, $again))->toBe(['skipped_unchanged', 'skipped_unchanged']);
});

it('reads only the kinds a year carries', function (): void {
    Storage::fake('companies-test');
    app()->instance(HttpFetcher::class, financialsFetcher(withIfrs: false));

    $runs = app(ImportFinancials::class)->import();

    expect($runs)->toHaveCount(1)
        ->and($runs[0]->resource_name)->toBe('WEB_UU_AN2024.txt');
});

it('records a failed run when no year carries the first kind', function (): void {
    Storage::fake('companies-test');
    app()->instance(HttpFetcher::class, financialsFetcher());

    expect(fn () => app(ImportFinancials::class)->import(2019))
        ->toThrow(RuntimeException::class, 'No financial-statements dataset for 2019');

    expect(SourceRun::query()->where('source', 'mf')->sole()->status->value)->toBe('failed');
});

/** A catalogue publishing each of `$years`, each with its micro/small file and dictionary. */
function financialsYearsFetcher(array $years): HttpFetcher
{
    return new class ($years) implements HttpFetcher {
        /** @param  list<int>  $years */
        public function __construct(private array $years)
        {
        }

        public function get(string $url, array $headers = []): FetchResponse
        {
            return new FetchResponse(200, json_encode(['result' => ['results' => array_map(static fn (int $year): array => [
                'id' => "ds-sf-{$year}", 'title' => "Situațiile financiare {$year}", 'metadata_modified' => '2025-07-23T00:00:00', 'organization' => ['name' => 'mfp'],
                'resources' => [
                    ['id' => "uu{$year}", 'format' => 'TXT', 'url' => "https://data.gov.ro/d/x/resource/uu{$year}/download/WEB_UU_AN{$year}.txt", 'last_modified' => '2025-07-23T00:00:00', 'size' => 100],
                    ['id' => "uud{$year}", 'format' => 'CSV', 'url' => "https://data.gov.ro/d/x/resource/uud{$year}/download/WEB_UU_AN{$year}.csv", 'last_modified' => '2025-07-23T00:00:00', 'size' => 5],
                ],
            ], $this->years)]], JSON_THROW_ON_ERROR));
        }

        public function post(string $url, string $body, array $headers = []): FetchResponse
        {
            throw new RuntimeException('not used');
        }

        public function download(string $url, string $destPath, array $headers = []): FetchResponse
        {
            file_put_contents($destPath, str_ends_with($url, '.csv') ? financialsDict() : financialsTxt());

            return new FetchResponse(200, '');
        }
    };
}

it('backfills every year from the one given to the latest, oldest first', function (): void {
    Storage::fake('companies-test');
    app()->instance(HttpFetcher::class, financialsYearsFetcher([2024, 2021, 2023, 2022]));

    $this->artisan('companies:import-financials', ['--from' => 2022])
        ->expectsOutputToContain('Financials WEB_UU_AN2022.txt: success')
        ->expectsOutputToContain('Financials WEB_UU_AN2024.txt: success')
        ->assertSuccessful();

    expect(CompanyFinancial::query()->where('cui', '12345674')->orderBy('fiscal_year')->pluck('fiscal_year')->all())->toBe([2022, 2023, 2024]);

    // Again from 2023: each year already read is skipped, nothing is downloaded twice.
    expect(array_map(static fn ($run): string => $run->status->value, app(ImportFinancials::class)->importSince(2023)))
        ->toBe(['skipped_unchanged', 'skipped_unchanged']);
});

it('refuses a start year past every published one, and --year with --from', function (): void {
    app()->instance(HttpFetcher::class, financialsYearsFetcher([2024]));

    $this->artisan('companies:import-financials', ['--from' => 2030])
        ->expectsOutputToContain('No financial-statements dataset from 2030 on')
        ->assertFailed();

    $this->artisan('companies:import-financials', ['--from' => 2022, '--year' => 2023])
        ->expectsOutputToContain('Give --year or --from, not both.')
        ->assertExitCode(2);
});

/**
 * A catalogue as the Ministry's really is: each dataset a title, when it was updated and its files.
 *
 * @param  list<array{0: string, 1: string, 2: list<string>}>  $datasets
 */
function financialsCatalogue(array $datasets, ArrayObject $downloaded): HttpFetcher
{
    return new class ($datasets, $downloaded) implements HttpFetcher {
        /** @param  list<array{0: string, 1: string, 2: list<string>}>  $datasets */
        public function __construct(private array $datasets, private ArrayObject $downloaded)
        {
        }

        public function get(string $url, array $headers = []): FetchResponse
        {
            return new FetchResponse(200, json_encode(['result' => ['results' => array_map(static fn (array $dataset): array => [
                'id' => md5($dataset[0]), 'title' => $dataset[0], 'metadata_modified' => $dataset[1], 'organization' => ['name' => 'mfp'],
                // A file may carry its own update time, as `name@time`.
                'resources' => array_map(static function (string $entry) use ($dataset): array {
                    [$file, $modified] = explode('@', $entry . '@' . $dataset[1]);

                    return [
                        'id' => md5($dataset[0] . $file), 'format' => strtoupper(pathinfo($file, PATHINFO_EXTENSION)),
                        'url' => 'https://data.gov.ro/d/x/resource/' . md5($dataset[0] . $file) . "/download/{$file}",
                        'last_modified' => $modified, 'size' => 100,
                    ];
                }, $dataset[2]),
            ], $this->datasets)]], JSON_THROW_ON_ERROR));
        }

        public function post(string $url, string $body, array $headers = []): FetchResponse
        {
            throw new RuntimeException('not used');
        }

        public function download(string $url, string $destPath, array $headers = []): FetchResponse
        {
            $this->downloaded[] = basename($url);
            file_put_contents($destPath, str_ends_with($url, '.csv') ? financialsDict() : financialsTxt());

            return new FetchResponse(200, '');
        }
    };
}

it('takes each file by the year its own name carries, whatever the dataset title or the spelling', function (): void {
    Storage::fake('companies-test');
    $downloaded = new ArrayObject();
    app()->instance(HttpFetcher::class, financialsCatalogue([
        // The underscores came later; 2014's dictionary drops the "an" too.
        ['Situații financiare 2014', '2015-07-01T00:00:00', ['webuuan2014.txt', 'webuu2014.txt', 'webuu2014.csv']],
        // Two IFRS files for 2015: the later one (webiran, 2019) re-issues the first (webir, 2018).
        ['Situații financiare 2015', '2018-08-09T00:00:00', ['webir2015.txt', 'webir2015.csv', 'webuuan2015.txt', 'webuu2015.csv', 'webiran2015.txt@2019-07-08T00:00:00']],
        ['Situații financiare 2018', '2019-07-01T00:00:00', ['webuuan2018.txt', 'webuuan2018.csv']],
        // An archive: its first match is 2013's file, which is not 2020.
        ['Situații financiare 2020', '2021-07-01T00:00:00', ['web_uu_an2013.txt', 'web_uu_an2013.csv', 'web_uu_an2020.txt', 'web_uu_an2020.csv']],
        // Published twice: the later update is the one read.
        ['Situațiile financiare 2024', '2025-07-01T00:00:00', ['WEB_UU_AN2024.txt', 'WEB_UU_AN2024.csv']],
        ['Situatii financiare 2024 actualizat iunie 2026', '2026-06-15T00:00:00', ['web_uu_an2024.txt', 'web_uu_an2024.csv']],
    ], $downloaded));

    $runs = app(ImportFinancials::class)->importSince(2014);

    expect(array_map(static fn ($run): ?string => $run->resource_name, $runs))
        ->toBe(['webuuan2014.txt', 'webuuan2015.txt', 'webiran2015.txt', 'webuuan2018.txt', 'web_uu_an2020.txt', 'web_uu_an2024.txt'])
        ->and($downloaded->getArrayCopy())->not->toContain('web_uu_an2013.txt')
        ->not->toContain('WEB_UU_AN2024.txt')
        ->toContain('webuu2014.csv')
        ->and(CompanyFinancial::query()->where('cui', '12345674')->orderBy('fiscal_year')->pluck('fiscal_year')->all())
        ->toBe([2014, 2015, 2018, 2020, 2024]);
});
