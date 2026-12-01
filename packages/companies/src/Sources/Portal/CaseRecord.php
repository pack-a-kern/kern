<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\Portal;

/**
 * One court case as the record keeps it (ADR 0032) — the non-personal facts only: the case number, its
 * court and subject, its stage, the count of parties and the company's own role in it. The names of the
 * parties, which are natural persons, are read to find the company's role and then dropped; they are
 * never carried here.
 */
final readonly class CaseRecord
{
    public function __construct(
        public string $caseNumber,
        public ?string $institution,
        public ?string $object,
        public ?string $stage,
        public ?string $category,
        public ?string $caseDate,
        public ?string $modifiedAt,
        public int $partyCount,
        public ?string $companyRole,
    ) {
    }
}
