<?php

declare(strict_types=1);

namespace Kern\Companies\Storage;

use Illuminate\Contracts\Filesystem\Factory;
use Kern\Companies\Contracts\ObjectStore;
use RuntimeException;

/**
 * {@see ObjectStore} over a filesystem disk the framework already knows. Which disk, and the prefix every
 * key sits under, come from configuration — a local folder standalone, the installation's object storage
 * embedded (point the disk at its S3). The package never names a disk in code.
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
        $disk = $this->filesystem->disk($this->disk);
        $path = $this->at($key);

        return $disk->exists($path) ? $disk->readStream($path) : null;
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
        return trim($this->prefix, '/') . '/' . ltrim($key, '/');
    }
}
