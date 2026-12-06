<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Kern\Companies\Models\Company;
use Kern\Companies\Models\Payer;
use Kern\Companies\Models\SeapContractChange;
use Kern\Companies\Models\SeapCpvCode;
use Kern\Companies\Models\SeapParty;
use Kern\Companies\Models\SeapTerm;
use Kern\Companies\Reference\PlaceNames;

/**
 * An authority in Braşov (from the Ministry's register), two suppliers — one in Bucharest Sector 1 (from the
 * ONRC's), one unplaced — and what passed between them:
 *
 *  - CAN1 (2023, 1 000 lei, works), won jointly by both suppliers;
 *  - CAN2 (2024, 3 000 lei, supplies), won by the Bucharest one, titled by nothing but its procedure;
 *  - DA1 (2024, 5 lei, services), supplied by the Bucharest one;
 *  - CAN3, someone else's in Vâlcea.
 *
 * @return array{authority: SeapParty, bucharest: SeapParty, other: SeapParty}
 */
function procurementWorld(): array
{
    sirutaSlice();
    $run = seapRun();
    Payer::query()->create(['cui' => '4449402', 'name' => 'MUNICIPIUL BRASOV', 'place_name_id' => placeId('BRAŞOV', 'BRAŞOV'), 'source_run_id' => $run]);
    Company::query()->create(['cui' => '100', 'name' => 'EXEMPLU SRL', 'place_name_id' => placeId('Bucureşti', 'Bucureşti Sectorul 1'), 'source' => 'onrc']);

    $authority = seapParty('Municipiul Brasov', '4449402');
    $bucharest = seapParty('EXEMPLU SRL', '100');
    $other = seapParty('ALTA SRL', '200');
    $valcea = seapParty('Comuna Daesti', '300');
    Payer::query()->create(['cui' => '300', 'name' => 'COMUNA DAESTI', 'place_name_id' => placeId('Vâlcea', 'Comuna Dăeşti'), 'source_run_id' => $run]);

    $works = SeapTerm::query()->create(['kind' => 'contract_type', 'label' => 'Lucrari']);
    $supplies = SeapTerm::query()->create(['kind' => 'contract_type', 'label' => 'Furnizare']);
    $services = SeapTerm::query()->create(['kind' => 'contract_type', 'label' => 'Servicii']);
    SeapCpvCode::query()->create(['code' => '45000000-7', 'label' => 'Lucrari de constructii']);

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

    app(PlaceNames::class)->placeParties();

    return ['authority' => $authority, 'bucharest' => $bucharest, 'other' => $other];
}

it('places each party by its CUI: the Ministry\'s register first, the ONRC\'s otherwise', function (): void {
    procurementWorld();

    $this->getJson('/api/companies/procurement?authority=4449402&kind=direct_acquisition')
        ->assertOk()
        ->assertJsonPath('data.0.authority.county', ['siruta_code' => 83, 'name' => 'JUDEŢUL BRAŞOV'])
        ->assertJsonPath('data.0.authority.locality', ['siruta_code' => 40198, 'name' => 'MUNICIPIUL BRAŞOV'])
        ->assertJsonPath('data.0.winners.0.locality.name', 'BUCUREŞTI SECTORUL 1');

    // A party the registers do not hold is not placed.
    expect(SeapParty::query()->where('cui', '200')->value('place_name_id'))->toBeNull();
});

it('pages what a supplier won, newest first, and sums it by year and month, a joint contract counted once', function (): void {
    procurementWorld();

    $this->getJson('/api/companies/procurement/summary?supplier=RO100')
        ->assertOk()
        ->assertJsonPath('total', 3)
        ->assertJsonPath('total_value_bani', 400500)
        ->assertJsonPath('authorities', 1)
        // Narrowed to a supplier, its co-winner is not among the suppliers counted.
        ->assertJsonPath('suppliers', 1)
        ->assertJsonPath('years', [
            ['period' => '2023', 'count' => 1, 'value_bani' => 100000],
            ['period' => '2024', 'count' => 2, 'value_bani' => 300500],
        ])
        ->assertJsonPath('months.1', ['period' => '2024-02', 'count' => 2, 'value_bani' => 300500]);

    $this->getJson('/api/companies/procurement?supplier=100&per_page=2')
        ->assertOk()
        ->assertJsonPath('total', 3)
        ->assertJsonPath('data.0.number', 'DA1')
        ->assertJsonPath('data.1.number', 'CAN2/1')
        ->assertJsonPath('data.1.title', 'Asfaltare strazi');

    $this->getJson('/api/companies/procurement?supplier=100&per_page=2&page=2')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonCount(2, 'data.0.winners');
});

it('narrows by CPV, kind, title (its own, or its procedure\'s), day and value', function (array $query, array $numbers): void {
    procurementWorld();

    $found = $this->getJson('/api/companies/procurement?' . http_build_query($query))->assertOk()->json('data.*.number');

    expect($found)->toBe($numbers);
})->with([
    'cpv' => [['cpv' => '45000000-7'], ['CAN1/1']],
    'kind' => [['kind' => 'direct_acquisition'], ['DA1']],
    'own title, any case' => [['q' => 'LAPTOP'], ['DA1']],
    'procedure title' => [['q' => 'asfaltare'], ['CAN2/1']],
    'days' => [['from' => '2024-01-01', 'to' => '2024-02-10'], ['CAN2/1']],
    'value in lei' => [['min_value' => '1000', 'max_value' => '3000'], ['CAN2/1', 'CAN1/1']],
]);

