<?php

declare(strict_types=1);

namespace Kern\Companies\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Kern\Companies\Queries\SourceStatus;

/**
 * How much the record holds — companies, contracts, direct acquisitions, payers… — as a site's front page
 * shows it. The sizes alone: the runs, their messages and evidence keys stay with the operator's status
 * ({@see StatusController}).
 */
final readonly class SummaryController
{
    public function __construct(private SourceStatus $status)
    {
    }

    /** The size of each part of the record: how many companies, contracts, direct acquisitions, payers. */
    public function __invoke(): JsonResponse
    {
        return new JsonResponse($this->status->sizes());
    }
}
