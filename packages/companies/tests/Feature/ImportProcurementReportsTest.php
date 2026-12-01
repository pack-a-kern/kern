<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Kern\Companies\Contracts\HttpFetcher;
use Kern\Companies\Enums\ProcurementKind;
use Kern\Companies\Http\FetchResponse;
use Kern\Companies\Models\CompanyProcurement;
use Kern\Companies\Models\CompanyProcurementStat;
use Kern\Companies\Sources\ELicitatie\ImportProcurementReports;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

/** Write a real .xlsx so the streaming reader is exercised end to end. Serial 44927 = 2023-01-01. */
function writeXlsx(string $path, array $header, array $rows): void
{
    $writer = new Writer();
    $writer->openToFile($path);
    $writer->addRow(Row::fromValues($header));
    foreach ($rows as $r) {
        $writer->addRow(Row::fromValues($r));
    }
    $writer->close();
}

function directAcquisitionsXlsx(string $path): void
{
    writeXlsx($path, [
        'Autoritate contractanta', 'CUI autoritate contractanta', 'Numar achizitie directa', 'Data publicare',
        'Denumire achizitie', 'Cod CPV', 'Denumire CPV', 'Tip contract', 'Finantare prin fonduri comunitare?',
        'Denumire program', 'Data finalizare', 'Valoare achizitie (RON)', 'Ofertant castigator', 'CUI ofertant castigator',
    ], [
        ['SALUBRIZARE DEVA SRL', '52075219', 'DA39615990', 44927, 'INCHIRIERE UTILAJE', '42900000-5',
            'Diverse utilaje', 'Servicii', 'Nu', '', 44927, 76380, 'SALUBRITATE SRL', '10789824'],
    ]);
}

function contractsXlsx(string $path): void
{
    writeXlsx($path, [
        'Autoritate contractanta', 'CUI autoritate contractanta', 'Tip anunt', 'Tip procedura', 'Numar anunt initiere',
        'Data publicare', 'Tip legislatie', 'Tip incheiere contract', 'Tip contract', 'Tip criterii de atribuire',
        'Cod CPV', 'Denumire CPV', 'Numar lot', 'Numar anunt atribuire', 'Data publicare', 'Data contract',
        'Numar contract', 'Incheiat prin', 'Valoare contract (RON)', 'Ofertant castigator', 'CUI ofertant castigator',
    ], [
        ['Comuna Barbuletu', '4449402', 'Anunt atribuire', 'Procedura simplificata', 'SCN1164620', 44927,
            'Legea 98/2016', 'Un contract', 'Lucrari', 'Pretul cel mai scazut', '45233120-6', 'Lucrari de drumuri',
            '1', 'SCNA1129418', 44927, 44927, '6451', 'Fara acord cadru', 4479939, 'CONTEH BARENGOTT SRL', '13733607'],
    ]);
}

function procurementReportsFetcher(): HttpFetcher
{
    return new class () implements HttpFetcher {
        public function get(string $url, array $headers = []): FetchResponse
        {
            return new FetchResponse(200, json_encode(['result' => ['results' => [[
                'id' => 'ds-ap', 'title' => 'Achiziții publice 2025', 'metadata_modified' => '2026-01-22T00:00:00',
                'resources' => [
                    ['id' => 'da', 'format' => 'XLSX', 'url' => 'https://data.gov.ro/d/ap/resource/da/download/raport-achizitii-directe-ti-2025.xlsx', 'last_modified' => '2026-01-22T00:00:00', 'size' => 100],
                    ['id' => 'ct', 'format' => 'XLSX', 'url' => 'https://data.gov.ro/d/ap/resource/ct/download/raport-contracte-ti-2025.xlsx', 'last_modified' => '2026-01-22T00:00:00', 'size' => 100],
                    // A legacy .xls quarter must be skipped, not read.
                    ['id' => 'dax', 'format' => 'xls', 'url' => 'https://data.gov.ro/d/ap/resource/dax/download/raport-achizitii-directe-tiii-2025.xls', 'last_modified' => '2026-01-22T00:00:00', 'size' => 100],
                ],
            ]]]], JSON_THROW_ON_ERROR));
        }

        public function post(string $url, string $body, array $headers = []): FetchResponse
        {
            throw new RuntimeException('not used');
        }

        public function download(string $url, string $destPath, array $headers = []): FetchResponse
        {
            if (stripos($url, 'achizitii-directe') !== false) {
                directAcquisitionsXlsx($destPath);
            } else {
                contractsXlsx($destPath);
            }

            return new FetchResponse(200, '');
        }
    };
}

it('loads direct acquisitions and tender contracts from the quarterly XLSX reports', function (): void {
    Storage::fake('companies-test');
    app()->instance(HttpFetcher::class, procurementReportsFetcher());

    $written = app(ImportProcurementReports::class)->import();

    expect($written)->toBe(2)
        ->and(CompanyProcurement::query()->count())->toBe(2);

    $direct = CompanyProcurement::query()->where('kind', ProcurementKind::DirectAcquisition->value)->sole();
    expect($direct->external_id)->toBe('39615990')              // the "DA" prefix is stripped to match the API id
        ->and($direct->cpv_code)->toBe('42900000-5')
        ->and($direct->supplier_cui)->toBe('10789824')
        ->and($direct->authority_cui)->toBe('52075219')
        ->and($direct->estimated_value_bani)->toBe(7638000)     // 76380 lei
        ->and($direct->finalized_at->toDateString())->toBe('2023-01-01');  // Excel serial 44927 converted

    $tender = CompanyProcurement::query()->where('kind', ProcurementKind::Tender->value)->sole();
    expect($tender->external_id)->toBe('SCNA1129418/1')          // award notice + lot
        ->and($tender->cpv_code)->toBe('45233120-6')
        ->and($tender->supplier_cui)->toBe('13733607')
        ->and($tender->estimated_value_bani)->toBe(447993900);

    // The per-company roll-up was recomputed.
    $stat = CompanyProcurementStat::query()->find('10789824');
    expect($stat)->not->toBeNull()
        ->and($stat->contracts_count)->toBe(1)
        ->and($stat->total_value_bani)->toBe(7638000);
});

it('skips a quarter published as legacy .xls rather than failing', function (): void {
    Storage::fake('companies-test');
    app()->instance(HttpFetcher::class, procurementReportsFetcher());

    // The .xls direct-acquisitions resource in the catalogue is ignored; only the two .xlsx are read.
    expect(app(ImportProcurementReports::class)->import())->toBe(2);
});
