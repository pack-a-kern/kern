<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Kern\Companies\Contracts\HttpFetcher;
use Kern\Companies\Http\FetchResponse;
use Kern\Companies\Sources\DataGov\BulkFetch;
use Kern\Companies\Sources\DataGov\ResourceRef;

/** A fetcher whose download writes part of a file and then fails, as a timed-out transfer does. */
function failingDownload(): HttpFetcher
{
    return new class () implements HttpFetcher {
        public function get(string $url, array $headers = []): FetchResponse
        {
            throw new RuntimeException('not used');
        }

        public function post(string $url, string $body, array $headers = []): FetchResponse
        {
            throw new RuntimeException('not used');
        }

        public function download(string $url, string $destPath, array $headers = []): FetchResponse
        {
            file_put_contents($destPath, 'PARTIAL');

            throw new RuntimeException('Operation timed out');
        }
    };
}

function bulkRef(): ResourceRef
{
    return new ResourceRef('ds', 'Dataset', 'res', 'https://data.gov.ro/x/od.csv', 'csv', null, null, 'od.csv', 'OD');
}

/** The pid of a process that has just exited — one that certainly no longer exists. */
function deadPid(): int
{
    $process = proc_open(['true'], [], $pipes);
    $pid = proc_get_status($process)['pid'];
    proc_close($process);

    return $pid;
}

/** The download directory the suite configures. */
function downloadDir(): string
{
    return config('companies.storage.download_dir');
}

/** A download file named as `BulkFetch` names one for this machine and that process. */
function downloadFile(int $pid, ?string $host = null): string
{
    @mkdir(downloadDir(), 0700, true);

    return downloadDir() . '/' . BulkFetch::filePrefix($host ?? BulkFetch::host(), $pid) . bin2hex(random_bytes(3));
}

/** @return list<string> this process's own downloads */
function ownDownloads(): array
{
    return glob(downloadDir() . '/' . BulkFetch::filePrefix(BulkFetch::host(), getmypid()) . '*') ?: [];
}

/** Run a fetch made to fail, for what it removed before it started. */
function fetchAndFail(): void
{
    app()->instance(HttpFetcher::class, failingDownload());

    try {
        app(BulkFetch::class)->fetch(bulkRef(), 'test');
    } catch (RuntimeException) {
        // The transfer is made to fail; what is checked is what the fetch removed first.
    }
}

/** Rebuild what reads the download directory, after a test changes it. */
function rebindDownloads(string $dir): void
{
    config(['companies.storage.download_dir' => $dir]);
    app()->forgetInstance(Kern\Companies\Config\CompaniesConfig::class);
    app()->forgetInstance(BulkFetch::class);
}

it('removes a partial download when the transfer fails', function (): void {
    app()->instance(HttpFetcher::class, failingDownload());
    $before = ownDownloads();

    expect(fn () => app(BulkFetch::class)->fetch(bulkRef(), 'test'))->toThrow(RuntimeException::class, 'timed out')
        ->and(ownDownloads())->toBe($before);
});

it('removes this machine\'s download whose process is gone, and leaves a live one\'s alone', function (): void {
    $orphan = downloadFile(deadPid());
    $live = downloadFile(posix_getppid());
    file_put_contents($orphan, 'LEFT BY A KILLED WORKER');
    file_put_contents($live, 'ANOTHER IMPORT READING THIS');

    fetchAndFail();

    expect(file_exists($orphan))->toBeFalse()
        ->and(file_exists($live))->toBeTrue();

    unlink($live);
})->skip(! function_exists('posix_getpgid'), 'Needs POSIX to tell whether a process exists.');

it('judges a download naming this very process by age, as a killed worker whose id was reused left it', function (): void {
    $recent = downloadFile(getmypid());
    $abandoned = downloadFile(getmypid());
    file_put_contents($recent, 'READ BY THIS PROCESS');
    file_put_contents($abandoned, 'LEFT BY A KILLED WORKER THAT HAD THIS PID');
    touch($abandoned, time() - (25 * 3600));

    fetchAndFail();

    expect(file_exists($recent))->toBeTrue()
        ->and(file_exists($abandoned))->toBeFalse();

    unlink($recent);
});

it('judges another machine\'s download by age alone, never by a process id it cannot see', function (): void {
    // A pid that is dead here says nothing about another machine, where it may be the import reading the file.
    $recent = downloadFile(deadPid(), 'another_container');
    $abandoned = downloadFile(deadPid(), 'another_container');
    file_put_contents($recent, 'AN IMPORT ON ANOTHER CONTAINER, READING');
    file_put_contents($abandoned, 'LEFT BY A CONTAINER SINCE REMOVED');
    touch($abandoned, time() - (25 * 3600));   // unwritten for longer than the configured 24 hours

    fetchAndFail();

    expect(file_exists($recent))->toBeTrue()
        ->and(file_exists($abandoned))->toBeFalse();

    unlink($recent);
});

