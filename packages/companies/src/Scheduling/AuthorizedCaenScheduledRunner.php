<?php

declare(strict_types=1);

namespace Kern\Companies\Scheduling;

use Kern\Companies\Enums\SourceName;
use Kern\Companies\Sources\Onrc\ImportAuthorizedCaen;

/**
 * The scheduled slice of the authorised-CAEN set. It is the heaviest source, so it earns its place in the
 * watcher only because it skips itself whenever ONRC has not re-issued the file — the usual case between the
 * register's periodic snapshots.
 */
final readonly class AuthorizedCaenScheduledRunner implements ScheduledRunner
{
    public function __construct(private ImportAuthorizedCaen $import)
    {
    }

    public function source(): SourceName
    {
        return SourceName::CaenAuthorized;
    }

    public function runIncremental(): int
    {
        return $this->import->import()->rows_written;
    }
}
