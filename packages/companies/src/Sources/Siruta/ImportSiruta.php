<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\Siruta;

use Illuminate\Support\Carbon;
use Kern\Companies\Config\BulkSourceConfig;
use Kern\Companies\Config\DataGovConfig;
use Kern\Companies\Enums\SourceName;
use Kern\Companies\Enums\TerritorialKind;
use Kern\Companies\Ingestion\IngestionLedger;
use Kern\Companies\Ingestion\RunResult;
use Kern\Companies\Models\SourceRun;
use Kern\Companies\Models\TerritorialUnit;
use Kern\Companies\Reference\TabularReader;
use Kern\Companies\Sources\DataGov\BulkFetch;
use Kern\Companies\Sources\DataGov\CkanClient;
use Kern\Companies\Sources\DataGov\FetchedResource;
use Kern\Companies\Sources\DataGov\Freshness;
use RuntimeException;

/**
 * Load the SIRUTA territorial nomenclature from its official data.gov.ro file (ADR 0032): one row per place,
 * `SIRUTA;DENLOC;CODP;JUD;SIRSUP;TIP;NIV;…`. The file is coded — `TIP` is the kind of place, `JUD` the
 * county, `SIRSUP` the parent — so this reads those codes into the record's own shape, reducing `TIP` to the
 * kind a company's address needs and naming each place's county from the county rows.
 *
 * The file carries no coordinates or county plate; those are a later GeoNames enrichment, so this import
 * does not touch `latitude`, `longitude`, `region` or `county_plate` on a re-run — it refreshes only what
 * SIRUTA itself provides.
 */
final readonly class ImportSiruta
{
    private const COUNTY_TIP = 40;

    private const UPDATE_COLUMNS = ['name', 'kind', 'parent_code', 'county_code', 'county_name', 'updated_at'];

    public function __construct(
        private CkanClient $ckan,
        private BulkFetch $fetch,
        private IngestionLedger $ledger,
        private DataGovConfig $dataGov,
        private BulkSourceConfig $siruta,
    ) {
    }

    public function import(): SourceRun
    {
        return $this->ledger->capture(SourceName::Siruta, function (): RunResult {
            $found = $this->ckan->locate($this->siruta->datasetQuery, 'siruta', $this->siruta->formatPreference)
                ?? throw new RuntimeException("No SIRUTA file found for '{$this->siruta->datasetQuery}'.");

            [, $ref] = $found;
            $last = $this->ledger->lastSuccessForResource(SourceName::Siruta, $ref->resourceId);

            if (Freshness::unchanged($ref, $last)) {
                return RunResult::skippedUnchanged($ref->resourceId, $ref->lastModified);
            }

            $fetched = $this->fetch->fetch($ref, 'siruta');

            try {
                $written = $this->load($fetched);
            } finally {
                $this->fetch->cleanup($fetched);
            }

            return RunResult::wrote($written, $ref->sizeBytes, $ref->resourceId, $ref->lastModified, $fetched->evidenceKey);
        });
    }

    private function load(FetchedResource $fetched): int
    {
        $counties = $this->countyNames($fetched);
        $now = Carbon::now()->toDateTimeString();
        $buffer = [];
        $written = 0;

        foreach ($this->rows($fetched) as $row) {
            $code = (int) trim($row['siruta'] ?? '');

            if ($code <= 0) {
                continue;
            }

            $county = trim($row['jud'] ?? '');

            $buffer[] = [
                'siruta_code' => $code,
                'name' => mb_substr(trim($row['denloc'] ?? ''), 0, 120),
                'kind' => self::kind((int) trim($row['tip'] ?? '0'))->value,
                'parent_code' => self::intOrNull($row['sirsup'] ?? ''),
                'county_code' => self::intOrNull($county),
                'county_name' => $counties[$county] ?? null,
                'created_at' => $now,
                'updated_at' => $now,
            ];

            if (count($buffer) >= $this->dataGov->writeChunk) {
                $written += $this->flush($buffer);
                $buffer = [];
            }
        }

        return $written + $this->flush($buffer);
    }

    /**
     * @return array<string, string>  county code (JUD) → county name, from the county-level rows
     */
    private function countyNames(FetchedResource $fetched): array
    {
        $names = [];

        foreach ($this->rows($fetched) as $row) {
            if ((int) trim($row['tip'] ?? '0') === self::COUNTY_TIP) {
                $county = trim($row['jud'] ?? '');

                if ($county !== '') {
                    $names[$county] = mb_substr(trim($row['denloc'] ?? ''), 0, 64);
                }
            }
        }

        return $names;
    }

    /**
     * @return iterable<int, array<string, string>>
     */
    private function rows(FetchedResource $fetched): iterable
    {
        return TabularReader::rows($fetched->localPath, $fetched->ref->format, $this->siruta->delimiter);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function flush(array $rows): int
    {
        if ($rows === []) {
            return 0;
        }

        TerritorialUnit::query()->upsert($rows, ['siruta_code'], self::UPDATE_COLUMNS);

        return count($rows);
    }

    /**
     * Reduce a SIRUTA `TIP` code to the kind a company's address needs. The well-known codes are mapped
     * exactly; a sub-locality code the list does not name falls to Village, the common leaf — never a guess
     * at county or municipality, which the exact codes already cover.
     */
    private static function kind(int $tip): TerritorialKind
    {
        return match ($tip) {
            40 => TerritorialKind::County,
            22 => TerritorialKind::Sector,
            1, 2 => TerritorialKind::Municipality,
            3 => TerritorialKind::Town,
            4 => TerritorialKind::Commune,
            default => TerritorialKind::Village,
        };
    }

    private static function intOrNull(string $value): ?int
    {
        $value = trim($value);

        return $value === '' || (int) $value === 0 ? null : (int) $value;
    }
}
