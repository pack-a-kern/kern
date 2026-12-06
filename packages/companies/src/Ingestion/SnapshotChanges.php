<?php

declare(strict_types=1);

namespace Kern\Companies\Ingestion;

/** What a {@see SnapshotSync} did: the rows the file held, and how many it added to and removed from the table. */
final readonly class SnapshotChanges
{
    public function __construct(
        public int $inFile,
        public int $added,
        public int $removed,
    ) {
    }
}
