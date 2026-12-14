<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Kern\Companies\Contracts\HttpFetcher;
use Kern\Companies\Enums\RunStatus;
use Kern\Companies\Enums\SeapTermKind;
use Kern\Companies\Http\FetchResponse;
use Kern\Companies\Models\CompanyProcurementStat;
use Kern\Companies\Models\SeapContract;
use Kern\Companies\Models\SeapContractChange;
use Kern\Companies\Models\SeapContractLot;
use Kern\Companies\Models\SeapCpvCode;
use Kern\Companies\Models\SeapDirectAcquisition;
use Kern\Companies\Models\SeapParty;
use Kern\Companies\Models\SeapProcedure;
use Kern\Companies\Models\SeapProcedureLot;
use Kern\Companies\Models\SeapTerm;
use Kern\Companies\Models\SourceRun;
use Kern\Companies\Sources\DataGov\BulkFetch;
use Kern\Companies\Sources\DataGov\CkanClient;
use Kern\Companies\Sources\Seap\ImportSeapReports;
use Kern\Companies\Sources\Seap\ProcurementRollup;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

/** The contracts report's header: a line per lot and winner. */
const SEAP_CONTRACT_HEADER = ['Autoritate contractanta', 'CUI autoritate contractanta', 'Tip anunt', 'Tip procedura', 'Numar anunt initiere',
    'Data publicare', 'Tip legislatie', 'Tip incheiere contract', 'Tip contract', 'Tip criterii de atribuire',
    'Cod CPV', 'Denumire CPV', 'Numar lot', 'Numar anunt atribuire', 'Data publicare', 'Data contract',
    'Numar contract', 'Incheiat prin', 'Valoare contract (RON)', 'Ofertant castigator', 'CUI ofertant castigator'];

/** A contracts-report line: who bought, the notice, lot, date, number and value, and who won. */
function seapContractLine(string $authority, string $authorityCui, string $notice, string $lot, string $date, string $number, float|int $lei, string $winner, string $winnerCui): array
{
    return [$authority, $authorityCui, 'Anunt de atribuire', 'Licitatie deschisa', 'CN1094168', '2026-07-07', 'Legea 98/2016',
        'Un contract de achizitii publice', 'Servicii', 'Pretul cel mai scazut', '77211100-3', 'Servicii de exploatare forestiera',
        $lot, $notice, '2026-09-08', $date, $number, 'Fara acord cadru', $lei, $winner, $winnerCui];
}

/**
 * Contracts as SEAP lists them, from the 2025–2026 reports: a contract for three lots with its value on each
 * line (Romsilva's 1663 — its lines not even together), one with a value per lot (A 8280), and one number used
 * the same day for two suppliers' contracts (10991.1).
 */
function seapLotLines(bool $withTranscom = true): array
{
    $romsilva = ['REGIA NATIONALA A PADURILOR - ROMSILVA RA', '1590120', 'CAN1173907'];
    $army = ['MINISTERUL APARARII - UNITATEA MILITARA 02497 PITESTI', '4318016', 'CAN1113907'];
    $iasi = ['SPITALUL CLINIC JUDETEAN DE URGENTA SF.SPIRIDON IASI', '4701312', 'CAN1124546'];

    return array_values(array_filter([
        seapContractLine(...$romsilva, lot: '27', date: '2026-08-20', number: '1663', lei: 256150, winner: 'CUTLINE WOOD', winnerCui: '53057350'),
        seapContractLine(...$army, lot: '25', date: '2023-10-13', number: 'A 8280', lei: 580, winner: 'A&A PRO DIAGNOSTIC', winnerCui: '23068692'),
        seapContractLine(...$romsilva, lot: '28', date: '2026-08-20', number: '1663', lei: 256150, winner: 'CUTLINE WOOD', winnerCui: '53057350'),
        seapContractLine(...$army, lot: '29', date: '2023-10-13', number: 'A 8280', lei: 1416, winner: 'A&A PRO DIAGNOSTIC', winnerCui: '23068692'),
        seapContractLine(...$army, lot: '34', date: '2023-10-13', number: 'A 8280', lei: 360, winner: 'A&A PRO DIAGNOSTIC', winnerCui: '23068692'),
        seapContractLine(...$iasi, lot: '174', date: '2024-03-13', number: '10991.1', lei: 657719, winner: 'TUNIC PROD S.R.L.', winnerCui: '3573061'),
        $withTranscom ? seapContractLine(...$iasi, lot: '31', date: '2024-03-13', number: '10991.1', lei: 213192, winner: 'TRANSCOM VIDELE SRL', winnerCui: '22456840') : null,
        seapContractLine(...$iasi, lot: '175', date: '2024-03-13', number: '10991.1', lei: 657719, winner: 'TUNIC PROD S.R.L.', winnerCui: '3573061'),
        seapContractLine(...$romsilva, lot: '29', date: '2026-08-20', number: '1663', lei: 256150, winner: 'CUTLINE WOOD', winnerCui: '53057350'),
    ]));
}

