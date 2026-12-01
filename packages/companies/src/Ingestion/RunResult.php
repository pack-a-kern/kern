<?php

declare(strict_types=1);

namespace Kern\Companies\Ingestion;

use Kern\Companies\Enums\RunStatus;

/**
 * What a unit of ingestion work hands back to the {@see IngestionLedger} to be written into the run row: the
 * outcome, how many rows it wrote, how big the file was, which published resource it read and where that
 * file was kept as evidence. Built through the named constructors so an outcome is always internally
 * consistent — a success carries its evidence key, a skip carries its reason.
 */
final readonly class RunResult
{
    private function __construct(
        public RunStatus $status,
        public int $rowsWritten,
        public ?int $bytes,
        public ?string $resourceId,
        public ?string $resourceModifiedAt,
        public ?string $evidenceKey,
        public ?string $message,
    ) {
    }

    public static function wrote(int $rows, ?int $bytes, ?string $resourceId, ?string $resourceModifiedAt, string $evidenceKey): self
    {
        return new self(RunStatus::Success, $rows, $bytes, $resourceId, $resourceModifiedAt, $evidenceKey, null);
    }

    public static function skippedUnchanged(?string $resourceId, ?string $resourceModifiedAt): self
    {
        return new self(
            RunStatus::SkippedUnchanged,
            0,
            null,
            $resourceId,
            $resourceModifiedAt,
            null,
            'The published file is unchanged since the last successful run.',
        );
    }
}
