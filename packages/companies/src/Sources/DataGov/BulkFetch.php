<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\DataGov;

use Kern\Companies\Contracts\HttpFetcher;
use Kern\Companies\Contracts\ObjectStore;
use RuntimeException;

/**
 * Download a catalogue resource to a temporary file and keep its exact bytes as evidence, both by streaming
 * so a file of any size — the ONRC company dump is hundreds of megabytes — never passes through memory. The
 * caller streams rows from the returned temp file and then calls {@see cleanup()} to remove it; the evidence
 * copy in the object store stays, so what was parsed can always be re-read.
 */
final readonly class BulkFetch
{
    public function __construct(
        private HttpFetcher $fetcher,
        private ObjectStore $store,
    ) {
    }

    public function fetch(ResourceRef $ref, string $evidencePrefix): FetchedResource
    {
        $tmp = tempnam(sys_get_temp_dir(), 'companies-bulk-');

        if ($tmp === false) {
            throw new RuntimeException('Cannot create a temporary file for the download.');
        }

        $response = $this->fetcher->download($ref->url, $tmp);

        if (! $response->successful()) {
            @unlink($tmp);

            throw new RuntimeException("data.gov.ro answered {$response->status} downloading {$ref->url}.");
        }

        $key = $this->store->putFile("datagov/{$evidencePrefix}/{$ref->resourceId}/{$ref->fileName}", $tmp);

        return new FetchedResource($ref, $tmp, $key);
    }

    public function cleanup(FetchedResource $fetched): void
    {
        if (is_file($fetched->localPath)) {
            @unlink($fetched->localPath);
        }
    }
}