/** Excel serial 46189 = 2026-06-16; 46128 = 2026-04-16. Dates in the reports are serials. */
const SEAP_REPORTS = [
    'procedures' => [
        ['Autoritate contractanta', 'CUI autoritate contractanta', 'Tip anunt', 'Tip procedura', 'Stare procedura',
            'Numar anunt initiere', 'Data publicare', 'Tip contract', 'Modalitate de atribuire', 'Anunt cu transmitere la JOUE?',
            'Contractul este impartit in loturi?', 'Denumire lot', 'Numar lot', 'Valoare estimata lot', 'Denumire procedura',
            'Cod CPV', 'Denumire CPV', 'Valoare estimata procedura (RON)', 'Moneda'],
        [
            ['Comuna Daesti', '2540651', 'Anunt de participare simplificat', 'Procedura simplificata', 'Atribuita', 'SCN1174401',
                46128, 'Lucrari', 'Un contract de achizitii publice', 'Nu', 'Nu', '', '', '',
                'Consolidare si reabilitare Scoala primara sat Fedelesoiu', '45453000-7', 'Lucrari de reparatii generale', 3400214.27, 'RON'],
            // A procedure in two lots: a row per lot, the procedure's total on each.
            ['Spitalul X', '4663448', 'Anunt de participare', 'Licitatie deschisa', 'Atribuita', 'CN1000001',
                46128, 'Furnizare', 'Acord-cadru', 'Nu', 'Da', 'Seringi', '1', 5000,
                'Consumabile medicale 2026', '33140000-3', 'Consumabile medicale', 130000, 'RON'],
            ['Spitalul X', '4663448', 'Anunt de participare', 'Licitatie deschisa', 'Atribuita', 'CN1000001',
                46128, 'Furnizare', 'Acord-cadru', 'Nu', 'Da', 'Pansamente', '2', 125000,
                'Consumabile medicale 2026', '33140000-3', 'Consumabile medicale', 130000, 'RON'],
        ],
    ],
    'contracts' => [
        SEAP_CONTRACT_HEADER,
        [
            // One contract won jointly: a row per winner, the full value on each.
            ['Comuna Daesti', '2540651', 'Anunt de atribuire', 'Procedura simplificata', 'SCN1174401', 46128, 'Legea 98/2016',
                'Un contract de achizitii publice', 'Lucrari', 'Pretul cel mai scazut', '45453000-7', 'Lucrari de reparatii generale',
                '1', 'SCNA1134547', 46189, 46189, '4200', 'Fara acord cadru', 2750000, 'PIPING DESIGN DIVISION', '43855770'],
            ['Comuna Daesti', '2540651', 'Anunt de atribuire', 'Procedura simplificata', 'SCN1174401', 46128, 'Legea 98/2016',
                'Un contract de achizitii publice', 'Lucrari', 'Pretul cel mai scazut', '45453000-7', 'Lucrari de reparatii generale',
                '1', 'SCNA1134547', 46189, 46189, '4200', 'Fara acord cadru', 2750000, 'LUBSERV', 'RO 8982792'],
            // Two contracts under one framework notice — each kept, neither overwriting the other.
            ['Spitalul X', '4663448', 'Anunt de atribuire', 'Licitatie deschisa', 'CN1000001', 46128, 'Legea 98/2016',
                'Acord-cadru', 'Furnizare', 'Pretul cel mai scazut', '33140000-3', 'Consumabile medicale',
                '1', 'CAN1099956', 46189, 46189, '1395', 'Acord cadru', 1785, 'WECO TMC S.R.L.', '6309553'],
            ['Spitalul X', '4663448', 'Anunt de atribuire', 'Licitatie deschisa', 'CN1000001', 46128, 'Legea 98/2016',
                'Acord-cadru', 'Furnizare', 'Pretul cel mai scazut', '33140000-3', 'Consumabile medicale',
                '1', 'CAN1099956', 46189, 46189, '1396', 'Acord cadru', 2000, 'WECO TMC S.R.L.', '6309553'],
            // A foreign winner: its Dutch VAT number is kept as written, never read as a Romanian CUI.
            ['Spitalul X', '4663448', 'Anunt de atribuire', 'Licitatie deschisa', 'CN1000001', 46128, 'Legea 98/2016',
                'Acord-cadru', 'Furnizare', 'Pretul cel mai scazut', '33140000-3', 'Consumabile medicale',
                '2', 'CAN1099956', 46189, 46189, '1397', 'Acord cadru', 120000, 'DUTCH WORKS BV', 'NL 817417813B01'],
        ],
    ],
    'awards' => [
        ['Autoritate contractanta', 'CUI autoritate contractanta', 'Tip anunt', 'Tip procedura', 'Numar anunt atribuire',
            'Data publicare', 'Tip legislatie', 'Incheiat prin', 'Tip contract', 'Criteriu de atribuire', 'Cod CPV',
            'Denumire CPV', 'Data contract', 'Numar contract', 'Denumire contract', 'Valoare atribuita (RON)',
            'Ofertant castigator', 'CUI ofertant castigator'],
        [
            ['Spitalul X', '4663448', 'Anunt de atribuire', 'Negociere fara publicare prealabila', 'CAN1160367', '2026-01-05',
                'Legea 98/2016', 'Fara acord cadru', 'Furnizare', 'Pretul cel mai scazut', '33140000-3', 'Consumabile medicale',
                '2025-06-26', '2796', 'MATERIALE SANITARE', 4637.5, 'FRESENIUS KABI ROMANIA', 'RO 3391027'],
        ],
    ],
    'changes' => [
        ['Autoritate contractanta', 'CUI autoritate contractanta', 'Numar anunt atribuire', 'Data publicare', 'Numar contract',
            'Data contract', 'Descrierea modificarilor', 'Valoarea totala actualizata a contractului inainte de modificari',
            'Moneda', 'Valoarea totala a contractului dupa modificari'],
        [
            ['Comuna Daesti', '2540651', 'SCNA1134547', '2026-07-01', '4200', 46189, 'Durata contractului se prelungeste', 2750000, 'RON', 2900000],
        ],
    ],
    'direct' => [
        ['Autoritate contractanta', 'CUI autoritate contractanta', 'Numar achizitie directa', 'Data publicare',
            'Denumire achizitie', 'Cod CPV', 'Denumire CPV', 'Tip contract', 'Finantare prin fonduri comunitare?',
            'Denumire program', 'Data finalizare', 'Valoare achizitie (RON)', 'Ofertant castigator', 'CUI ofertant castigator'],
        [
            ['SALUBRIZARE DEVA SRL', '52075219', 'DA39615990', '2026-01-01', 'INCHIRIERE UTILAJE', '42900000-5',
                'Diverse utilaje', 'Servicii', 'Nu', 'Alte finantari', '2026-01-05', 76380, 'SALUBRITATE SRL', '10789824'],
        ],
    ],
    'notices' => [
        ['Autoritate contractanta', 'CUI autoritate contractanta', 'Numar notificare', 'Data publicare', 'Obiectul achizitiei',
            'Cod CPV', 'Denumire CPV', 'Tip contract', 'Valoare achizitie (RON)', 'Finantare prin fonduri comunitare?',
            'Data finalizare', 'Ofertant castigator', 'CUI ofertant castigator', 'Tipul de proiect/ program'],
        [
            ['SCOALA GIMNAZIALA NR. 1', '28599784', 'DAN2646170', '2026-01-01', 'PREST SERVICII ELECTRICE', '50116100-2',
                'Servicii de reparare', 'Servicii', 3500, 'Da', '2026-01-02', 'NAKEELECTRICAL SRL', '10789824', 'Alte finantari'],
        ],
    ],
];

