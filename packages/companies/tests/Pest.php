<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Kern\Companies\Contracts\HttpFetcher;
use Kern\Companies\Http\FetchResponse;
use Kern\Companies\Tests\TestCase;

/*
 * `Feature/` boots Laravel over the package's migrations; `Unit/` is plain PHP over plain classes.
 */
uses(TestCase::class, RefreshDatabase::class)->in('Feature');

/** Give a registration number an ONRC state (the decoder's entry is written once) — a company's standing comes from these. */
function holdsState(string $regCom, Kern\Companies\Enums\CompanyStatus $status, int $code = 1048, string $label = 'funcțiune', bool $main = true): void
{
    Kern\Companies\Models\CompanyState::query()->upsert(
        [['code' => $code, 'label' => $label, 'status' => $status->value, 'main' => $main]],
        ['code'],
        ['label', 'status', 'main'],
    );
    Kern\Companies\Models\CompanyStateCode::query()->insert(['reg_com' => $regCom, 'code' => $code]);
    // As an import does once the states are written.
    app(Kern\Companies\Ingestion\CompanyStandings::class)->refreshAll();
}

/** A courts' portal that answers every search with `$body`, counting the searches. */
function fakePortal(string $body): HttpFetcher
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

/** A `CautareDosare` SOAP answer with three cases — the third another company's, whose name holds this one's — shared by the parser and the fetch tests. */
function portalXml(): string
{
    return <<<'XML'
<?xml version="1.0" encoding="utf-8"?>
<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:xsd="http://www.w3.org/2001/XMLSchema">
  <soap:Body>
    <CautareDosareResponse xmlns="portalquery.just.ro">
      <CautareDosareResult>
        <Dosar>
          <parti>
            <DosarParte><nume>POPESCU ION</nume><calitateParte>Creditor</calitateParte></DosarParte>
            <DosarParte><nume>EXEMPLU HERĂSTRĂU S.R.L.</nume><calitateParte>Debitor</calitateParte></DosarParte>
          </parti>
          <numar>4443/3/2024</numar>
          <data>2024-02-12T00:00:00+02:00</data>
          <institutie>TribunalulBUCURESTI</institutie>
          <obiect>procedura insolventei</obiect>
          <stadiuProcesualNume>Fond</stadiuProcesualNume>
          <categorieCazNume>Faliment</categorieCazNume>
          <dataModificare>2024-03-01T10:00:00+02:00</dataModificare>
        </Dosar>
        <Dosar>
          <parti>
            <DosarParte><nume>SOCIETATEA EXEMPLU HERASTRAU SRL</nume><calitateParte>Parat</calitateParte></DosarParte>
          </parti>
          <numar>17637/299/2024</numar>
          <data>2024-06-11T00:00:00+03:00</data>
          <institutie>JudecatoriaSECTORUL1BUCURESTI</institutie>
          <obiect>cerere de valoare redusa</obiect>
          <stadiuProcesualNume>Fond</stadiuProcesualNume>
          <dataModificare>2024-06-15T09:00:00+03:00</dataModificare>
        </Dosar>
        <Dosar>
          <parti>
            <DosarParte><nume>ALTA EXEMPLU HERASTRAU SRL</nume><calitateParte>Terţ poprit</calitateParte></DosarParte>
          </parti>
          <numar>900/281/2024</numar>
          <data>2024-07-01T00:00:00+03:00</data>
          <institutie>JudecatoriaPLOIESTI</institutie>
          <obiect>validare poprire</obiect>
          <stadiuProcesualNume>Fond</stadiuProcesualNume>
          <dataModificare>2024-07-02T09:00:00+03:00</dataModificare>
        </Dosar>
      </CautareDosareResult>
    </CautareDosareResponse>
  </soap:Body>
</soap:Envelope>
XML;
}

/** The reference data loaded once, as an import that builds on it requires ({@see Kern\Companies\Reference\ReferenceData}). */
function referencesLoaded(): void
{
    foreach (['siruta', 'caen', 'mf_payers'] as $source) {
        Kern\Companies\Models\SourceRun::query()->create([
            'id' => (string) Illuminate\Support\Str::orderedUuid(), 'source' => $source, 'status' => 'success',
            'started_at' => now()->subDay(), 'finished_at' => now()->subDay(),
        ]);
    }
}

