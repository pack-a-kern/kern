<?php

declare(strict_types=1);

namespace Kern\Companies\Storage;

use Illuminate\Contracts\Filesystem\Factory;
use InvalidArgumentException;
use Kern\Companies\Contracts\ObjectStore;
use RuntimeException;

/**
 * {@see ObjectStore} over a filesystem disk the framework already knows. Which disk, and the prefix every
 * key sits under, come from configuration — a local folder standalone, the installation's object storage
 * embedded (point the disk at its S3). The package never names a disk in code.
 *
 * A key is built from what a publisher's catalogue says (a resource id, a file name), so every key is checked
 * before it touches the disk: plain segments only — no `..`, no `.`, no empty one, no backslash or control
 * character. The disk would resolve `a/../../b` to `b` without complaint, inside its root but outside this
 * store's prefix — on a shared object store, someone else's object.
 */
final readonly class DiskObjectStore implements ObjectStore
{
    public function __construct(
        private Factory $filesystem,
        private string $disk,
        private string $prefix,
    ) {
    }

    public function putFile(string $key, string $localPath): string
    {
        $handle = @fopen($localPath, 'rb');

        if ($handle === false) {
            throw new RuntimeException("Cannot open {$localPath} to store as evidence.");
        }

        try {
            // writeStream copies the handle through in fixed-size chunks; the whole file never sits in memory.
            $this->filesystem->disk($this->disk)->writeStream($this->at($key), $handle);
        } finally {
            fclose($handle);
        }

        return $key;
    }

    public function readStream(string $key)
    {
        if (! self::isSafe($key)) {
            return null;
        }

        $disk = $this->filesystem->disk($this->disk);
        $path = $this->at($key);

        return $disk->exists($path) ? $disk->readStream($path) : null;
    }

    public function keepNewest(string $folder, string $fileName, int $keep, string $current): array
    {
        if (str_contains($fileName, '/') || ! self::isSafe($fileName)) {
            throw new InvalidArgumentException('An evidence file name must be one plain path segment.');
        }

        $disk = $this->filesystem->disk($this->disk);
        $currentPath = $this->at($current);
        $since = $disk->exists($currentPath) ? $disk->lastModified($currentPath) : PHP_INT_MAX;
        $copies = [];

        foreach ($disk->directories($this->at($folder)) as $directory) {
            $path = "{$directory}/{$fileName}";
            if ($disk->exists($path)) {
                $copies[$path] = $disk->lastModified($path);
            }
        }

        // Newest first; on the same second, by path, so the order never changes between two calls.
        uksort($copies, static fn (string $a, string $b): int => [$copies[$b], $b] <=> [$copies[$a], $a]);
        $deleted = [];
        $root = trim($this->prefix, '/') . '/';

        foreach (array_slice(array_keys($copies), max(1, $keep)) as $path) {
            // The copy just stored, or one written since by another import of the same file, stays.
            if ($path === $currentPath || $copies[$path] >= $since) {
                continue;
            }

            $disk->delete($path);
            $disk->deleteDirectory(dirname($path));
            $deleted[] = substr($path, strlen($root));
        }

        return $deleted;
    }

    public function deleteAll(): int
    {
        $root = trim($this->prefix, '/');

        // The disk is the installation's own object storage, shared with everything else it keeps: without a
        // prefix, "everything this store holds" would be the whole disk.
        if ($root === '') {
            throw new RuntimeException('The evidence store has no prefix, so deleting its objects would empty the whole disk.');
        }

        $disk = $this->filesystem->disk($this->disk);
        $count = count($disk->allFiles($root));
        $disk->deleteDirectory($root);

        return $count;
    }

    private function at(string $key): string
    {
        if (! self::isSafe($key)) {
            throw new InvalidArgumentException('An evidence key must be plain path segments, with no "." or "..".');
        }

        return trim($this->prefix, '/') . '/' . $key;
    }

    /** Plain path segments: none empty, none `.` or `..`, no backslash or control character anywhere. */
    private static function isSafe(string $key): bool
    {
        if ($key === '' || preg_match('/[\x00-\x1f\x7f\\\\]/', $key) === 1) {
            return false;
        }

        foreach (explode('/', $key) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return false;
            }
        }

        return true;
    }
}