/**
 * The catalogue of a year and the files it serves — each a real .xlsx, so the streaming reader runs end to end.
 *
 * @param  list<string>  $files  which of SEAP_REPORTS to list, by key
 * @param  array<string, string>  $serve  a file served in another's place: listed key => served key
 */
function seapCatalogue(array $files, string $modified = '2026-10-01T00:00:00', array $serve = []): HttpFetcher
{
    $titles = [
        'procedures' => 'Anunturi de initiere publicate TII 2026', 'contracts' => 'Contracte TII 2026',
        'awards' => 'Anunturi de atribuire la proceduri fara anunt de initiere TII 2026',
        'changes' => 'Date din modificare contract TII 2026', 'direct' => 'Achizitii directe TIII 2026',
        'notices' => 'Notificari de atribuire la cumpararea directa TII 2026', 'lots' => 'Contracte TIII 2026',
    ];
    $resources = array_map(static fn (string $key): array => [
        // The direct acquisitions are named generically, as ADR does: only the title says what they are.
        'id' => $key, 'name' => $titles[$key], 'format' => 'xlsx', 'last_modified' => $modified, 'size' => 100,
        'url' => "https://data.gov.ro/d/ap/resource/{$key}/download/" . ($key === 'direct' ? 'achizitii' : "raport-{$key}") . '.xlsx',
    ], $files);
    // A quarter published as legacy binary .xls is never read.
    $resources[] = ['id' => 'xls', 'name' => 'Achizitii directe TI 2026', 'format' => 'xls', 'last_modified' => $modified, 'size' => 100,
        'url' => 'https://data.gov.ro/d/ap/resource/xls/download/raport-achizitii-directe-ti-2026.xls'];

    return new class ($resources, $serve) implements HttpFetcher {
        /**
         * @param  list<array<string, mixed>>  $resources
         * @param  array<string, string>  $serve
         */
        public function __construct(private array $resources, private array $serve)
        {
        }

        public function get(string $url, array $headers = []): FetchResponse
        {
            return new FetchResponse(200, json_encode(['result' => ['results' => [[
                'id' => 'ds-ap', 'title' => 'Achiziții publice 2026', 'metadata_modified' => '2026-10-01T00:00:00',
                'organization' => ['name' => 'agentia-pentru-agenda-digitala-a-romaniei'], 'resources' => $this->resources,
            ]]]], JSON_THROW_ON_ERROR));
        }

        public function post(string $url, string $body, array $headers = []): FetchResponse
        {
            throw new RuntimeException('not used');
        }

        public function download(string $url, string $destPath, array $headers = []): FetchResponse
        {
            preg_match('#/resource/([a-z]+)/#', $url, $m);
            $key = $this->serve[$m[1]] ?? $m[1];
            [$header, $rows] = match ($key) {
                'lots' => [SEAP_CONTRACT_HEADER, seapLotLines()],
                'lotsrevised' => [SEAP_CONTRACT_HEADER, seapLotLines(withTranscom: false)],
                // A sheet that is no report: none of the kinds' own columns.
                'unknown' => [['Coloana A', 'Coloana B'], [['x', 'y']]],
                // The contract changes of 2023's first quarters: a title above the header, the values' title unnumbered.
                'changes2023' => [
                    ['Raport Date din modificare contract Trimestru', '', '', '', '', '', '', '', '', '', ''],
                    [
                        ['Autoritate contractanta', 'CUI autoritate contractanta', 'Numar contract', 'Data contract', 'Număr anunț atribuire',
                            'Dată anunț de modificare', ' Descrierea modificarilor ', ' Creșterea prețului', '', '', ''],
                        ['', '', '', '', '', '', '', 'Valoarea totala actualizata a contractului', 'Moneda', 'Valoarea totala a contractului dupa modificari', 'Moneda'],
                        ['Comuna Daesti', '2540651', '4200', '2026-04-03', 'SCNA1134547', '2026-07-01', 'Durata contractului se prelungeste',
                            1781090, 'RON', 1900000, 'RON'],
                    ],
                ],
                // The older contract changes (2022, 2024's first two quarters): names accented, and the values under one
                // merged title, told apart only by a second header row, which carries no notice and is passed over.
                'changesold' => [
                    ['Denumire autoritate contractanta', 'CUI autoritate contractanta', 'Numar contract', 'Data contract',
                        'Număr anunț atribuire', 'Dată anunț de modificare', 'Secunea VII.2.1) Descrierea modificarilor',
                        "Sectiunea VII.2.2. Motivele modificarii\nCaz 4.    Modificări nesubstanțiale", '', 'VII.2.3 Creșterea prețului', '', '', ''],
                    [
                        ['', '', '', '', '', '', '', 'Caz 4', 'Modificări de valoare scăzută', 'Valoarea totala actualizata a contractului', 'Moneda',
                            'Valoarea totala a contractului dupa modificari', 'Moneda'],
                        ['Comuna Daesti', '2540651', '4200', '2026-04-03', 'SCNA1134547', '2026-07-01', 'Durata contractului se prelungeste', 'Da', '',
                            36378.35, 'RON', 58205.36, 'RON'],
                    ],
                ],
                default => SEAP_REPORTS[$key],
            };

            $writer = new Writer();
            $writer->openToFile($destPath);
            $writer->addRow(Row::fromValues($header));

            foreach ($rows as $row) {
                $writer->addRow(Row::fromValues($row));
            }

            $writer->close();

            return new FetchResponse(200, '');
        }
    };
}

