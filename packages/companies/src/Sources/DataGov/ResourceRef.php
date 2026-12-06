<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\DataGov;

/**
 * A pointer to one downloadable file in data.gov.ro's catalogue, as CKAN describes it: which dataset it
 * belongs to, its own id, title and download URL, its format, when it last changed and how big it is. The URL is
 * taken from CKAN as given and never constructed, so a change to the catalogue's URL scheme does not reach
 * into the package. `lastModified` is the signal an import diffs to skip a file it has already taken.
 */
final readonly class ResourceRef
{
    public function __construct(
        public string $datasetId,
        public string $datasetTitle,
        public string $resourceId,
        public string $url,
        public string $format,
        public ?string $lastModified,
        public ?int $sizeBytes,
        public string $fileName,
        /** The publisher's own name for the file ("Achizitii directe TIII 2026") — steadier than its file name. */
        public string $title,
    ) {
    }
}
