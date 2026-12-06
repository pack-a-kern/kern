<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Kern\Companies\Contracts\HttpFetcher;
use Kern\Companies\Enums\CompanyStatus;
use Kern\Companies\Http\FetchResponse;
use Kern\Companies\Ingestion\SnapshotRefused;
use Kern\Companies\Models\Company;
use Kern\Companies\Models\CompanyFormerRegistration;
use Kern\Companies\Models\CompanyState;
use Kern\Companies\Models\CompanyStateCode;
use Kern\Companies\Sources\Onrc\ImportCompanies;
use Kern\Companies\Sources\Onrc\ImportCompanyStatus;

const ONRC_FIRME_HEADER = ['DENUMIRE', 'CUI', 'COD_INMATRICULARE', 'DATA_INMATRICULARE', 'EUID', 'FORMA_JURIDICA',
    'ADR_TARA', 'ADR_LOCALITATE', 'ADR_JUDET', 'ADR_DEN_STRADA', 'ADR_DEN_NR_STRADA', 'ADR_BLOC',
    'ADR_SCARA', 'ADR_ETAJ', 'ADR_APARTAMENT', 'ADR_COD_POSTAL', 'ADR_SECTOR', 'ADR_COMPLETARE'];

/** @return array<string, list<string>> the firm register's rows, by a name the tests use */
beforeEach(fn () => referencesLoaded());

function onrcFirms(): array
{
    return [
        'nordis' => ['NORDIS HERASTRAU S.R.L.', '43314643', 'J40/15218/2020', '11/11/2020', 'ROONRC.J40/15218/2020', 'SRL',
            'România', 'Bucureşti Sectorul 1', 'Bucureşti', 'Bld. Aviatorilor', '41', '', '', '3', '', '011853', '1', 'CAM. 8'],
        // A sole trader with no fiscal code — CUI 0 — must be skipped.
        'soleTrader' => ['FLORIAN I.LUIZA PF', '0', 'F40/35/1991', '22/02/1991', 'ROONRC.F40/35/1991', 'PF',
            'România', 'Bucureşti Sectorul 3', 'Bucureşti', 'Sos. MIHAI BRAVU', '', '', '', '', '', '0', '3', ''],
        'exemplu' => ['EXEMPLU SRL', '12345678', 'J12/100/2010', '05/03/2010', 'ROONRC.J12/100/2010', 'SRL',
            'România', 'Cluj-Napoca', 'Cluj', 'Str. Memorandumului', '28', '', '', '', '', '400114', '', ''],
    ];
}

/**
 * The ONRC catalogue and files, one edition at a time: a test changes the files and calls `nextEdition()`,
 * which re-dates them so the importers do not skip them as unchanged.
 */
final class OnrcFiles implements HttpFetcher
{
    /** @var list<list<string>> */
    public array $firms;

    public string $states = "COD_INMATRICULARE^COD\nJ40/15218/2020^1048\nJ40/15218/2020^2069\nJ12/100/2010^1049\n";

    public string $decoder = "COD^DENUMIRE\n1048^funcțiune\n1049^dizolvare\n1074^întrerupere temporară de activitate\n"
        . "1084^radiată\n1107^insolvență\n2069^sediu expirat\n2071^sediu radiat\n";

    private int $edition = 1;

    public function __construct()
    {
        $this->firms = array_values(onrcFirms());
    }

    public function nextEdition(): void
    {
        $this->edition++;
    }