function importSeap(HttpFetcher $catalogue): int
{
    // The importer and its fetch are singletons holding the fetcher they were built with: a new catalogue needs new ones.
    app()->instance(HttpFetcher::class, $catalogue);
    app()->forgetInstance(BulkFetch::class);
    app()->forgetInstance(CkanClient::class);
    app()->forgetInstance(ImportSeapReports::class);

    return app(ImportSeapReports::class)->import();
}

beforeEach(function (): void {
    Storage::fake('companies-test');
    referencesLoaded();
});

it('loads every kind of report into the record, each repeated text once', function (): void {
    $written = importSeap(seapCatalogue(['contracts', 'procedures', 'awards', 'changes', 'direct', 'notices']));

    expect($written)->toBe(12)
        ->and(SeapProcedure::query()->count())->toBe(2)
        ->and(SeapProcedureLot::query()->count())->toBe(2)
        ->and(SeapContract::query()->count())->toBe(5)
        ->and(SeapContractChange::query()->count())->toBe(1)
        ->and(SeapDirectAcquisition::query()->count())->toBe(2)
        // Two of the parties appear in many rows; each is one row. SALUBRITATE and NAKEELECTRICAL share a CUI.
        ->and(SeapParty::query()->count())->toBe(10)
        ->and(SeapTerm::query()->where('kind', SeapTermKind::ProcedureType->value)->where('label', 'Procedura simplificata')->count())->toBe(1)
        ->and(SeapCpvCode::query()->find('45453000-7')?->label)->toBe('Lucrari de reparatii generale');

    $procedure = SeapProcedure::query()->where('notice_no', 'SCN1174401')->sole();
    expect($procedure->estimated_value_bani)->toBe(340021427)
        ->and($procedure->published_at?->toDateString())->toBe('2026-04-16')
        ->and($procedure->has_lots)->toBeFalse();
});

