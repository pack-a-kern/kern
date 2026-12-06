<?php

declare(strict_types=1);

use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Kern\Companies\Config\AnafConfig;
use Kern\Companies\Config\CompaniesConfig;
use Kern\Companies\Contracts\HttpFetcher;
use Kern\Companies\Enums\CompanyStatus;
use Kern\Companies\Enums\RunStatus;
use Kern\Companies\Http\FetchResponse;
use Kern\Companies\Models\Company;
use Kern\Companies\Models\CompanyTaxStatus;
use Kern\Companies\Models\SourceRun;
use Kern\Companies\Sources\Anaf\AnafPace;
use Kern\Companies\Sources\Anaf\RefreshDueTaxStatuses;

/**
 * An ANAF that answers each request about the CUIs it was sent — found, unless listed as unknown — and that
 * can be made to fail from a given request on. It records the CUIs of every request.
 */
function liveAnaf(array $unknown = [], ?int $failFromRequest = null): HttpFetcher
{
    return new class ($unknown, $failFromRequest) implements HttpFetcher {
        /** @var list<list<string>> */
        public array $requests = [];

        public function __construct(private array $unknown, private ?int $failFromRequest)
        {
        }

        public function get(string $url, array $headers = []): FetchResponse
        {
            throw new RuntimeException('not used');
        }

        public function download(string $url, string $destPath, array $headers = []): FetchResponse
        {
            throw new RuntimeException('not used');
        }

        public function post(string $url, string $body, array $headers = []): FetchResponse
        {
            $cuis = array_map(static fn (array $item): string => (string) $item['cui'], json_decode($body, true));
            $this->requests[] = $cuis;

            if ($this->failFromRequest !== null && count($this->requests) >= $this->failFromRequest) {
                return new FetchResponse(503, 'Service Unavailable');
            }

            $found = array_values(array_filter($cuis, fn (string $cui): bool => ! in_array($cui, $this->unknown, true)));

            return new FetchResponse(200, json_encode([
                'found' => array_map(static fn (string $cui): array => [
                    'date_generale' => ['cui' => (int) $cui],
                    'inregistrare_scop_Tva' => ['scpTVA' => true],
                ], $found),
                'notFound' => array_map('intval', array_values(array_intersect($cuis, $this->unknown))),
            ], JSON_THROW_ON_ERROR));
        }
    };
}

function company(string $cui, CompanyStatus $status = CompanyStatus::Active): void
{
    Company::query()->create(['cui' => $cui, 'reg_com' => "J/{$cui}", 'name' => "Firma {$cui}", 'source' => 'onrc']);
    holdsState("J/{$cui}", $status, $status === CompanyStatus::Radiated ? 1084 : 1048, $status->value);
}

function checkedAt(string $cui, Carbon $at): void
{
    CompanyTaxStatus::query()->create([
        'cui' => $cui, 'found' => true, 'vat_payer' => false, 'cash_vat' => false, 'split_vat' => false,
        'inactive' => false, 'efactura' => false, 'checked_at' => $at, 'source' => 'anaf',
    ]);
}

/** Use these ANAF limits for the rest of the test. */
function anafLimits(int $batchSize, int $perRun): void
{
    config(['companies.anaf.batch_size' => $batchSize, 'companies.anaf.refresh_per_run' => $perRun]);
    app()->forgetInstance(CompaniesConfig::class);
    app()->forgetInstance(AnafConfig::class);
}

beforeEach(function (): void {
    Storage::fake('companies-test');
    referencesLoaded();
});

