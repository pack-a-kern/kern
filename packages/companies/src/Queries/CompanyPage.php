<?php

declare(strict_types=1);

namespace Kern\Companies\Queries;

use Kern\Companies\Models\Company;

/** A page of a company search, and whether another follows it. */
final readonly class CompanyPage
{
    /** @param  list<Company>  $companies */
    public function __construct(
        public array $companies,
        public bool $hasMore,
    ) {
    }
}
