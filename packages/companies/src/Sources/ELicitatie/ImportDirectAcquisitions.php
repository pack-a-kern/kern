<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\ELicitatie;

use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Kern\Companies\Config\ELicitatieConfig;
use Kern\Companies\Contracts\ObjectStore;
use Kern\Companies\Enums\ProcurementKind;
use Kern\Companies\Enums\SourceName;
use Kern\Companies\Models\CompanyProcurement;
use RuntimeException;

/**
 * Read a day's direct acquisitions from e-licitatie into the record (ADR 0032): each page kept as evidence
 * in the object store, parsed, and written in one bulk upsert keyed by (kind, external_id) so re-reading a
 * day updates rather than duplicates. When the day is in, the procurement roll-up is recomputed for the
 * companies it touched, from the full table, in one grouped query per chunk — never a query per company.
 */
final readonly class ImportDirectAcquisitions
{
    /** The columns a re-read may change; the identity, the source and the created time are not among them. */
    private const UPDATE_COLUMNS = [
        'public_code', 'object_name', 'cpv_code', 'cpv_label', 'supplier_cui', 'supplier_name',
        'authority_cui', 'authority_name', 'state_label', 'estimated_value_bani', 'closing_value_bani',
        'published_at', 'finalized_at', 'raw_object_key', 'updated_at',
    ];

    public function __construct(
        private ELicitatieClient $client,
        private ObjectStore $store,
        private ELicitatieConfig $config,
        private ProcurementStatsRefresher $stats,
    ) {
    }

    /** Import the direct acquisitions finalised on `$day` (`YYYY-MM-DD`). Returns how many records were written. */
    public function importDay(string $day, bool $historic = false): int
    {
        $written = 0;
        $pageIndex = 0;
        $affected = [];

        do {
            $response = $this->client->directAcquisitions($day, $pageIndex, $historic);

            if (! $response->successful()) {
                throw new RuntimeException("e-licitatie answered {$response->status} for direct acquisitions on {$day} (page {$pageIndex}).");
            }

            $key = $this->store->put("elicitatie/direct/{$day}/page-{$pageIndex}.json", $response->body);

            $data = $response->json();
            $items = is_array($data['items'] ?? null) ? $data['items'] : [];
            $total = is_numeric($data['total'] ?? null) ? (int) $data['total'] : 0;

            $rows = [];
            foreach ($items as $item) {
                if (! is_array($item)) {
                    continue;
                }

                $record = DirectAcquisition::fromArray($item);
                if ($record === null) {
                    continue;
                }

                $rows[] = $this->row($record, $key);

                if ($record->supplierCui !== null) {
                    $affected[$record->supplierCui] = true;
                }
            }

            foreach (array_chunk($rows, $this->config->writeChunk) as $chunk) {
                CompanyProcurement::query()->upsert($chunk, ['kind', 'external_id'], self::UPDATE_COLUMNS);
                $written += count($chunk);
            }

            $pageIndex++;
        } while ($items !== [] && ($pageIndex * $this->config->pageSize) < $total);

        $this->stats->refresh(array_keys($affected), $this->config->writeChunk);

        return $written;
    }

    /**
     * @return array<string, mixed>
     */
    private function row(DirectAcquisition $record, string $evidenceKey): array
    {
        $now = Carbon::now()->toDateTimeString();

        return [
            'id' => (string) Str::orderedUuid(),
            'kind' => ProcurementKind::DirectAcquisition->value,
            'external_id' => $record->externalId,
            'public_code' => $record->publicCode,
            'object_name' => $record->objectName,
            'cpv_code' => $record->cpvCode,
            'cpv_label' => $record->cpvLabel,
            'supplier_cui' => $record->supplierCui,
            'supplier_name' => $record->supplierName,
            'authority_cui' => $record->authorityCui,
            'authority_name' => $record->authorityName,
            'state_label' => $record->stateLabel,
            'estimated_value_bani' => $record->estimatedValueBani,
            'closing_value_bani' => $record->closingValueBani,
            'published_at' => $this->instant($record->publishedAt),
            'finalized_at' => $this->instant($record->finalizedAt),
            'source' => SourceName::ELicitatie->value,
            'raw_object_key' => $evidenceKey,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    private function instant(?string $iso): ?string
    {
        return $iso === null ? null : Carbon::parse($iso)->utc()->toDateTimeString();
    }
}
