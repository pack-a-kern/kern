<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Kern\Companies\Enums\SourceName;
use Kern\Companies\Models\SourceRun;
use Kern\Companies\Queries\SourceStatus;

/** A success, then a later failure, for each of `$sources` — so latest attempt and latest success differ. */
function seedRuns(array $sources): void
{
    foreach ($sources as $index => $source) {
        $day = Carbon::parse('2026-11-01')->addDays($index);

        SourceRun::query()->create([
            'source' => $source->value, 'status' => 'success', 'rows_written' => 100 + $index,
            'evidence_key' => "evidence/{$source->value}.csv",
            'started_at' => $day, 'finished_at' => $day->copy()->addMinute(),
        ]);
        SourceRun::query()->create([
            'source' => $source->value, 'status' => 'failed', 'message' => 'timed out',
            'started_at' => $day->copy()->addHour(), 'finished_at' => $day->copy()->addHours(2),
        ]);
    }
}

/** How many queries `overview()` runs. */
function overviewQueries(): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    app(SourceStatus::class)->overview();

    return count(DB::getQueryLog());
}

it('reads each source with its latest attempt and its latest success, which may differ', function (): void {
    seedRuns([SourceName::Onrc, SourceName::Siruta]);

    $overview = app(SourceStatus::class)->overview();
    $onrc = collect($overview['sources'])->firstWhere('source', 'onrc');

    expect($overview['sources'])->toHaveCount(2)
        ->and($onrc['group'])->toBeNull()
        ->and(collect($overview['sources'])->firstWhere('source', 'siruta')['group'])->toBe('references')
        ->and($onrc['latest']['status'])->toBe('failed')
        ->and($onrc['latest']['message'])->toBe('timed out')
        ->and($onrc['latest']['duration_seconds'])->toBe(3600)
        ->and($onrc['latest']['has_evidence'])->toBeFalse()
        ->and($onrc['last_success']['rows_written'])->toBe(100)
        ->and($onrc['last_success']['has_evidence'])->toBeTrue()
        // The storage key itself is never sent: the copy is fetched by its run.
        ->and($onrc['last_success'])->not->toHaveKey('evidence_key')
        ->and(array_column($onrc['recent'], 'status'))->toBe(['failed', 'success']);
});

it('lists each source\'s newest runs up to the configured number, and its last success even when older', function (): void {
    config(['companies.status.recent_runs' => 2]);
    app()->forgetInstance(Kern\Companies\Config\CompaniesConfig::class);
    app()->forgetInstance(Kern\Companies\Config\StatusConfig::class);
    app()->forgetInstance(SourceStatus::class);

    seedRuns([SourceName::Onrc]);
    foreach ([3, 4] as $hour) {
        SourceRun::query()->create(['source' => 'onrc', 'status' => 'failed', 'message' => "try {$hour}",
            'started_at' => Carbon::parse('2026-11-01')->addHours($hour), 'finished_at' => Carbon::parse('2026-11-01')->addHours($hour)]);
    }

    $onrc = app(SourceStatus::class)->overview()['sources'][0];

    expect(array_column($onrc['recent'], 'message'))->toBe(['try 4', 'try 3'])
        ->and($onrc['last_success']['rows_written'])->toBe(100);   // older than the two listed, still shown
});

it('runs the same number of queries however many sources have run', function (): void {
    seedRuns([SourceName::Onrc]);
    $one = overviewQueries();

    seedRuns([SourceName::Siruta, SourceName::Caen, SourceName::CaenAuthorized, SourceName::MinisterulFinantelor]);
    $five = overviewQueries();

    expect($five)->toBe($one);
});

it('counts exactly where there is no planner estimate to read', function (): void {
    expect(app(SourceStatus::class)->overview())
        ->tables_estimated->toBeFalse()
        ->tables->companies->toBe(0);
});

it('counts the files each source keeps, and lists them newest first, a page at a time', function (): void {
    config(['companies.status.files_per_page' => 2]);
    app()->forgetInstance(Kern\Companies\Config\CompaniesConfig::class);
    app()->forgetInstance(Kern\Companies\Config\StatusConfig::class);
    app()->forgetInstance(SourceStatus::class);

    foreach ([1, 2, 3] as $day) {
        SourceRun::query()->create([
            'source' => 'onrc', 'status' => 'success', 'resource_name' => "file-{$day}.csv",
            'evidence_key' => "evidence/onrc-{$day}.csv",
            'started_at' => Carbon::parse('2026-11-01')->addDays($day), 'finished_at' => Carbon::parse('2026-11-01')->addDays($day),
        ]);
    }
    // A run that kept nothing is not a file.
    SourceRun::query()->create(['source' => 'onrc', 'status' => 'failed', 'started_at' => Carbon::parse('2026-11-09')]);
    seedRuns([SourceName::Siruta]);

    $status = app(SourceStatus::class);
    $first = $status->files(SourceName::Onrc, 1);
    $second = $status->files(SourceName::Onrc, 2);

    expect(collect($status->overview()['sources'])->pluck('files', 'source')->all())->toBe(['onrc' => 3, 'siruta' => 1])
        ->and(array_column($first['files'], 'resource_name'))->toBe(['file-3.csv', 'file-2.csv'])
        ->and(array_column($second['files'], 'resource_name'))->toBe(['file-1.csv'])
        ->and([$first['page'], $first['per_page'], $first['total']])->toBe([1, 2, 3])
        ->and($first['files'][0])->not->toHaveKey('evidence_key')
        ->and($status->files(SourceName::Portal, 1))->files->toBe([])->total->toBe(0);
});

it('shows the step that started last, though two of one source started in the same second', function (): void {
    // The ONRC task skips the unchanged states in a moment and opens the firm register in the same second: both
    // runs carry one time, and the screen showed the skipped one while the register was loading.
    $second = Carbon::parse('2026-12-11 10:43:57');
    SourceRun::query()->create([
        // Run ids are time-ordered: this one was made first.
        'id' => '0193b6c0-0000-7000-8000-000000000001', 'source' => SourceName::Onrc->value, 'status' => 'skipped_unchanged',
        'resource_name' => 'od_stare_firma.csv', 'started_at' => $second, 'finished_at' => $second,
    ]);
    SourceRun::query()->create([
        'id' => '0193b6c0-0000-7000-8000-000000000002', 'source' => SourceName::Onrc->value, 'status' => 'running',
        'started_at' => $second,
    ]);

    $onrc = collect(app(SourceStatus::class)->overview()['sources'])->firstWhere('source', 'onrc');

    expect($onrc['latest']['status'])->toBe('running')
        ->and(array_column($onrc['recent'], 'status'))->toBe(['running', 'skipped_unchanged']);
});