it('keeps every winner of a contract won jointly, and every contract under one notice', function (): void {
    importSeap(seapCatalogue(['procedures', 'contracts']));

    $daesti = SeapContract::query()->with(['winners', 'procedure'])->where('award_notice_no', 'SCNA1134547')->sole();
    expect($daesti->winners->pluck('cui')->all())->toEqualCanonicalizing(['43855770', '8982792'])
        ->and($daesti->value_bani)->toBe(275000000)
        ->and($daesti->contract_date?->toDateString())->toBe('2026-06-16')
        // The title is the procedure's: the contracts report carries none of its own.
        ->and($daesti->title())->toBe('Consolidare si reabilitare Scoala primara sat Fedelesoiu');

    expect(SeapContract::query()->where('award_notice_no', 'CAN1099956')->pluck('contract_no')->sort()->values()->all())
        ->toBe(['1395', '1396', '1397']);

    // Each winner is credited the contract in full.
    expect(CompanyProcurementStat::query()->find('8982792')?->total_value_bani)->toBe(275000000)
        ->and(CompanyProcurementStat::query()->find('6309553')?->contracts_count)->toBe(2);
});

it('keeps a foreign winner by its own code, never as a Romanian CUI', function (): void {
    importSeap(seapCatalogue(['contracts']));

    $dutch = SeapParty::query()->where('name', 'DUTCH WORKS BV')->sole();
    expect($dutch->cui)->toBeNull()
        ->and($dutch->foreign_code)->toBe('NL 817417813B01')
        ->and(CompanyProcurementStat::query()->find('817417813'))->toBeNull();
});

