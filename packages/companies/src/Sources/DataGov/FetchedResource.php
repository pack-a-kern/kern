<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\DataGov;

/**
 * A resource that has been downloaded: the {@see ResourceRef} it came from, the temporary local file its
 * bytes were streamed to (the caller reads rows from here, then has {@see BulkFetch::cleanup()} remove it),
 * and the key under which the exact bytes were kept as evidence in the object store.
 */
final readonly class FetchedResource
{
    public function __construct(
        public ResourceRef $ref,
        public string $localPath,
        public string $evidenceKey,
    ) {
    }
}