    public function get(string $url, array $headers = []): FetchResponse
    {
        // The real structure: the OD_* data and the N_* decoders are in two separate datasets, each re-issued
        // per snapshot. The state import must reach N_STARE_FIRMA in the nomenclature one.
        $date = sprintf('2026-05-%02dT00:00:00', $this->edition);

        return new FetchResponse(200, json_encode(['result' => ['results' => [
            [
                'id' => 'ds-firme', 'title' => 'Firme înregistrate la Registrul Comerțului', 'metadata_modified' => $date, 'organization' => ['name' => 'onrc'],
                'resources' => [
                    ['id' => 'rf', 'format' => 'CSV', 'url' => 'https://data.gov.ro/d/firme/resource/rf/download/OD_FIRME.csv', 'last_modified' => $date, 'size' => 10],
                    ['id' => 'rs', 'format' => 'CSV', 'url' => 'https://data.gov.ro/d/firme/resource/rs/download/OD_STARE_FIRMA.csv', 'last_modified' => $date, 'size' => 10],
                ],
            ],
            [
                'id' => 'ds-nom', 'title' => 'Nomenclatoare utilizate în decodificarea stării firmei', 'metadata_modified' => $date, 'organization' => ['name' => 'onrc'],
                'resources' => [
                    ['id' => 'rn', 'format' => 'CSV', 'url' => 'https://data.gov.ro/d/nom/resource/rn/download/N_STARE_FIRMA.csv', 'last_modified' => $date, 'size' => 10],
                ],
            ],
        ]]], JSON_THROW_ON_ERROR));
    }

    public function post(string $url, string $body, array $headers = []): FetchResponse
    {
        throw new RuntimeException('not used');
    }

    public function download(string $url, string $destPath, array $headers = []): FetchResponse
    {
        file_put_contents($destPath, match (true) {
            stripos($url, 'OD_FIRME') !== false => implode('^', ONRC_FIRME_HEADER) . "\n"
                . implode("\n", array_map(static fn (array $r): string => implode('^', $r), $this->firms)) . "\n",
            stripos($url, 'OD_STARE_FIRMA') !== false => $this->states,
            default => $this->decoder,
        });

        return new FetchResponse(200, '');
    }
}

function onrcFiles(): OnrcFiles
{
    Storage::fake('companies-test');
    $files = new OnrcFiles();
    app()->instance(HttpFetcher::class, $files);

    return $files;
}

/** One ONRC run as the task runs it: the states first, then the firm register. */
function importOnrc(?int $maxRemovedPercent = null): void
{
    app(ImportCompanyStatus::class)->import($maxRemovedPercent);
    app(ImportCompanies::class)->import($maxRemovedPercent);
}

function onrcCompany(string $cui): Company
{
    return Company::query()->withStatus()->where('cui', $cui)->sole();
}

it('imports the company base record from OD_FIRME, skipping sole traders with no CUI', function (): void {
    onrcFiles();

    $run = app(ImportCompanies::class)->import();

    expect($run->rows_written)->toBe(2)
        ->and($run->message)->toBe('2 companies in the file: 2 added, 0 changed, 0 no longer listed, 0 listed again.')
        ->and(Company::query()->count())->toBe(2)
        ->and(Company::query()->where('cui', '0')->exists())->toBeFalse();

    $nordis = onrcCompany('43314643');

    expect($nordis->name)->toBe('NORDIS HERASTRAU S.R.L.')
        ->and($nordis->reg_com)->toBe('J40/15218/2020')
        ->and($nordis->legal_form)->toBe('SRL')
        ->and($nordis->place?->county_name)->toBe('Bucureşti')
        ->and($nordis->place?->locality_name)->toBe('Bucureşti Sectorul 1')
        ->and($nordis->postal_code)->toBe('011853')
        ->and($nordis->registered_at->format('Y-m-d'))->toBe('2020-11-11')
        ->and($nordis->address)->toContain('Bld. Aviatorilor')
        ->and($nordis->raw_object_key)->toBe($run->evidence_key)
        ->and($nordis->missing_since)->toBeNull()
        ->and($nordis->status)->toBe(CompanyStatus::Unknown)      // no states read yet: honestly unknown
        // Its place's spelling is in the dictionary — unresolved, as no SIRUTA is loaded here.
        ->and($nordis->place?->locality_siruta_code)->toBeNull();
});

it('keeps every state a company holds, and reads a company\'s standing from them', function (): void {
    onrcFiles();

    importOnrc();

    expect(CompanyState::query()->findOrFail(2069))
        ->label->toBe('sediu expirat')
        ->main->toBeFalse()
        ->and(CompanyState::query()->findOrFail(1048)->main)->toBeTrue();

    // Active and with an expired office lease at once — both kept; the lease is a mention, not a standing.
    expect(CompanyStateCode::query()->where('reg_com', 'J40/15218/2020')->orderBy('code')->pluck('code')->all())->toBe([1048, 2069])
        ->and(onrcCompany('43314643')->status)->toBe(CompanyStatus::Active)
        ->and(onrcCompany('12345678')->status)->toBe(CompanyStatus::Dissolving);
});