it('reads a contract awarded without a call with its own title, and a direct-award notification by its object', function (): void {
    importSeap(seapCatalogue(['awards', 'notices']));

    expect(SeapContract::query()->where('award_notice_no', 'CAN1160367')->sole()->title())->toBe('MATERIALE SANITARE')
        ->and(SeapDirectAcquisition::query()->where('number', 'DAN2646170')->sole()->title)->toBe('PREST SERVICII ELECTRICE');
});

it('links a contract to its procedure when the procedure arrives in a later import', function (): void {
    importSeap(seapCatalogue(['contracts']));
    expect(SeapContract::query()->where('award_notice_no', 'SCNA1134547')->sole()->procedure_id)->toBeNull();

    importSeap(seapCatalogue(['contracts', 'procedures']));
    expect(SeapContract::query()->where('award_notice_no', 'SCNA1134547')->sole()->procedure_id)
        ->toBe(SeapProcedure::query()->where('notice_no', 'SCN1174401')->sole()->id);
});

it('updates rather than duplicates when a republished file is read again', function (): void {
    importSeap(seapCatalogue(['contracts', 'changes', 'direct']));
    importSeap(seapCatalogue(['contracts', 'changes', 'direct'], modified: '2026-11-01T00:00:00'));

    // Four contracts: the jointly won one is two rows of the file.
    expect(SeapContract::query()->count())->toBe(4)
        ->and(SeapContractChange::query()->count())->toBe(1)
        ->and(SeapDirectAcquisition::query()->count())->toBe(1)
        ->and(SourceRun::query()->where('source', 'seap_od')->where('status', 'success')->count())->toBe(6);
});

it('skips a file that has not changed since it was last read', function (): void {
    importSeap(seapCatalogue(['direct']));

    expect(importSeap(seapCatalogue(['direct'])))->toBe(0)
        ->and(SourceRun::query()->where('status', 'skipped_unchanged')->count())->toBe(1);
});