/** A finished SEAP import run, for facts written in a test to name. */
function seapRun(): string
{
    $id = (string) Illuminate\Support\Str::orderedUuid();
    Kern\Companies\Models\SourceRun::query()->create([
        'id' => $id, 'source' => 'seap_od', 'status' => 'success', 'started_at' => now(), 'finished_at' => now(),
    ]);

    return $id;
}

/** A SEAP party: a Romanian one by CUI, else a foreign one by its code. */
function seapParty(string $name, ?string $cui, ?string $foreignCode = null): Kern\Companies\Models\SeapParty
{
    return Kern\Companies\Models\SeapParty::query()->create([
        'party_key' => $cui !== null ? "ro:{$cui}" : "x:{$foreignCode}",
        'cui' => $cui,
        'foreign_code' => $foreignCode,
        'name' => $name,
    ]);
}

/**
 * A contract and who won it.
 *
 * @param  array<string, mixed>  $attributes
 * @param  list<Kern\Companies\Models\SeapParty>  $winners
 */
function seapContract(array $attributes, array $winners): Kern\Companies\Models\SeapContract
{
    $contract = Kern\Companies\Models\SeapContract::query()->create($attributes + [
        'contract_key' => bin2hex(random_bytes(20)), 'contract_no' => '1', 'source_run_id' => seapRun(),
    ]);
    $contract->winners()->attach(array_map(static fn (Kern\Companies\Models\SeapParty $party): int => $party->id, $winners));

    return $contract;
}

/** @param  array<string, mixed>  $attributes */
function seapAcquisition(array $attributes): Kern\Companies\Models\SeapDirectAcquisition
{
    return Kern\Companies\Models\SeapDirectAcquisition::query()->create($attributes + ['source_run_id' => seapRun()]);
}

/**
 * A slice of the SIRUTA nomenclature as the official file has it: Vâlcea, with the commune Dăești and a second
 * commune that also has a village Dăești (and both a village Runcu); Brașov's municipality; Bucharest, its
 * municipality and two sectors.
 */
/** The id of a place's spelling, held — and matched — as an import holds it. */
function placeId(string $county, string $locality): int
{
    return (int) app(Kern\Companies\Reference\PlaceNames::class)
        ->pointAtPlaces([['county_name' => $county, 'locality_name' => $locality]])[0]['place_name_id'];
}

function sirutaSlice(): void
{
    $units = [
        [387, 'JUDEŢUL VÂLCEA', 'county', 1, 38],
        [169351, 'DĂEŞTI', 'commune', 387, 38],
        [169360, 'DĂEŞTI', 'village', 169351, 38],
        [169379, 'RUNCU', 'village', 169351, 38],
        [172377, 'MIHĂEŞTI', 'commune', 387, 38],
        [172402, 'DĂEŞTI', 'village', 172377, 38],
        [172411, 'RUNCU', 'village', 172377, 38],
        [172420, 'BUŞEŞTI', 'village', 172377, 38],
        [167473, 'MUNICIPIUL RÂMNICU VÂLCEA', 'municipality', 387, 38],
        [167482, 'RÂMNICU VÂLCEA', 'locality', 167473, 38],
        // SIRUTA's own spelling, its î lost: the commune is Râşca.
        [59238, 'RIŞCA', 'commune', 387, 38],
        [99999, 'MUNICIPIUL DROBETA-TURNU SEVERIN', 'municipality', 387, 38],
        [83, 'JUDEŢUL BRAŞOV', 'county', 1, 8],
        [40198, 'MUNICIPIUL BRAŞOV', 'municipality', 83, 8],
        [40205, 'BRAŞOV', 'locality', 40198, 8],
        [403, 'MUNICIPIUL BUCUREŞTI', 'county', 1, 40],
        [179132, 'MUNICIPIUL BUCUREŞTI', 'locality', 403, 40],
        [179141, 'BUCUREŞTI SECTORUL 1', 'sector', 179132, 40],
        [179150, 'BUCUREŞTI SECTORUL 2', 'sector', 179132, 40],
    ];

    foreach ($units as [$code, $name, $kind, $parent, $county]) {
        Kern\Companies\Models\TerritorialUnit::query()->create([
            'siruta_code' => $code, 'name' => $name, 'kind' => $kind, 'parent_code' => $parent, 'county_code' => $county,
        ]);
    }
}