it('reads a place on the side asked: where the authority is, where the supplier is, or either', function (string $side, int $count): void {
    procurementWorld();

    $this->getJson("/api/companies/procurement/summary?locality=179141&side={$side}")->assertOk()->assertJsonPath('total', $count);
})->with([
    'the authority in Sector 1' => ['authority', 0],
    'a supplier in Sector 1' => ['supplier', 3],
    'either' => ['either', 3],
]);

it('ranks authorities, suppliers, CPV codes and localities by value, split by kind and contract type', function (): void {
    procurementWorld();

    $this->getJson('/api/companies/procurement/top/suppliers?authority=4449402')
        ->assertOk()
        ->assertJsonPath('data.0.party.cui', '100')
        ->assertJsonPath('data.0.count', 3)
        ->assertJsonPath('data.0.by_kind.direct_acquisition', ['count' => 1, 'value_bani' => 500])
        ->assertJsonPath('data.0.by_type.Furnizare', ['count' => 1, 'value_bani' => 300000])
        ->assertJsonPath('data.1.party.cui', '200');

    $this->getJson('/api/companies/procurement/top/authorities?limit=1')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.name', 'Comuna Daesti');

    $this->getJson('/api/companies/procurement/top/cpv?authority=4449402')
        ->assertOk()
        ->assertJsonPath('data.0', [
            'key' => '45000000-7', 'name' => 'Lucrari de constructii', 'party' => null, 'count' => 1, 'value_bani' => 100000,
            'by_kind' => ['contract' => ['count' => 1, 'value_bani' => 100000]], 'by_type' => ['Lucrari' => ['count' => 1, 'value_bani' => 100000]],
        ]);

    $this->getJson('/api/companies/procurement/top/localities?county=83&side=authority')
        ->assertOk()
        ->assertJsonPath('data.0.key', '40198')
        ->assertJsonPath('data.0.name', 'MUNICIPIUL BRAŞOV')
        ->assertJsonPath('data.0.count', 3);
});

it('answers one record in full: its terms, procedure, lots and amendments', function (): void {
    procurementWorld();
    DB::table((new SeapContractChange())->getTable())->insert([
        'award_notice_no' => 'CAN2', 'contract_no' => '1', 'authority_id' => SeapParty::query()->where('cui', '4449402')->value('id'),
        'description' => 'Prelungire', 'value_before_minor' => 300000, 'value_after_minor' => 350000, 'currency_id' => SeapTerm::query()->create(['kind' => 'currency', 'label' => 'EUR'])->id, 'source_run_id' => seapRun(),
        'contract_date' => '2024-02-01', 'published_at' => '2024-06-01',
    ]);
    $id = (int) DB::table('ext_seap_contracts')->where('award_notice_no', 'CAN2')->value('id');
    // Signed for two lots, the contract's value on both: neither lot has a value of its own.
    DB::table('ext_seap_contract_lots')->insert([['contract_id' => $id, 'lot_no' => '10'], ['contract_id' => $id, 'lot_no' => '9']]);

    $this->getJson("/api/companies/procurement/contract/{$id}")
        ->assertOk()
        ->assertJsonPath('number', 'CAN2/1')
        ->assertJsonPath('lot_count', 2)
        ->assertJsonPath('lots', [
            ['lot_no' => '9', 'title' => null, 'value_bani' => null, 'estimated_value_bani' => null],
            ['lot_no' => '10', 'title' => null, 'value_bani' => null, 'estimated_value_bani' => null],
        ])
        ->assertJsonPath('terms.contract_type', 'Furnizare')
        ->assertJsonPath('procedure.notice_no', 'CN1')
        ->assertJsonPath('changes.0.value_after_minor', 350000)
        ->assertJsonPath('changes.0.currency', 'EUR');

    $acquisition = (int) DB::table('ext_seap_direct_acquisitions')->where('number', 'DA1')->value('id');
    $this->getJson("/api/companies/procurement/direct_acquisition/{$acquisition}")->assertOk()->assertJsonPath('terms.contract_type', 'Servicii');
    $this->getJson('/api/companies/procurement/contract/999999')->assertNotFound();
});

it('resolves a place written as names, in any spelling, to its SIRUTA codes', function (): void {
    sirutaSlice();

    $this->getJson('/api/companies/places?county=brasov&locality=municipiul-brasov')
        ->assertOk()
        ->assertJsonPath('county.siruta_code', 83)
        ->assertJsonPath('locality', ['siruta_code' => 40198, 'name' => 'MUNICIPIUL BRAŞOV']);

    $this->getJson('/api/companies/places?county=brasov&locality=nowhere')->assertNotFound();
});

it('refuses malformed filters before reading anything', function (string $query): void {
    $this->getJson("/api/companies/procurement?{$query}")->assertStatus(422);
})->with([
    'cui' => ['supplier=abc'],
    'cpv' => ['cpv=4500'],
    'side' => ['side=both'],
    'kind' => ['kind=tender'],
    'short text' => ['q=ab'],
    'day' => ['from=2024-13-01'],
    'page size' => ['per_page=100000'],
]);

it('reads a page in the same number of queries however long it is', function (): void {
    $world = procurementWorld();

    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson('/api/companies/procurement?per_page=50')->assertOk();

        return count(DB::getQueryLog());
    };

    $few = $count();

    foreach (range(1, 5) as $i) {
        seapContract(['award_notice_no' => "C{$i}", 'authority_id' => $world['authority']->id, 'contract_date' => "2024-04-0{$i}"], [$world['bucharest'], $world['other']]);
        seapAcquisition(['number' => "D{$i}", 'authority_id' => $world['authority']->id, 'supplier_id' => $world['other']->id, 'finalized_at' => "2024-05-0{$i}"]);
    }

    expect($count())->toBe($few);
});