it('works out the totals and rankings again on a day no report changed', function (): void {
    importSeap(seapCatalogue(['direct']));
    DB::table(ProcurementRollup::PERIODS_TABLE)->delete();

    // The last twelve months move a day, and where a party is moves with the registers: the daily run builds them anyway.
    expect(importSeap(seapCatalogue(['direct'])))->toBe(0)
        ->and(DB::table(ProcurementRollup::PERIODS_TABLE)->count())->toBeGreaterThan(0);
});

it('reads an unchanged file again when forced', function (): void {
    importSeap(seapCatalogue(['lots']));
    app()->instance(HttpFetcher::class, seapCatalogue(['lots']));
    app()->forgetInstance(BulkFetch::class);
    app()->forgetInstance(CkanClient::class);
    app()->forgetInstance(ImportSeapReports::class);

    expect(app(ImportSeapReports::class)->import(force: true))->toBe(9)
        ->and(SeapContract::query()->count())->toBe(4)
        ->and(SourceRun::query()->where('status', 'skipped_unchanged')->count())->toBe(0);
});

it('reads a file as the kind its header shows when its title names another', function (): void {
    // ADR's T2 2025 "awards without a prior notice" is the direct-award notifications report.
    importSeap(seapCatalogue(['awards'], serve: ['awards' => 'notices']));

    $run = SourceRun::query()->where('resource_id', 'awards')->sole();
    expect(SeapContract::query()->count())->toBe(0)
        ->and(SeapDirectAcquisition::query()->count())->toBe(1)
        ->and(SeapDirectAcquisition::query()->sole()->title)->toBe('PREST SERVICII ELECTRICE')
        ->and($run->status)->toBe(RunStatus::Success)
        ->and($run->message)->toBe('Read as direct award notices: its columns are that report\'s, though its title says awards without call.');
});

it('refuses a file whose header is no report, writing nothing of it, and still reads the year\'s other files', function (): void {
    expect(fn () => importSeap(seapCatalogue(['procedures', 'contracts', 'direct'], serve: ['contracts' => 'unknown'])))
        ->toThrow(RuntimeException::class, "has no 'numar lot' column, nor any other report's own");

    $failed = SourceRun::query()->where('status', RunStatus::Failed)->sole();
    expect($failed->message)->toContain('raport-contracts.xlsx')
        ->and(SeapContract::query()->count())->toBe(0)
        ->and(SeapProcedure::query()->count())->toBe(2)
        ->and(SeapDirectAcquisition::query()->count())->toBe(1);
});

it('names how many files failed when more than one did', function (): void {
    expect(fn () => importSeap(seapCatalogue(['procedures', 'contracts'], serve: ['procedures' => 'unknown', 'contracts' => 'unknown'])))
        ->toThrow(RuntimeException::class, "2 of the year's files failed; the first: raport-procedures.xlsx has no 'denumire procedura' column");
});

it('keeps every lot of a procedure, and names a contract by the lot it was signed for', function (): void {
    importSeap(seapCatalogue(['procedures', 'contracts']));

    $procedure = SeapProcedure::query()->with('lots')->where('notice_no', 'CN1000001')->sole();
    expect($procedure->estimated_value_bani)->toBe(13000000)
        ->and($procedure->lots->sortBy('lot_no')->map(fn (SeapProcedureLot $lot): array => [$lot->lot_no, $lot->title, $lot->estimated_value_bani])->values()->all())
        ->toBe([['1', 'Seringi', 500000], ['2', 'Pansamente', 12500000]]);

    $titles = SeapContract::query()->with(['lots.procedureLot', 'procedure'])->where('award_notice_no', 'CAN1099956')->get()
        ->mapWithKeys(fn (SeapContract $contract): array => [$contract->contract_no => $contract->title()])->sortKeys()->all();
    expect($titles)->toBe(['1395' => 'Seringi', '1396' => 'Seringi', '1397' => 'Pansamente']);
});

