<?php

declare(strict_types=1);

namespace Kern\Companies\Contracts;

/**
 * Where a source's raw answer is kept as evidence (ADR 0032): the bytes as the source sent them, so what
 * was parsed can always be shown and re-parsed. The binding decides the medium — a local folder
 * standalone, the installation's object storage (its S3) embedded — by naming a disk; this package never
 * names one in code.
 *
 * Keys are relative and forward-slashed; an implementation applies its own prefix.
 */
interface ObjectStore
{
    /**
     * Write a local file under the key by streaming it, so a large evidence file (a bulk open-data dump can
     * be hundreds of megabytes) is never held whole in memory. Returns the key stored.
     */
    public function putFile(string $key, string $localPath): string;

    /**
     * The bytes under the key as a stream to read from, or null where nothing is stored there — read in
     * pieces, so serving a large evidence file back never holds it whole in memory. The caller closes it.
     *
     * @return resource|null
     */
    public function readStream(string $key);

    /**
     * Keep only the newest `$keep` copies of one file: every key `{$folder}/{anything}/{$fileName}`, newest first by
     * when it was written; the rest are deleted. `$current` — the copy just stored — is never deleted, nor any copy
     * written after it, so two imports of one file at once cannot take each other's copy. Returns the keys deleted.
     *
     * @return list<string>
     */
    public function keepNewest(string $folder, string $fileName, int $keep, string $current): array;

    /**
     * Delete everything this store holds — every key under its prefix, and nothing outside it. Returns how many
     * objects were deleted. Only the module's purge calls it.
     */
    public function deleteAll(): int;
}
