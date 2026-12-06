<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\Siruta;

use Illuminate\Support\Carbon;
use Kern\Companies\Config\BulkSourceConfig;
use Kern\Companies\Config\DataGovConfig;
use Kern\Companies\Enums\SourceName;
use Kern\Companies\Enums\TerritorialKind;
use Kern\Companies\Ingestion\BulkUpsert;
use Kern\Companies\Ingestion\IngestionLedger;
use Kern\Companies\Ingestion\RunResult;
use Kern\Companies\Models\SourceRun;
use Kern\Companies\Models\TerritorialUnit;
use Kern\Companies\Reference\PlaceNames;
use Kern\Companies\Reference\TabularReader;
use Kern\Companies\Sources\DataGov\BulkFetch;
use Kern\Companies\Sources\DataGov\CkanClient;
use Kern\Companies\Sources\DataGov\FetchedResource;
use Kern\Companies\Sources\DataGov\Freshness;
use Kern\Companies\Sources\GeoNames\ImportCoordinates;
use RuntimeException;

/**
 * Load the SIRUTA territorial nomenclature from its official data.gov.ro file (ADR 0032): one row per place,
 * `SIRUTA;DENLOC;CODP;JUD;SIRSUP;TIP;NIV;…`. The file is coded — `TIP` is the kind of place, `JUD` the
 * county, `SIRSUP` the parent — so this reads those codes into the record's own shape, reducing `TIP` to the
 * kind a company's address needs and naming each place's county from the county rows.
 *
 * The file carries no coordinates; those come from GeoNames, read in the same run once SIRUTA has loaded
 * ({@see ImportCoordinates}), so this import never touches `latitude` or `longitude` itself — nor `region` or
 * `county_plate`, which no source fills yet.
 */
final readonly class ImportSiruta
{
    private const COUNTY_TIP = 40;

    private const UPDATE_COLUMNS = ['name', 'kind', 'parent_code', 'county_code', 'county_name', 'updated_at'];

    public function __construct(
        private CkanClient $ckan,
        private BulkFetch $fetch,
        private IngestionLedger $ledger,
        private BulkUpsert $writer,
        private DataGovConfig $dataGov,
        private BulkSourceConfig $siruta,
        private ImportCoordinates $coordinates,
        private PlaceNames $places,
    ) {
    }

    /**
     * Load SIRUTA, then — in the same run — place it with GeoNames, when the places loaded have not been located
     * since: on SIRUTA's first load and after each new edition, never on a run that found SIRUTA unchanged and
     * already located.
     *
     * @return array{siruta: SourceRun, coordinates: ?SourceRun}
     */
    public function import(): array
    {
        $siruta = $this->load();

        return ['siruta' => $siruta, 'coordinates' => $this->locateIfDue()];
    }

    private function locateIfDue(): ?SourceRun
    {
        $loaded = $this->ledger->lastSuccess(SourceName::Siruta);
        $located = $this->ledger->lastSuccess(SourceName::GeoNames);

        if ($loaded === null || ($located !== null && $located->started_at->greaterThanOrEqualTo($loaded->finished_at ?? $loaded->started_at))) {
            return null;
        }

        return $this->coordinates->import();
    }

    private function load(): SourceRun
    {
        return $this->ledger->capture(SourceName::Siruta, function (): RunResult {
            $found = $this->ckan->locate($this->siruta->datasetQuery, 'siruta', $this->siruta->formatPreference, $this->siruta->publishers)
                ?? throw new RuntimeException("No SIRUTA file found for '{$this->siruta->datasetQuery}'.");

            [, $ref] = $found;
            $last = $this->ledger->lastSuccessForResource(SourceName::Siruta, $ref->resourceId);

            if (Freshness::unchanged($ref, $last)) {
                return RunResult::skippedUnchanged($ref);
            }

            $fetched = $this->fetch->fetch($ref, 'datagov/siruta');

            try {
                $written = $this->write($fetched);
            } finally {
                $this->fetch->cleanup($fetched);
            }

            // A place renamed, added or regrouped changes what a spelling resolves to: match them all again.
            $this->places->rematchAll();

            return RunResult::wrote($written, $ref, $fetched->evidenceKey);
        });
    }

    private function write(FetchedResource $fetched): int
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
     * @param  list<array<string, scalar|null>>  $rows
     */
    private function flush(array $rows): int
    {
        if ($rows === []) {
            return 0;
        }

        return $this->writer->write((new TerritorialUnit())->getTable(), $rows, ['siruta_code'], self::UPDATE_COLUMNS);
    }

    /**
     * Reduce a SIRUTA `TIP` code to the kind a company's address needs, by INS's code list:
     *
     *  40 county · 1 county-seat municipality · 4 other municipality · 5 county-seat town · 2 other town ·
     *  3 commune · 6 Bucharest sector · 9/17 the locality that is a municipality's/town's seat (the city
     *  itself) · 10/18 another component locality of a municipality/town · 11/19 a village of a
     *  municipality/town · 22 the village that is a commune's seat · 23 another village of a commune.
     *
     * A code outside the list fails the import by name: the nomenclature gaining a kind is a change to read,
     * not something to file silently under the nearest guess.
     */
    private static function kind(int $tip): TerritorialKind
    {
        return match ($tip) {
            40 => TerritorialKind::County,
            1, 4 => TerritorialKind::Municipality,
            2, 5 => TerritorialKind::Town,
            3 => TerritorialKind::Commune,
            6 => TerritorialKind::Sector,
            9, 10, 17, 18 => TerritorialKind::Locality,
            11, 19, 22, 23 => TerritorialKind::Village,
            default => throw new RuntimeException("SIRUTA TIP {$tip} is not a kind of place this import knows; the nomenclature may have changed."),
        };
    }

    private static function intOrNull(string $value): ?int
    {
        $value = trim($value);

        return $value === '' || (int) $value === 0 ? null : (int) $value;
    }
}