it('takes the most severe of several states, and never reads a struck-out office as a struck-out company', function (): void {
    $files = onrcFiles();
    $files->states = "COD_INMATRICULARE^COD\nJ40/15218/2020^1048\nJ40/15218/2020^2071\nJ12/100/2010^1074\nJ12/100/2010^1107\n";

    importOnrc();

    expect(onrcCompany('43314643')->status)->toBe(CompanyStatus::Active)       // 2071 "sediu radiat" is the office
        ->and(onrcCompany('12345678')->status)->toBe(CompanyStatus::Insolvent);  // suspended and insolvent: insolvent
});

it('writes nothing when a new edition changed nothing', function (): void {
    $files = onrcFiles();
    importOnrc();
    $written = Company::query()->pluck('updated_at', 'cui')->map(static fn ($at): string => (string) $at)->all();

    $files->nextEdition();
    $this->travel(1)->days();
    $states = app(ImportCompanyStatus::class)->import();
    $firms = app(ImportCompanies::class)->import();

    expect($states->rows_written)->toBe(0)
        ->and($states->message)->toBe('3 rows in the file: 0 added, 0 removed.')
        ->and($firms->rows_written)->toBe(0)
        ->and(Company::query()->pluck('updated_at', 'cui')->map(static fn ($at): string => (string) $at)->all())->toBe($written);
});

it('writes only the state that changed, and the standing follows', function (): void {
    $files = onrcFiles();
    importOnrc();

    $files->states = "COD_INMATRICULARE^COD\nJ40/15218/2020^1048\nJ40/15218/2020^2069\nJ12/100/2010^1084\n";
    $files->nextEdition();
    $run = app(ImportCompanyStatus::class)->import(100);    // 1 of 3 pairs is a third of this tiny register

    expect($run->message)->toBe('3 rows in the file: 1 added, 1 removed.')
        ->and(onrcCompany('12345678')->status)->toBe(CompanyStatus::Radiated)
        ->and(onrcCompany('43314643')->status)->toBe(CompanyStatus::Active);
});

it('rewrites a changed company, marks one no longer listed, and clears the mark when it returns', function (): void {
    $files = onrcFiles();
    importOnrc();
    $firms = onrcFirms();

    // Nordis renamed; Exemplu gone from the register.
    $renamed = $firms['nordis'];
    $renamed[0] = 'NORDIS HERASTRAU HOLDING S.R.L.';
    $files->firms = [$renamed, $firms['soleTrader']];
    $files->nextEdition();
    $run = app(ImportCompanies::class)->import(100);

    expect($run->message)->toBe('1 companies in the file: 0 added, 1 changed, 1 no longer listed, 0 listed again.')
        ->and(onrcCompany('43314643')->name)->toBe('NORDIS HERASTRAU HOLDING S.R.L.')
        ->and(onrcCompany('43314643')->raw_object_key)->toBe($run->evidence_key)
        ->and(onrcCompany('12345678')->missing_since)->not->toBeNull()
        ->and(onrcCompany('12345678')->name)->toBe('EXEMPLU SRL');          // kept, as it was

    $files->firms = [$renamed, $firms['exemplu']];
    $files->nextEdition();
    $back = app(ImportCompanies::class)->import();

    expect($back->message)->toBe('2 companies in the file: 0 added, 0 changed, 0 no longer listed, 1 listed again.')
        ->and(onrcCompany('12345678')->missing_since)->toBeNull();
});

