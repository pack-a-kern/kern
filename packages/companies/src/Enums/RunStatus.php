<?php

declare(strict_types=1);

namespace Kern\Companies\Enums;

/**
 * How one ingestion run ended, kept in the run ledger so an operator can see — in the admin, or over the
 * status endpoint — what each source last did: it is running now, it succeeded, it failed (the error is
 * kept with it), or it found the published file unchanged since the last success and did nothing.
 */
enum RunStatus: string
{
    case Running = 'running';
    case Success = 'success';
    case Failed = 'failed';
    case SkippedUnchanged = 'skipped_unchanged';
}