/**
 * An authority in Braşov (from the Ministry's register), two suppliers — one in Bucharest Sector 1 (from the
 * ONRC's), one unplaced — and what passed between them:
 *
 *  - CAN1 (2023, 1 000 lei, works), won jointly by both suppliers;
 *  - CAN2 (2024, 3 000 lei, supplies), won by the Bucharest one, titled by nothing but its procedure;
 *  - DA1 (2024, 5 lei, services), supplied by the Bucharest one;
 *  - CAN3, someone else's in Vâlcea.
 *
 * @return array{authority: Kern\Companies\Models\SeapParty, bucharest: Kern\Companies\Models\SeapParty, other: Kern\Companies\Models\SeapParty}
 */
function procurementWorld(): array
{
    sirutaSlice();
    $run = seapRun();
    Kern\Companies\Models\Payer::query()->create(['cui' => '4449402', 'name' => 'MUNICIPIUL BRASOV', 'place_name_id' => placeId('BRAŞOV', 'BRAŞOV'), 'source_run_id' => $run]);
    Kern\Companies\Models\Company::query()->create(['cui' => '100', 'name' => 'EXEMPLU SRL', 'place_name_id' => placeId('Bucureşti', 'Bucureşti Sectorul 1'), 'source' => 'onrc']);

    $authority = seapParty('Municipiul Brasov', '4449402');
    $bucharest = seapParty('EXEMPLU SRL', '100');
    $other = seapParty('ALTA SRL', '200');
    $valcea = seapParty('Comuna Daesti', '300');
    Kern\Companies\Models\Payer::query()->create(['cui' => '300', 'name' => 'COMUNA DAESTI', 'place_name_id' => placeId('Vâlcea', 'Comuna Dăeşti'), 'source_run_id' => $run]);

    $works = Kern\Companies\Models\SeapTerm::query()->create(['kind' => 'contract_type', 'label' => 'Lucrari']);
    $supplies = Kern\Companies\Models\SeapTerm::query()->create(['kind' => 'contract_type', 'label' => 'Furnizare']);
    $services = Kern\Companies\Models\SeapTerm::query()->create(['kind' => 'contract_type', 'label' => 'Servicii']);
    Kern\Companies\Models\SeapCpvCode::query()->create(['code' => '45000000-7', 'label' => 'Lucrari de constructii']);

    $procedure = Kern\Companies\Models\SeapProcedure::query()->create([
        'notice_no' => 'CN1', 'authority_id' => $authority->id, 'title' => 'Asfaltare strazi', 'source_run_id' => $run,
    ]);

    seapContract(['award_notice_no' => 'CAN1', 'authority_id' => $authority->id, 'title' => 'Pod peste Olt', 'cpv_code' => '45000000-7',
        'contract_type_id' => $works->id, 'value_bani' => 100000, 'contract_date' => '2023-05-10'], [$bucharest, $other]);
    seapContract(['award_notice_no' => 'CAN2', 'authority_id' => $authority->id, 'procedure_id' => $procedure->id,
        'contract_type_id' => $supplies->id, 'value_bani' => 300000, 'contract_date' => '2024-02-01'], [$bucharest]);
    seapAcquisition(['number' => 'DA1', 'authority_id' => $authority->id, 'supplier_id' => $bucharest->id, 'title' => 'Laptop',
        'contract_type_id' => $services->id, 'value_bani' => 500, 'finalized_at' => '2024-02-20']);
    seapContract(['award_notice_no' => 'CAN3', 'authority_id' => $valcea->id, 'value_bani' => 999900, 'contract_date' => '2024-03-01'], [$other]);

    app(Kern\Companies\Reference\PlaceNames::class)->placeParties();

    return ['authority' => $authority, 'bucharest' => $bucharest, 'other' => $other];
}