it('refuses a file that would remove more than the allowed share, unless this run is told the change is real', function (): void {
    $files = onrcFiles();
    importOnrc();

    // A broken edition: the states of one of the two companies gone — 2 of the 3 pairs.
    $files->states = "COD_INMATRICULARE^COD\nJ12/100/2010^1049\n";
    $files->nextEdition();

    expect(fn () => app(ImportCompanyStatus::class)->import())
        ->toThrow(SnapshotRefused::class, 'more than the 10% allowed');
    expect(CompanyStateCode::query()->count())->toBe(3);

    // A broken firm register: one of the two companies left out.
    $files->firms = [onrcFirms()['nordis']];
    expect(fn () => app(ImportCompanies::class)->import())
        ->toThrow(SnapshotRefused::class, 'more than the 10% allowed');
    expect(Company::query()->whereNotNull('missing_since')->count())->toBe(0);

    // Checked, and real: applied for this run.
    app(ImportCompanyStatus::class)->import(100);
    app(ImportCompanies::class)->import(100);

    expect(CompanyStateCode::query()->count())->toBe(1)
        ->and(onrcCompany('12345678')->missing_since)->not->toBeNull();
});

it('keeps the last row of a company the register lists twice', function (): void {
    $files = onrcFiles();
    $firms = onrcFirms();
    $again = $firms['exemplu'];
    $again[0] = 'EXEMPLU SRL (CORECTAT)';
    $files->firms = [$firms['exemplu'], $firms['nordis'], $again];

    $run = app(ImportCompanies::class)->import();

    expect($run->message)->toBe('2 companies in the file: 2 added, 0 changed, 0 no longer listed, 0 listed again.')
        ->and(onrcCompany('12345678')->name)->toBe('EXEMPLU SRL (CORECTAT)');
});

it('keeps the registration a company lives under, and the ones it held before as former ones', function (): void {
    $files = onrcFiles();
    $firms = onrcFirms();
    // DR.MAX was SENSIBLU: struck out of București's register, entered in Ilfov's, the same CUI.
    $now = ['DR.MAX S.R.L.', '9378655', 'J2007000673234', '06/03/2007', 'ROONRC.J2007000673234', 'SRL',
        'România', 'Comuna Mogoşoaia', 'Ilfov', 'AEROPORTULUI', '53', '', '', '', '', '77135', '', ''];
    $before = ['SENSIBLU SRL', '9378655', 'J40/3006/1997', '18/04/1997', 'ROONRC.J40/3006/1997', 'SRL',
        'România', 'Bucureşti Sectorul 4', 'Bucureşti', 'B-dul MARASESTI', '2', 'LOT 1', '', '', '', '', '4', ''];
    // The struck-out one is listed last: the last row must not win.
    $files->firms = [$firms['nordis'], $now, $before];
    $files->states = "COD_INMATRICULARE^COD\nJ40/15218/2020^1048\nJ2007000673234^1048\nJ40/3006/1997^1084\n";

    importOnrc(100);

    $company = onrcCompany('9378655');
    $former = CompanyFormerRegistration::query()->withStatus()->where('cui', '9378655')->sole();

    expect($company->name)->toBe('DR.MAX S.R.L.')
        ->and($company->reg_com)->toBe('J2007000673234')
        ->and($company->getAttribute('status'))->toBe(CompanyStatus::Active)
        ->and($former->name)->toBe('SENSIBLU SRL')
        ->and($former->reg_com)->toBe('J40/3006/1997')
        ->and($former->registered_at?->toDateString())->toBe('1997-04-18')
        ->and($former->status)->toBe(CompanyStatus::Radiated)
        ->and(CompanyFormerRegistration::query()->count())->toBe(1);

    $this->getJson('/api/companies/9378655')
        ->assertOk()
        ->assertJsonPath('company.name', 'DR.MAX S.R.L.')
        ->assertJsonPath('former_registrations.0.name', 'SENSIBLU SRL')
        ->assertJsonPath('former_registrations.0.registered_at', '1997-04-18')
        ->assertJsonPath('former_registrations.0.status', CompanyStatus::Radiated->value);

    // Rewritten whole each run: a file that no longer lists the old registration leaves no former one.
    $files->firms = [$firms['nordis'], $now];
    $files->nextEdition();
    importOnrc(100);

    expect(CompanyFormerRegistration::query()->count())->toBe(0);
});

it('reads the same file again when forced', function (): void {
    onrcFiles();
    importOnrc();
    Company::query()->delete();

    expect(app(ImportCompanies::class)->import()->status->value)->toBe('skipped_unchanged')
        ->and(app(ImportCompanies::class)->import(force: true)->status->value)->toBe('success')
        ->and(Company::query()->count())->toBe(2);
});
