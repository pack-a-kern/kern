<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Kern\Companies\Contracts\HttpFetcher;
use Kern\Companies\Http\FetchResponse;
use Kern\Companies\Models\Payer;
use Kern\Companies\Models\SourceRun;
use Kern\Companies\Sources\DataGov\BulkFetch;
use Kern\Companies\Sources\DataGov\CkanClient;
use Kern\Companies\Sources\Mfinante\ImportPayers;

const PAYERS_HEADER = 'COD_FISCAL^DENUMIRE^COD_FISCAL_PARINTE^TIP_UNITATE^TIP_CONTRIB^LOCALITATE^STRADA^NR^SECTOR^COD_POSTAL^STARE^JUDET^DETALII_ADRESA^BLOC^SCARA^ETAJ^AP';

/**
 * A register file as the Ministry writes it: the header, then the rows, `^`-separated and each ending in a `^`
 * the header does not, CRLF — UTF-8 with a BOM, or the old CP1250.
 */
function payersFile(array $rows, bool $cp1250 = false): string
{
    $text = implode("\r\n", [PAYERS_HEADER, ...array_map(static fn (array $row): string => implode('^', $row) . '^', $rows)]) . "\r\n";

    return $cp1250 ? (string) iconv('UTF-8', 'CP1250', $text) : "\u{FEFF}{$text}";
}

/** A row of the register; the columns the test does not care about are empty. */
function payerRow(string $cui, string $name, string $kind, string $locality, string $county, string $sector = ''): array
{
    return [$cui, $name, '', 'Sediu central', $kind, $locality, 'Str. Principală', '24', $sector, '247130', 'INREGISTRAT', $county, '', '', '', '', ''];
}

/**
 * The catalogue holding the given editions, and the files it serves by resource id.
 *
 * @param  array<string, list<array{0: string, 1: string, 2: string, 3: string}>>  $editions  title => [id, file name, format, modified]
 * @param  array<string, string>  $bodies  resource id => file content
 */
function payersCatalogue(array $editions, array $bodies): HttpFetcher
{
    $datasets = [];

    foreach ($editions as $title => $files) {
        $datasets[] = [
            'id' => md5($title), 'title' => $title, 'metadata_modified' => '2026-07-23T00:00:00', 'organization' => ['name' => 'mfp'],
            'resources' => array_map(static fn (array $file): array => [
                'id' => $file[0], 'name' => $file[1], 'format' => $file[2], 'last_modified' => $file[3], 'size' => 100,
                'url' => "https://data.gov.ro/dataset/x/resource/{$file[0]}/download/{$file[1]}",
            ], $files),
        ];
    }

    return new class ($datasets, $bodies) implements HttpFetcher {
        /**
         * @param  list<array<string, mixed>>  $datasets
         * @param  array<string, string>  $bodies
         */
        public function __construct(private array $datasets, private array $bodies)
        {
        }

        public function get(string $url, array $headers = []): FetchResponse
        {
            return new FetchResponse(200, json_encode(['result' => ['results' => $this->datasets]], JSON_THROW_ON_ERROR));
        }

        public function post(string $url, string $body, array $headers = []): FetchResponse
        {
            throw new RuntimeException('not used');
        }

        public function download(string $url, string $destPath, array $headers = []): FetchResponse
        {
            preg_match('#/resource/([^/]+)/#', $url, $m);
            file_put_contents($destPath, $this->bodies[$m[1]] ?? throw new RuntimeException("not served: {$m[1]}"));

            return new FetchResponse(200, '');
        }
    };
}

/** @return array{0: int|null, 1: int|null} the payer's SIRUTA codes, from the dictionary of place names */
function placeCodes(Payer $payer): array
{
    $place = $payer->place ?? throw new RuntimeException("Payer {$payer->cui} has no place.");

    return [$place->county_siruta_code, $place->locality_siruta_code];
}

function importPayers(HttpFetcher $catalogue): array
{
    // The importer and its fetch are singletons holding the fetcher they were built with: a new catalogue needs new ones.
    app()->instance(HttpFetcher::class, $catalogue);
    app()->forgetInstance(BulkFetch::class);
    app()->forgetInstance(CkanClient::class);
    app()->forgetInstance(ImportPayers::class);

    return app(ImportPayers::class)->import();
}

/** The 2026 edition as the Ministry publishes it: two parts, each as .csv and .txt, then each updated in July. */
function edition2026(string $julyA, string $julyB): HttpFetcher
{
    $june = payersFile([payerRow('2540651', 'COMUNA DĂEŞTI (iunie)', 'PJ', 'Dăeşti', 'VÂLCEA')], cp1250: true);

    return payersCatalogue([
        'Date de identificare plătitori actualizate iunie 2026' => [
            ['a-csv', 'date_identificare_platitori_2026_a.csv', 'csv', '2026-06-12T10:36:37'],
            ['a-txt', 'date_identificare_platitori_2026_a.txt', 'txt', '2026-06-12T10:37:25'],
            ['b-txt', 'date_identificare_platitori_2026_b.txt', 'txt', '2026-06-12T10:38:22'],
            ['b-jul', 'date_identificare_platitori_2026_b__actualizat_iulie.txt', 'txt', '2026-07-23T06:45:13'],
            ['a-jul', 'date_identificare_platitori_2026_a_actualizat_iulie.txt', 'txt', '2026-07-23T06:46:00'],
        ],
        // An older edition, never read while a newer one is published.
        'Date de identificare plătitori actualizate iunie 2025' => [
            ['old', 'dateidentificare2025.csv', 'csv', '2025-07-25T00:00:00'],
        ],
    ], ['a-csv' => $june, 'a-txt' => $june, 'b-txt' => $june, 'a-jul' => $julyA, 'b-jul' => $julyB, 'old' => $june]);
}

