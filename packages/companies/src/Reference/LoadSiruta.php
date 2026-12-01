<?php

declare(strict_types=1);

namespace Kern\Companies\Reference;

use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Kern\Companies\Config\ReferenceConfig;
use Kern\Companies\Enums\TerritorialKind;
use Kern\Companies\Models\TerritorialUnit;

/**
 * Load the SIRUTA territorial nomenclature from a CSV (ADR 0032). The file is the package's own stable
 * shape — `siruta_code,name,kind` required, `parent_code,county_code,county_name,county_plate,region,
 * latitude,longitude` optional — which an operator produces from the official INS SIRUTA export merged
 * with GeoNames coordinates (the README shows how). Written in chunked upserts keyed by `siruta_code`, so
 * a reload updates in place; never a query per row.
 */
final readonly class LoadSiruta
{
    private const REQUIRED = ['siruta_code', 'name', 'kind'];

    private const UPDATE = [
        'name', 'kind', 'parent_code', 'county_code', 'county_name',
        'county_plate', 'region', 'latitude', 'longitude', 'updated_at',
    ];

    public function __construct(private ReferenceConfig $config)
    {
    }

    public function load(string $path): int
    {
        $now = Carbon::now()->toDateTimeString();
        $buffer = [];
        $written = 0;

        foreach (CsvReader::rows($path, ',') as $row) {
            self::require($row);

            $kind = TerritorialKind::tryFrom($row['kind']);
            if ($kind === null) {
                throw new InvalidArgumentException("Unknown territorial kind: {$row['kind']}.");
            }

            $buffer[] = [
                'siruta_code' => (int) $row['siruta_code'],
                'name' => $row['name'],
                'kind' => $kind->value,
                'parent_code' => self::intOrNull($row['parent_code'] ?? ''),
                'county_code' => self::intOrNull($row['county_code'] ?? ''),
                'county_name' => self::textOrNull($row['county_name'] ?? ''),
                'county_plate' => self::textOrNull($row['county_plate'] ?? ''),
                'region' => self::textOrNull($row['region'] ?? ''),
                'latitude' => self::textOrNull($row['latitude'] ?? ''),
                'longitude' => self::textOrNull($row['longitude'] ?? ''),
                'created_at' => $now,
                'updated_at' => $now,
            ];

            if (count($buffer) >= $this->config->loadChunk) {
                $written += $this->flush($buffer);
                $buffer = [];
            }
        }

        return $written + $this->flush($buffer);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function flush(array $rows): int
    {
        if ($rows === []) {
            return 0;
        }

        TerritorialUnit::query()->upsert($rows, ['siruta_code'], self::UPDATE);

        return count($rows);
    }

    /**
     * @param  array<string, string>  $row
     */
    private static function require(array $row): void
    {
        foreach (self::REQUIRED as $column) {
            if (($row[$column] ?? '') === '') {
                throw new InvalidArgumentException("The SIRUTA CSV needs a non-empty '{$column}' column.");
            }
        }
    }

    private static function intOrNull(string $value): ?int
    {
        return $value === '' ? null : (int) $value;
    }

    private static function textOrNull(string $value): ?string
    {
        return $value === '' ? null : $value;
    }
}