it('checks the never-checked and the stale, skipping the current and the dissolved', function (): void {
    company('101');                       // never checked
    company('102');                       // stale: checked longer ago than the 60-day life
    company('103');                       // current
    company('104', CompanyStatus::Radiated);           // dissolved: never asked about
    checkedAt('102', Carbon::now()->subDays(61));
    checkedAt('103', Carbon::now()->subDays(5));

    $anaf = liveAnaf();
    app()->instance(HttpFetcher::class, $anaf);

    $run = app(RefreshDueTaxStatuses::class)->run();

    expect(collect($anaf->requests)->flatten()->sort()->values()->all())->toBe(['101', '102'])
        ->and($run->status)->toBe(RunStatus::Success)
        ->and($run->rows_written)->toBe(2)
        ->and($run->message)->toBe('2 due: 2 found, 0 not known to ANAF.')
        ->and(CompanyTaxStatus::query()->find('102')->checked_at->isToday())->toBeTrue();
});

it('asks about the never-checked first, then the longest-unchecked, up to the per-run limit', function (): void {
    company('201');
    company('202');
    company('203');
    company('204');
    checkedAt('202', Carbon::now()->subDays(90));
    checkedAt('203', Carbon::now()->subDays(70));
    checkedAt('204', Carbon::now()->subDays(80));
    anafLimits(100, 3);

    $anaf = liveAnaf();
    app()->instance(HttpFetcher::class, $anaf);

    app(RefreshDueTaxStatuses::class)->run();

    // 201 never checked; then 202 (90 days) and 204 (80 days) — 203, the most recent, waits for the next run.
    expect($anaf->requests)->toBe([['201', '202', '204']]);
});

it('asks in batches of the configured size, and remembers the CUIs ANAF does not know', function (): void {
    foreach (['301', '302', '303', '304', '305'] as $cui) {
        company($cui);
    }

    anafLimits(2, 5000);
    $anaf = liveAnaf(unknown: ['303']);
    app()->instance(HttpFetcher::class, $anaf);

    $run = app(RefreshDueTaxStatuses::class)->run();

    expect(array_map('count', $anaf->requests))->toBe([2, 2, 1])
        ->and($run->message)->toBe('5 due: 4 found, 1 not known to ANAF.')
        ->and(CompanyTaxStatus::query()->find('303')->found)->toBeFalse();

    // Checked, found or not: the next round has nothing to ask.
    expect(app(RefreshDueTaxStatuses::class)->run())->toBeNull();
});

it('spaces requests at least the configured interval apart', function (): void {
    foreach (['601', '602', '603'] as $cui) {
        company($cui);
    }

    anafLimits(1, 5000);
    app()->instance(HttpFetcher::class, liveAnaf());

    $started = microtime(true);
    app(RefreshDueTaxStatuses::class)->run();

    // Three requests, the suite's interval of one second between each: at least two seconds in all.
    expect(microtime(true) - $started)->toBeGreaterThanOrEqual(2.0);
});

it('stops at the first failed request, keeping what was answered before it', function (): void {
    foreach (['401', '402', '403', '404', '405', '406'] as $cui) {
        company($cui);
    }

    anafLimits(2, 5000);
    $anaf = liveAnaf(failFromRequest: 2);
    app()->instance(HttpFetcher::class, $anaf);

    expect(fn () => app(RefreshDueTaxStatuses::class)->run())
        ->toThrow(RuntimeException::class, 'Stopped after 2 of 6 companies: ANAF answered 503.');

    // The second request failed; no third was sent, and the first batch stays recorded.
    expect($anaf->requests)->toHaveCount(2)
        ->and(CompanyTaxStatus::query()->count())->toBe(2)
        ->and(SourceRun::query()->where('source', 'anaf')->sole()->status)->toBe(RunStatus::Failed);
});

it('leaves no run behind when nothing is due', function (): void {
    company('501', CompanyStatus::Radiated);

    expect(app(RefreshDueTaxStatuses::class)->run())->toBeNull()
        ->and(SourceRun::query()->where('source', 'anaf')->count())->toBe(0);
});

it('holds the turn between requests across processes, for the configured interval', function (): void {
    app(AnafPace::class)->await();

    // Another process asking now finds the turn taken: it is a shared lock, not a sleep in this one.
    $store = Cache::store()->getStore();
    expect($store)->toBeInstanceOf(LockProvider::class)
        ->and($store->lock('companies:anaf:request-turn', 1)->get())->toBeFalse();
});
