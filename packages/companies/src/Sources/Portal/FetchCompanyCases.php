<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\Portal;

use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Kern\Companies\Config\PortalConfig;
use Kern\Companies\Enums\SourceName;
use Kern\Companies\Models\CompanyCase;
use Kern\Companies\Support\CompanyName;
use RuntimeException;

/**
 * A company's court cases, pulled on demand from the portal (ADR 0032) — what a company page calls when
 * someone opens its cases. Searched by the company's normalised name (the portal carries no CUI), kept as
 * non-personal facts only, and written in one upsert keyed by (cui, case_number) so a re-fetch updates
 * rather than duplicates. Capped at the configured most-cases.
 *
 * The portal's answer itself is not kept: it names every party to every case, private persons among them,
 * and the record holds no one. What is kept is what was read from it; the lookup can be repeated at any time.
 */
final readonly class FetchCompanyCases
{
    private const UPDATE_COLUMNS = [
        'institution', 'object', 'stage', 'category', 'case_date', 'modified_at',
        'party_count', 'company_role', 'updated_at',
    ];

    public function __construct(
        private PortalClient $client,
        private PortalConfig $config,
    ) {
    }

    /** Fetch and store the cases where `$name` is a party; returns how many were kept. */
    public function fetch(string $cui, string $name): int
    {
        $normalized = CompanyName::normalize($name);

        if ($normalized === '') {
            return 0;
        }

        $response = $this->client->searchByParty($normalized);

        if (! $response->successful()) {
            throw new RuntimeException("The courts' portal answered {$response->status} for {$normalized}.");
        }

        $cases = array_slice(CourtCaseParser::parse($response->body, $normalized), 0, $this->config->maxCases);

        $now = Carbon::now()->toDateTimeString();
        $rows = [];
        foreach ($cases as $case) {
            // One row per case number; a repeated number keeps the latest, so the one upsert never
            // carries a duplicate key.
            $rows[$case->caseNumber] = [
                'id' => (string) Str::orderedUuid(),
                'cui' => $cui,
                'case_number' => $case->caseNumber,
                'institution' => $case->institution,
                'object' => $case->object,
                'stage' => $case->stage,
                'category' => $case->category,
                'case_date' => $this->instant($case->caseDate),
                'modified_at' => $this->instant($case->modifiedAt),
                'party_count' => $case->partyCount,
                'company_role' => $case->companyRole,
                'source' => SourceName::Portal->value,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if ($rows !== []) {
            CompanyCase::query()->upsert(array_values($rows), ['cui', 'case_number'], self::UPDATE_COLUMNS);
        }

        return count($rows);
    }

    private function instant(?string $iso): ?string
    {
        return $iso === null ? null : Carbon::parse($iso)->utc()->toDateTimeString();
    }
}