beforeEach(function (): void {
    Storage::fake('companies-test');
    sirutaSlice();
});

it('reads each part once, from its newest file, keeping the legal persons with where they are', function (): void {
    $runs = importPayers(edition2026(
        payersFile([
            payerRow('2540651', 'COMUNA DĂEŞTI', 'PJ', 'Dăeşti', 'VÂLCEA'),
            // A quote the register never closes is part of the name, not the start of a quoted value.
            payerRow('17747', '" ANA GOLUMBEANU - BIROU', 'PJ', 'Dăeşti', 'VÂLCEA'),
            // A natural person is never stored.
            payerRow('1234567', 'POPESCU ION PFA', 'PF', 'Dăeşti', 'VÂLCEA'),
        ]),
        payersFile([payerRow('35000917', 'ADENA BUSINESS SRL', 'PJ', 'BUCURESTI', 'MUNICIPIUL BUCUREŞTI', '2')], cp1250: true),
    ));

    expect(array_map(static fn (SourceRun $run): ?string => $run->resource_name, $runs))
        ->toBe(['date_identificare_platitori_2026_a_actualizat_iulie.txt', 'date_identificare_platitori_2026_b__actualizat_iulie.txt'])
        ->and(Payer::query()->count())->toBe(3)
        ->and(Payer::query()->find('17747')?->name)->toBe('" ANA GOLUMBEANU - BIROU')
        ->and(Payer::query()->find('1234567'))->toBeNull();

    $commune = Payer::query()->findOrFail('2540651');
    expect($commune->name)->toBe('COMUNA DĂEŞTI')
        ->and($commune->address)->toBe('Str. Principală, nr. 24')
        ->and(placeCodes($commune))->toBe([387, 169351]);

    // The CP1250 part reads the same as the UTF-8 one; its sector, a column apart, joins the locality.
    $company = Payer::query()->findOrFail('35000917');
    expect([$company->place?->county_name, $company->place?->locality_name])->toBe(['MUNICIPIUL BUCUREŞTI', 'BUCURESTI Sectorul 2'])
        ->and(placeCodes($company))->toBe([403, 179150]);
});

it('skips an edition none of whose parts has changed', function (): void {
    $a = payersFile([payerRow('2540651', 'COMUNA DĂEŞTI', 'PJ', 'Dăeşti', 'VÂLCEA')]);
    $b = payersFile([payerRow('35000917', 'ADENA BUSINESS SRL', 'PJ', 'BUCURESTI', 'MUNICIPIUL BUCUREŞTI', '2')]);
    importPayers(edition2026($a, $b));

    $runs = importPayers(edition2026($a, $b));

    expect(array_map(static fn (SourceRun $run): string => $run->status->value, $runs))->toBe(['skipped_unchanged', 'skipped_unchanged']);
});

it('removes a payer the new edition no longer lists, and refuses an edition that would remove too many', function (): void {
    $rows = array_map(static fn (int $i): array => payerRow((string) (2540000 + $i), "INSTITUȚIA {$i}", 'PJ', 'Dăeşti', 'VÂLCEA'), range(1, 20));
    $b = payersFile([payerRow('35000917', 'ADENA BUSINESS SRL', 'PJ', 'BUCURESTI', 'MUNICIPIUL BUCUREŞTI', '2')]);
    importPayers(edition2026(payersFile($rows), $b));
    expect(Payer::query()->count())->toBe(21);

    // One of 21 gone (under 10%): removed.
    // A later edition, republished under new files each time.
    $next = static fn (string $a, string $v): HttpFetcher => payersCatalogue([
        'Date de identificare plătitori actualizate iunie 2027' => [
            ["a{$v}", 'date_identificare_platitori_2027_a.txt', 'txt', "2027-06-1{$v}T00:00:00"],
            ["b{$v}", 'date_identificare_platitori_2027_b.txt', 'txt', "2027-06-1{$v}T00:00:00"],
        ],
    ], ["a{$v}" => $a, "b{$v}" => $b]);
    importPayers($next(payersFile(array_slice($rows, 1)), '1'));
    expect(Payer::query()->count())->toBe(20)
        ->and(Payer::query()->find('2540001'))->toBeNull();

    // Half of them gone: a broken edition, nothing removed.
    expect(fn () => importPayers($next(payersFile(array_slice($rows, 10)), '2')))
        ->toThrow(RuntimeException::class, 'reads as broken');
    expect(Payer::query()->count())->toBe(20);
});

it('refuses a file that is not the taxpayer register, by its header', function (): void {
    expect(fn () => importPayers(edition2026("CUI^NUME\r\n1^X\r\n", "CUI^NUME\r\n1^X\r\n")))
        ->toThrow(RuntimeException::class, "has no 'cod_fiscal' column");

    expect(Payer::query()->count())->toBe(0);
});
