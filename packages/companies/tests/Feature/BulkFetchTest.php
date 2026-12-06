<?php

declare(strict_types=1);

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
