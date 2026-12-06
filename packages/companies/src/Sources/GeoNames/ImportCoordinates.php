<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\GeoNames;

use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;
use Kern\Companies\Config\DataGovConfig;
use Kern\Companies\Config\GeoNamesConfig;
use Kern\Companies\Enums\SourceName;
use Kern\Companies\Enums\TerritorialKind;
use Kern\Companies\Ingestion\IngestionLedger;
use Kern\Companies\Ingestion\RunResult;
use Kern\Companies\Ingestion\SnapshotRefused;
use Kern\Companies\Ingestion\StagingTable;
use Kern\Companies\Models\SourceRun;
use Kern\Companies\Models\TerritorialUnit;
use Kern\Companies\Sources\DataGov\BulkFetch;
use Kern\Companies\Sources\DataGov\ResourceRef;
use Kern\Companies\Support\Value;
use RuntimeException;
use ZipArchive;

/**
 * Give SIRUTA's places their coordinates from GeoNames' country file (ADR 0032) — read in the same run as
 * SIRUTA, once SIRUTA's places are loaded.
 *
 * GeoNames files every Romanian populated place under the SIRUTA code of the commune or town it belongs to
 * (its `admin2` code), and gives each commune, town, municipality and sector a feature of its own under that
 * same code. So nothing is matched across the country by name:
 *
 *  - a place GeoNames holds as a unit under its own SIRUTA code — every commune, town and municipality, and
 *    Bucharest itself, which SIRUTA files as a locality of its county — takes that unit's coordinates;
 *  - any other village or component locality is matched by name among the populated places of its own
 *    commune or town (SIRUTA's parent), accents and case aside — where two share a name, the administrative
 *    seat wins, then the larger population;
 *  - a Bucharest sector is the place "Sector N" of the city, N its number;
 *  - a county takes its GeoNames first-level unit, found through the communes and towns under it.
 *
 * A place with no match keeps no coordinates (never the nearest guess), and the run says how many. Coordinates
 * a place no longer matches are cleared, so the record holds exactly what this file supports — unless the file
 * places fewer than `minLocatedPercent` of them, which is a broken download, refused with nothing changed.
 */
final readonly class ImportCoordinates
{
    public function __construct(
        private BulkFetch $fetch,
        private IngestionLedger $ledger,
        private GeoNamesConfig $config,
        private DataGovConfig $dataGov,
        private DatabaseManager $db,
    ) {
    }

    public function import(): SourceRun
    {
        return $this->ledger->capture(SourceName::GeoNames, function (): RunResult {
            $fileName = basename((string) parse_url($this->config->countryFileUrl, PHP_URL_PATH));
            $country = pathinfo($fileName, PATHINFO_FILENAME);

            if ($country === '' || strtolower(pathinfo($fileName, PATHINFO_EXTENSION)) !== 'zip') {
                throw new RuntimeException("COMPANIES_GEONAMES_COUNTRY_FILE_URL must name a GeoNames country .zip file; it names '{$fileName}'.");
            }

            $ref = new ResourceRef('geonames', 'GeoNames', $country, $this->config->countryFileUrl, 'zip', null, null, $fileName, $fileName);
            $fetched = $this->fetch->fetch($ref, 'geonames');

            try {
                $bytes = (int) filesize($fetched->localPath);
                $places = GeoNamesPlaces::fromCountryFile($this->open($fetched->localPath, "{$country}.txt"));
            } finally {
                $this->fetch->cleanup($fetched);
            }

            [$located, $total] = $this->apply($places);

            return RunResult::located($located, $total, $bytes, $ref, $fetched->evidenceKey);
        });
    }

    /**
     * @return resource the country file's text, streamed out of the archive
     */
    private function open(string $archive, string $member)
    {
        $zip = new ZipArchive();

        if ($zip->open($archive, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('The GeoNames download is not a readable zip archive.');
        }

        $stream = $zip->getStream($member);

        if ($stream === false) {
            throw new RuntimeException("The GeoNames archive holds no {$member}.");
        }

        return $stream;
    }

    /**
     * Match every SIRUTA place and write the coordinates found — one statement for the matches, one to clear
     * what no longer matches, each a join against a staging table — never a statement per place.
     *
     * @return array{0: int, 1: int}  places located, places in all
     */
    private function apply(GeoNamesPlaces $places): array
    {
        $units = TerritorialUnit::query()->get(['siruta_code', 'name', 'kind', 'parent_code']);
        $countyUnits = $units->groupBy('parent_code');
        $located = [];

        foreach ($units as $unit) {
            $point = match ($unit->kind) {
                TerritorialKind::County => $places->county(
                    array_values($countyUnits->get($unit->siruta_code, collect())->pluck('siruta_code')->map(Value::text(...))->all()),
                ),
                TerritorialKind::Sector => preg_match('/(\d+)\s*$/', $unit->name, $m) === 1
                    ? $places->place((string) $unit->parent_code, "sector {$m[1]}")
                    : null,
                default => $places->unit((string) $unit->siruta_code)
                    ?? $places->place((string) $unit->parent_code, self::key($unit->name)),
            };

            if ($point !== null) {
                $located[] = ['siruta_code' => $unit->siruta_code, 'latitude' => $point[0], 'longitude' => $point[1]];
            }
        }

        // A file that places too few of them is broken or truncated, not the country moving: applying it would
        // clear every coordinate it failed to match. Refused before anything is written.
        if ($units->count() > 0 && count($located) * 100 < $this->config->minLocatedPercent * $units->count()) {
            throw new SnapshotRefused(sprintf(
                'GeoNames located %d of %d places, under the %d%% expected; the coordinates were left as they are.',
                count($located),
                $units->count(),
                $this->config->minLocatedPercent,
            ));
        }

        $connection = $this->db->connection();
        $grammar = $connection->getQueryGrammar();
        $table = $grammar->wrapTable((new TerritorialUnit())->getTable());

        $chunk = $this->dataGov->writeChunk;

        $connection->transaction(static function () use ($connection, $table, $located, $chunk): void {
            // Made inside the transaction: a failure's rollback takes the staging table with it.
            $staging = StagingTable::create($connection, (new TerritorialUnit())->getTable(), ['siruta_code', 'latitude', 'longitude']);

            foreach (array_chunk($located, $chunk) as $batch) {
                $staging->copy($batch);
            }

            $staging->analyze();
            $stage = $staging->sql();

            // `update … from` joins once (Postgres; SQLite since 3.33) — a correlated subquery per place
            // would scan the staging table once for every one of them.
            $connection->statement(
                "update {$table} set latitude = null, longitude = null "
                . "where latitude is not null and not exists (select 1 from {$stage} where {$stage}.siruta_code = {$table}.siruta_code)",
            );
            $connection->statement(
                "update {$table} set latitude = {$stage}.latitude, longitude = {$stage}.longitude "
                . "from {$stage} where {$stage}.siruta_code = {$table}.siruta_code",
            );

            $staging->drop();
        });

        return [count($located), $units->count()];
    }

    /** A name as both files can be compared by: no accents, lower case, words separated by one space. */
    public static function key(string $name): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', strtolower(Str::ascii($name))));
    }
}
