<?php

declare(strict_types=1);

namespace Kern\Companies\Config;

/**
 * Where raw source answers are kept as evidence — the disk the framework resolves and the prefix every key
 * sits under — and the local directory a published file is downloaded into before it is read. Values from
 * the environment, validated once by {@see CompaniesConfig}.
 */
final readonly class StorageConfig
{
    public function __construct(
        public string $disk,
        public string $prefix,
        /** Relative to the application's storage directory, unless absolute. */
        public string $downloadDir,
        /** How long another machine's download may sit unwritten before it counts as abandoned. */
        public int $downloadOrphanHours,
        /** How many copies of one published file are kept as evidence; older ones are deleted as a new one lands. */
        public int $keepCopies,
    ) {
    }

    /** The download directory as a path: under the given storage directory when configured relative. */
    public function downloadPath(string $storagePath): string
    {
        return str_starts_with($this->downloadDir, DIRECTORY_SEPARATOR)
            ? $this->downloadDir
            : rtrim($storagePath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $this->downloadDir;
    }
}
