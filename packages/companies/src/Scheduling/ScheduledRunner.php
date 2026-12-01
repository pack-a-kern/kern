<?php

declare(strict_types=1);

namespace Kern\Companies\Scheduling;

use Kern\Companies\Enums\SourceName;

/**
 * A source that advances on a schedule rather than on demand (ADR 0032). The one scheduled task runs each
 * enabled runner; a new bulk source becomes scheduled by implementing this and being tagged, with no change
 * to the task. On-demand sources (ANAF, the portal) are not runners — they are pulled when a page is seen.
 */
interface ScheduledRunner
{
    public function source(): SourceName;

    /** Advance the source by its latest slice; returns how many records were written. */
    public function runIncremental(): int;
}
