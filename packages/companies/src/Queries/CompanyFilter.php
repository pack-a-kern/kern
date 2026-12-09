<?php

declare(strict_types=1);

namespace Kern\Companies\Queries;

/**
 * What a company search narrows to: a name or CUI (`term`), a CAEN activity (in a revision, or any), a place —
 * a county, a locality in it. Every part optional, but a search names at least one.
 */
final readonly class CompanyFilter
{
    public function __construct(
        public ?string $term = null,
        public ?string $caen = null,
        public ?string $caenRevision = null,
        public ?int $county = null,
        public ?int $locality = null,
    ) {
    }

    /** Whether it names anything: with nothing, the search would read every company in the register. */
    public function narrows(): bool
    {
        return $this->term !== null || $this->caen !== null || $this->county !== null || $this->locality !== null;
    }
}
