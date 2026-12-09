<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\DataGov;

use Kern\Companies\Contracts\HttpFetcher;
use Kern\Companies\Contracts\ObjectStore;
use Kern\Companies\Models\SourceRun;
use RuntimeException;
use Throwable;

/**
 * Download a catalogue resource to a temporary file and keep its exact bytes as evidence, both by streaming
 * so a file of any size — the ONRC company dump is hundreds of megabytes — never passes through memory. The
 * caller streams rows from the returned temp file and then calls {@see cleanup()} to remove it; the evidence
 * copy in the object store stays, so what was parsed can always be re-read.
 *
 * It downloads into the configured directory, on disk — never the system temp directory, which in a container
 * is often memory counted against the container's limit. The temporary file is named after the machine and
 * the process that own it. A worker stopped at its time limit is killed
 * outright, before any `finally` runs, and its download — hundreds of megabytes — would otherwise stay for
 * good; so each fetch first removes the downloads that are abandoned. The directory may be shared by several
 * machines (containers mounting one volume), where a process id means nothing across them: this machine's
 * files are judged by whether their process still exists, another machine's only by how long they have gone
 * unwritten — so an import running elsewhere is never touched, and a removed container's leftovers still go.
 */
final readonly class BulkFetch
{
    private const TEMP_PREFIX = 'companies-bulk-';

    /**
     * @param  string  $downloadDir  an absolute path; created on first use if missing
     * @param  int  $orphanAfterSeconds  how long another machine's download may go unwritten before it is removed
     */
    public function __construct(
        private HttpFetcher $fetcher,
        private ObjectStore $store,
        private string $downloadDir,
        private int $orphanAfterSeconds,
        private int $keepCopies,
    ) {
    }

    /** This machine, as a download's file name carries it: the host name, reduced to word characters. */
    public static function host(): string
    {
        $name = gethostname();

        return (string) preg_replace('/\W/', '_', $name === false ? php_uname('n') : $name);
    }

    /** The start of the name of a download made on `$host` by process `$pid`. */
    public static function filePrefix(string $host, int $pid): string
    {
        return self::TEMP_PREFIX . "{$host}.{$pid}-";
    }

    /**
     * @param  string  $evidencePrefix  where in the object store the evidence copy goes, by source ("datagov/onrc",
     *     "geonames") — the file is kept under it, by resource id and file name
     */
    public function fetch(ResourceRef $ref, string $evidencePrefix): FetchedResource
    {
        // Both name where the copy is kept, and both come from the publisher's catalogue: a CKAN id is a UUID, and a
        // file name is one segment. Anything else — a `../` aimed at another file's copy — is refused before download.
        if (preg_match('/^[A-Za-z0-9_-]{1,100}$/', $ref->resourceId) !== 1
            || preg_match('/^[\w.() -]{1,200}$/u', $ref->fileName) !== 1
            || trim($ref->fileName, '.') === '') {
            throw new RuntimeException('data.gov.ro listed a resource whose id or file name cannot name a stored copy.');
        }

        $dir = $this->directory();
        $this->removeOrphans($dir);

        $tmp = tempnam($dir, self::filePrefix(self::host(), (int) getmypid()));

        // tempnam() falls back to the system temp directory, silently, when it cannot use the one it is given —
        // the very place this must not write to. A file anywhere else is refused.
        if ($tmp === false || dirname($tmp) !== $dir) {
            if ($tmp !== false) {
                @unlink($tmp);
            }

            throw new RuntimeException("Cannot create a download file in {$dir}.");
        }

        // Whatever stops the download or the evidence copy — a refusal, a timeout, a full disk — the partial
        // file goes with it; only a fetch that succeeded hands its file on, for the caller's cleanup().
        try {
            $response = $this->fetcher->download($ref->url, $tmp);

            if (! $response->successful()) {
                throw new RuntimeException("data.gov.ro answered {$response->status} downloading {$ref->url}.");
            }

            $key = $this->store->putFile("{$evidencePrefix}/{$ref->resourceId}/{$ref->fileName}", $tmp);
        } catch (Throwable $e) {
            @unlink($tmp);

            throw $e;
        }

        $this->keepNewest($evidencePrefix, $ref->fileName, $key);

        return new FetchedResource($ref, $tmp, $key);
    }

    /**
     * The same file published again (the ONRC register, every month) adds a copy of hundreds of MB: only the newest
     * few are kept. A run that pointed at a copy now gone is told it keeps none, so nothing offers it for download.
     * Failing to tidy up does not fail the import — the new copy is stored, and the next fetch tries again.
     */
    private function keepNewest(string $evidencePrefix, string $fileName, string $current): void
    {
        try {
            $deleted = $this->store->keepNewest($evidencePrefix, $fileName, $this->keepCopies, $current);
            if ($deleted !== []) {
                SourceRun::query()->whereIn('evidence_key', $deleted)->update(['evidence_key' => null]);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    public function cleanup(FetchedResource $fetched): void
    {
        if (is_file($fetched->localPath)) {
            @unlink($fetched->localPath);
        }
    }

    /** The download directory, made if missing, and resolved to its real path. */
    private function directory(): string
    {
        if (! is_dir($this->downloadDir) && ! @mkdir($this->downloadDir, 0700, true) && ! is_dir($this->downloadDir)) {
            throw new RuntimeException("Cannot create the download directory {$this->downloadDir}.");
        }

        $real = realpath($this->downloadDir);

        if ($real === false || ! is_writable($real)) {
            throw new RuntimeException("The download directory {$this->downloadDir} is not writable.");
        }

        return $real;
    }

    /**
     * Delete the downloads that are abandoned. This machine's: when the process named in the file no longer
     * exists (where the platform cannot ask — no POSIX functions — they are left to the age rule below). Any
     * other — another machine's, one naming this very process, or one whose name this does not read — only
     * once unwritten for longer than
     * `$orphanAfterSeconds`, far longer than an import takes. A file being read right now is never removed.
     */
    private function removeOrphans(string $dir): void
    {
        $host = self::host();
        $pattern = '/^' . preg_quote(self::TEMP_PREFIX, '/') . '(\w+)\.(\d+)-/';
        $cutoff = time() - $this->orphanAfterSeconds;

        foreach (glob($dir . DIRECTORY_SEPARATOR . self::TEMP_PREFIX . '*') ?: [] as $path) {
            $ours = preg_match($pattern, basename($path), $match) === 1 && $match[1] === $host;

            // A name carrying this process's own id may be a killed worker's whose id was handed on to this one
            // (a container numbers its processes afresh), so it goes by age like any file whose owner is unknown.
            if ($ours && (int) $match[2] !== getmypid() && function_exists('posix_getpgid')) {
                $gone = posix_getpgid((int) $match[2]) === false;
            } else {
                $modified = @filemtime($path);
                $gone = $modified !== false && $modified < $cutoff;
            }

            if ($gone) {
                @unlink($path);
            }
        }
    }
}
