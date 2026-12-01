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
    /** Write the bytes under the key, replacing what was there, and return the key stored. */
    public function put(string $key, string $contents): string;

    /**
     * Write a local file under the key by streaming it, so a large evidence file (a bulk open-data dump can
     * be hundreds of megabytes) is never held whole in memory. Returns the key stored.
     */
    public function putFile(string $key, string $localPath): string;

    /** The bytes under the key, or null where nothing is stored there. */
    public function get(string $key): ?string;

    public function exists(string $key): bool;
}
