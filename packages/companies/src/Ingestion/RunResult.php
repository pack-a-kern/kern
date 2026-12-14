<?php

declare(strict_types=1);

namespace Kern\Companies\Ingestion;

use Kern\Companies\Enums\RunStatus;
use Kern\Companies\Sources\DataGov\ResourceRef;

/**
 * What a unit of ingestion work hands back to the {@see IngestionLedger} to be written into the run row: the
 * outcome, how many rows it wrote, which published file it read — its id, name, address, size and date —
 * and where that file was kept as evidence. Built through the named constructors so an outcome is always
 * internally consistent — a success carries its evidence key, a skip carries its reason.
 */
final readonly class RunResult
{
    private function __construct(
        public RunStatus $status,
        public int $rowsWritten,
        public ?int $bytes,
        public ?ResourceRef $resource,
        public ?string $evidenceKey,
        public ?string $message,
    ) {
    }

    public static function wrote(int $rows, ResourceRef $file, string $evidenceKey, ?string $message = null): self
    {
        return new self(RunStatus::Success, $rows, $file->sizeBytes, $file, $evidenceKey, $message);
    }

    /**
     * A snapshot applied by {@see SnapshotSync}: what changed is what was written, and the message says how
     * that compares with the file — "19 817 228 in the file: 1 204 added, 310 removed".
     */
    public static function synced(SnapshotChanges $changes, ResourceRef $file, string $evidenceKey): self
    {
        return new self(
            RunStatus::Success,
            $changes->added + $changes->removed,
            $file->sizeBytes,
            $file,
            $evidenceKey,
            sprintf('%d rows in the file: %d added, %d removed.', $changes->inFile, $changes->added, $changes->removed),
        );
    }

    /**
     * A register merged into the companies ({@see \Kern\Companies\Sources\Onrc\CompanyMerge}): what was written
     * is what changed — new companies, changed ones, ones gone from the file or back in it.
     */
    public static function merged(CompanyChanges $changes, ResourceRef $file, string $evidenceKey): self
    {
        return new self(
            RunStatus::Success,
            $changes->added + $changes->changed + $changes->missing + $changes->returned,
            $file->sizeBytes,
            $file,
            $evidenceKey,
            sprintf(
                '%d companies in the file: %d added, %d changed, %d no longer listed, %d listed again.',
                $changes->inFile,
                $changes->added,
                $changes->changed,
                $changes->missing,
                $changes->returned,
            ),
        );
    }

    /**
     * A round of records checked against a live service (ANAF, e-licitatie), one by one rather than from a file:
     * what was written is every record checked, and the message says how the answers split.
     */
    public static function checked(int $due, int $found, int $notFound, string $service = 'ANAF'): self
    {
        return new self(
            RunStatus::Success,
            $found + $notFound,
            null,
            null,
            null,
            sprintf('%d due: %d found, %d not known to %s.', $due, $found, $notFound, $service),
        );
    }

    /**
     * Places given coordinates from a file (GeoNames): what was written is every place located, and the message
     * says how many of them all, so the ones left without a match are counted, not hidden. The size is the
     * file's as downloaded, the source announcing none.
     */
    public static function located(int $located, int $places, int $bytes, ResourceRef $file, string $evidenceKey): self
    {
        return new self(
            RunStatus::Success,
            $located,
            $bytes,
            $file,
            $evidenceKey,
            sprintf('%d of %d places located; %d have no match.', $located, $places, $places - $located),
        );
    }

    public static function skippedUnchanged(ResourceRef $file): self
    {
        return new self(
            RunStatus::SkippedUnchanged,
            0,
            null,
            $file,
            null,
            'The published file is unchanged since the last successful run.',
        );
    }
}