it('keeps a contract signed for several lots once, its value counted once', function (): void {
    importSeap(seapCatalogue(['lots']));

    $contract = SeapContract::query()->with(['lots', 'winners'])->where('award_notice_no', 'CAN1173907')->sole();
    expect($contract->contract_no)->toBe('1663')
        // 256 150 lei on each of its three lines: the contract's value, not three contracts' worth.
        ->and($contract->value_bani)->toBe(25615000)
        ->and($contract->lots->sortBy('lot_no')->map(fn (SeapContractLot $lot): array => [$lot->lot_no, $lot->value_bani])->values()->all())
        ->toBe([['27', null], ['28', null], ['29', null]])
        ->and($contract->winners->pluck('cui')->all())->toBe(['53057350'])
        ->and(CompanyProcurementStat::query()->find('53057350')?->total_value_bani)->toBe(25615000)
        ->and(CompanyProcurementStat::query()->find('53057350')?->contracts_count)->toBe(1);
});

it('sums a contract whose lots each have their own value, and keeps each lot its own', function (): void {
    importSeap(seapCatalogue(['lots']));

    $contract = SeapContract::query()->with('lots')->where('award_notice_no', 'CAN1113907')->sole();
    expect($contract->value_bani)->toBe(235600)
        ->and($contract->lots->sortBy('lot_no')->map(fn (SeapContractLot $lot): array => [$lot->lot_no, $lot->value_bani])->values()->all())
        ->toBe([['25', 58000], ['29', 141600], ['34', 36000]]);
});

it('keeps apart the contracts an authority signed with different suppliers under one number', function (): void {
    importSeap(seapCatalogue(['lots']));

    $iasi = SeapContract::query()->with(['lots', 'winners'])->where('award_notice_no', 'CAN1124546')->get()
        ->mapWithKeys(fn (SeapContract $contract): array => [(string) $contract->winners->first()?->name => [$contract->value_bani, $contract->lots->pluck('lot_no')->sort()->values()->all()]])
        ->sortKeys()->all();

    expect($iasi)->toBe([
        'TRANSCOM VIDELE SRL' => [21319200, ['31']],
        'TUNIC PROD S.R.L.' => [65771900, ['174', '175']],
    ]);
});

it('rewrites a notice read again: a contract the file no longer lists goes, the others keep their ids', function (): void {
    importSeap(seapCatalogue(['lots']));
    $tunic = SeapContract::query()->whereHas('winners', fn ($winners) => $winners->where('cui', '3573061'))->sole()->id;

    importSeap(seapCatalogue(['lots'], modified: '2026-11-01T00:00:00', serve: ['lots' => 'lotsrevised']));

    expect(SeapContract::query()->where('award_notice_no', 'CAN1124546')->pluck('id')->all())->toBe([$tunic])
        ->and(SeapContract::query()->count())->toBe(3)
        ->and(SeapContractLot::query()->where('lot_no', '31')->exists())->toBeFalse();
});

it('reads the contract changes in their older form, values and all', function (): void {
    importSeap(seapCatalogue(['changes'], serve: ['changes' => 'changesold']));

    $change = SeapContractChange::query()->sole();

    expect($change->award_notice_no)->toBe('SCNA1134547')
        ->and($change->description)->toBe('Durata contractului se prelungeste')
        ->and($change->published_at?->toDateString())->toBe('2026-07-01')
        ->and($change->value_before_minor)->toBe(3_637_835)
        ->and($change->value_after_minor)->toBe(5_820_536)
        ->and($change->currency?->label)->toBe('RON');
});

it('reads the contract changes of 2023, past the title above their header', function (): void {
    importSeap(seapCatalogue(['changes'], serve: ['changes' => 'changes2023']));

    $change = SeapContractChange::query()->sole();

    expect($change->award_notice_no)->toBe('SCNA1134547')
        ->and($change->description)->toBe('Durata contractului se prelungeste')
        ->and($change->value_before_minor)->toBe(178_109_000)
        ->and($change->value_after_minor)->toBe(190_000_000)
        ->and($change->currency?->label)->toBe('RON');
});