it('downloads into the configured directory, creating it, and a relative one under storage', function (): void {
    app()->instance(HttpFetcher::class, failingDownload());
    $relative = 'app/companies-downloads-' . bin2hex(random_bytes(4));
    rebindDownloads($relative);

    try {
        app(BulkFetch::class)->fetch(bulkRef(), 'test');
    } catch (RuntimeException) {
        // The transfer is made to fail; the directory is made before it starts.
    }

    expect(is_dir(storage_path($relative)))->toBeTrue();

    rmdir(storage_path($relative));
});

it('refuses a download directory it cannot use rather than writing anywhere else', function (): void {
    $notADirectory = tempnam(sys_get_temp_dir(), 'companies-not-a-dir-');
    rebindDownloads($notADirectory);
    app()->instance(HttpFetcher::class, failingDownload());

    expect(fn () => app(BulkFetch::class)->fetch(bulkRef(), 'test'))
        ->toThrow(RuntimeException::class, 'download directory');

    unlink($notADirectory);
});

/** A fetcher whose download writes the given bytes, as a finished transfer does. */
function succeedingDownload(string $bytes): HttpFetcher
{
    return new class ($bytes) implements HttpFetcher {
        public function __construct(private string $bytes)
        {
        }

        public function get(string $url, array $headers = []): FetchResponse
        {
            throw new RuntimeException('not used');
        }

        public function post(string $url, string $body, array $headers = []): FetchResponse
        {
            throw new RuntimeException('not used');
        }

        public function download(string $url, string $destPath, array $headers = []): FetchResponse
        {
            file_put_contents($destPath, $this->bytes);

            return new FetchResponse(200, '', []);
        }
    };
}

/** One edition of the same file: a new resource id, the same name. */
function edition(string $id, string $name = 'od.csv'): ResourceRef
{
    return new ResourceRef('ds', 'Dataset', $id, "https://data.gov.ro/{$id}/{$name}", 'csv', null, null, $name, 'OD');
}

it('keeps only the newest copies of a file published again, and the runs that pointed at the rest keep none', function (): void {
    Storage::fake('companies-test');
    $disk = Storage::disk('companies-test');
    $fetch = function (string $id, int $age, string $name = 'od.csv') use ($disk): string {
        app()->instance(HttpFetcher::class, succeedingDownload("edition {$id}"));
        app()->forgetInstance(BulkFetch::class);
        $fetched = app(BulkFetch::class)->fetch(edition($id, $name), 'datagov/onrc');
        app(BulkFetch::class)->cleanup($fetched);
        // Editions land months apart; the store orders copies by when each was written.
        touch($disk->path("companies/{$fetched->evidenceKey}"), time() - $age);

        return $fetched->evidenceKey;
    };

    $oldest = $fetch('r1', 400);
    $run = Kern\Companies\Models\SourceRun::query()->create([
        'id' => (string) Illuminate\Support\Str::orderedUuid(),
        'source' => 'onrc',
        'status' => Kern\Companies\Enums\RunStatus::Success,
        'started_at' => now(),
        'evidence_key' => $oldest,
    ]);
    $fetch('r2', 300);
    $fetch('r3', 200);
    $other = $fetch('x1', 500, 'n_caen.csv');
    $newest = $fetch('r4', 0);

    expect($disk->exists("companies/{$oldest}"))->toBeFalse()
        ->and($disk->exists('companies/datagov/onrc/r1'))->toBeFalse()
        ->and($disk->exists("companies/{$newest}"))->toBeTrue()
        ->and($disk->exists('companies/datagov/onrc/r2/od.csv'))->toBeTrue()
        ->and($disk->exists('companies/datagov/onrc/r3/od.csv'))->toBeTrue()
        // Another file is not another copy: it is kept, however old.
        ->and($disk->exists("companies/{$other}"))->toBeTrue()
        ->and($run->fresh()?->evidence_key)->toBeNull();
});

it('refuses, before downloading, a catalogue resource whose id or file name would climb out of its folder', function (string $id, string $name): void {
    Storage::fake('companies-test');
    app()->instance(HttpFetcher::class, succeedingDownload('x'));
    app()->forgetInstance(BulkFetch::class);
    $before = ownDownloads();

    expect(fn () => app(BulkFetch::class)->fetch(edition($id, $name), 'datagov/onrc'))
        ->toThrow(RuntimeException::class, 'cannot name a stored copy')
        ->and(Storage::disk('companies-test')->allFiles())->toBe([])
        ->and(ownDownloads())->toBe($before);
})->with([
    'id climbing' => ['../victim', 'od.csv'],
    'id with a slash' => ['a/b', 'od.csv'],
    'name climbing' => ['r1', '..'],
    'name with a slash' => ['r1', '../../x.csv'],
    'name of dots' => ['r1', '...'],
]);
