<?php

declare(strict_types=1);

namespace Kern\Companies\Reference;

use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Kern\Companies\Config\DataGovConfig;
use Kern\Companies\Ingestion\BulkUpsert;
use Kern\Companies\Models\Company;
use Kern\Companies\Models\CompanyFormerRegistration;
use Kern\Companies\Models\Payer;
use Kern\Companies\Models\PlaceName;
use Kern\Companies\Models\SeapParty;
use Kern\Companies\Support\Value;

/**
 * Keep `ext_place_names` — every (county, locality) spelling the registers write, once, with its SIRUTA codes —
 * and point the rows that have a place at it. An import hands its batch over before writing it
 * ({@see pointAtPlaces()}): each row's place becomes the id of its spelling, a spelling not yet held added,
 * matched, first. The SIRUTA import matches them all again and drops the ones nothing points at any more
 * ({@see rematchAll()}). Either way the SEAP parties are then placed again ({@see placeParties()}).
 */
final readonly class PlaceNames
{
    /** The columns a re-matched spelling takes anew. */
    private const UPDATES = ['county_siruta_code', 'locality_siruta_code', 'updated_at'];

    /** What points at a spelling: a spelling none of these does is no longer kept. */
    private const POINTING = [Company::class, CompanyFormerRegistration::class, Payer::class, SeapParty::class];

    public function __construct(private BulkUpsert $writer, private DataGovConfig $dataGov)
    {
    }

    /**
     * The rows with their `county_name` and `locality_name` turned into `place_name_id`, in the place the county
     * was — a staged row keeps its columns' order. A spelling not yet held is added, matched; a row missing either
     * name points at none. Two reads and at most one write a batch, however many rows.
     *
     * @template TValue
     *
     * @param  list<array<string, TValue>>  $rows
     * @return list<array<string, TValue|int|null>>
     */
    public function pointAtPlaces(array $rows): array
    {
        $spellings = [];

        foreach ($rows as $row) {
            $spelling = self::spelling($row);

            if ($spelling !== null) {
                $spellings[self::key(...$spelling)] = $spelling;
            }
        }

        $ids = $this->held($spellings);
        $new = array_diff_key($spellings, $ids);

        if ($new !== []) {
            $this->write($new);
            $ids += $this->held($new);
        }

        return array_map(static function (array $row) use ($ids): array {
            $placed = [];

            foreach ($row as $column => $value) {
                if ($column === 'county_name') {
                    $spelling = self::spelling($row);
                    $placed['place_name_id'] = $spelling === null ? null : $ids[self::key(...$spelling)] ?? null;
                } elseif ($column !== 'locality_name') {
                    $placed[$column] = $value;
                }
            }

            return $placed;
        }, $rows);
    }

    /** Drop the spellings nothing points at, then match every other again; returns how many were matched. */
    public function rematchAll(): int
    {
        $places = (new PlaceName())->getTable();
        $unused = PlaceName::query();

        foreach (self::POINTING as $model) {
            $table = (new $model())->getTable();
            $unused->whereNotExists(static fn (QueryBuilder $points): QueryBuilder => $points->selectRaw('1')->from($table)
                ->whereColumn("{$table}.place_name_id", "{$places}.id"));
        }

        $unused->delete();
        $spellings = [];

        foreach (PlaceName::query()->toBase()->get(['county_name', 'locality_name']) as $row) {
            $spellings[self::key($row->county_name, $row->locality_name)] = [$row->county_name, $row->locality_name];
        }

        $matched = $this->write($spellings);
        $this->placeParties();

        return $matched;
    }

    /**
     * Point every SEAP party with a CUI at its place: as the Ministry's register spells it (every authority is
     * there), else as the ONRC's does. One read of the ~110 000 parties; only the ones whose place changed are
     * written, in bulk (an upsert on the id), never one statement per party. Returns how many changed.
     */
    public function placeParties(): int
    {
        $parties = (new SeapParty())->getTable();
        $payers = (new Payer())->getTable();
        $companies = (new Company())->getTable();
        $moved = [];
        $changed = 0;

        $rows = DB::table("{$parties} as s")
            ->leftJoin("{$payers} as p", 'p.cui', '=', 's.cui')
            ->leftJoin("{$companies} as c", 'c.cui', '=', 's.cui')
            ->whereNotNull('s.cui')
            ->select(['s.id', 's.party_key', 's.name', 's.place_name_id', 'p.place_name_id as payer_place', 'c.place_name_id as company_place'])
            ->lazyById($this->dataGov->writeChunk, 's.id', 'id');

        foreach ($rows as $row) {
            $place = $row->payer_place ?? $row->company_place;

            if ($place !== $row->place_name_id) {
                $moved[] = ['id' => $row->id, 'party_key' => $row->party_key, 'name' => $row->name, 'place_name_id' => $place];
            }

            if (count($moved) >= $this->dataGov->writeChunk) {
                $changed += $this->writer->write($parties, $moved, ['id'], ['place_name_id']);
                $moved = [];
            }
        }

        return $changed + ($moved === [] ? 0 : $this->writer->write($parties, $moved, ['id'], ['place_name_id']));
    }

    /**
     * The ids of the spellings held among these — read by locality, a chunk at a time, under the drivers' ceiling
     * on bound parameters.
     *
     * @param  array<string, array{0: string, 1: string}>  $spellings
     * @return array<string, int>
     */
    private function held(array $spellings): array
    {
        $held = [];
        $localities = array_values(array_unique(array_column($spellings, 1)));

        foreach (array_chunk($localities, $this->dataGov->writeChunk) as $chunk) {
            foreach (PlaceName::query()->toBase()->whereIn('locality_name', $chunk)->get(['id', 'county_name', 'locality_name']) as $row) {
                $key = self::key($row->county_name, $row->locality_name);

                if (isset($spellings[$key])) {
                    $held[$key] = (int) $row->id;
                }
            }
        }

        return $held;
    }

    /** @param  array<string, array{0: string, 1: string}>  $spellings */
    private function write(array $spellings): int
    {
        $places = new SirutaPlaces();
        $now = Carbon::now()->toDateTimeString();
        $rows = [];

        foreach ($spellings as [$county, $locality]) {
            [$countyCode, $localityCode] = $places->locate($county, $locality);
            $rows[] = [
                'county_name' => $county,
                'locality_name' => $locality,
                'county_siruta_code' => $countyCode,
                'locality_siruta_code' => $localityCode,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        $written = 0;

        foreach (array_chunk($rows, $this->dataGov->writeChunk) as $batch) {
            $written += $this->writer->write((new PlaceName())->getTable(), $batch, ['county_name', 'locality_name'], self::UPDATES);
        }

        return $written;
    }

    /**
     * A row's county and locality, both written; null when either is missing.
     *
     * @param  array<string, mixed>  $row
     * @return array{0: string, 1: string}|null
     */
    private static function spelling(array $row): ?array
    {
        return isset($row['county_name'], $row['locality_name'])
            ? [Value::text($row['county_name']), Value::text($row['locality_name'])]
            : null;
    }

    private static function key(string $county, string $locality): string
    {
        return "{$county}\0{$locality}";
    }
}
