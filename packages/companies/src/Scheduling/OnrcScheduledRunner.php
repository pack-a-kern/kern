<?php

declare(strict_types=1);

namespace Kern\Companies\Scheduling;

use Kern\Companies\Enums\SourceName;
use Kern\Companies\Sources\Onrc\ImportAuthorizedCaen;
use Kern\Companies\Sources\Onrc\ImportCompanies;
use Kern\Companies\Sources\Onrc\ImportCompanyStatus;

/**
 * The scheduled slice of ONRC: refresh the states, the company base record, then the authorised activities. Run daily; each step
 * checks the published file and does nothing when it has not changed, so the ~650 MB firms file is
 * downloaded only when ONRC actually re-issues it.
 */
final readonly class OnrcScheduledRunner implements ScheduledRunner
{
    public function __construct(
        private ImportCompanies $firme,
        private ImportCompanyStatus $status,
        private ImportAuthorizedCaen $caen,
    ) {
    }

    public function source(): SourceName
    {
        return SourceName::Onrc;
    }

    public function runIncremental(): int
    {
        // States first: a company the firm register adds then takes its standing as it is inserted.
        // The authorised activities last, onto the firms just read.
        return $this->status->import()->rows_written + $this->firme->import()->rows_written + $this->caen->import()->rows_written;
    }
}
