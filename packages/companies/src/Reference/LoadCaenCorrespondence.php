<?php

declare(strict_types=1);

namespace Kern\Companies\Reference;

use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Kern\Companies\Config\ReferenceConfig;
use Kern\Companies\Enums\CaenRevision;
use Kern\Companies\Models\CaenCorrespondence;

/**
 * Load the official mapping between CAEN revisions from a CSV (ADR 0032): `from_revision,from_code,
 * to_revision,to_code` required, `note` optional ('exact', 'split' or 'merge'). Chunked upserts keyed by
 * the whole pairing, so a query phrased in one revision reaches a company coded in the other.
 */
final readonly class LoadCaenCorrespondence
{
    private const REQUIRED = ['from_revision', 'from_code', 'to_revision', 'to_code'];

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

            $buffer[] = [
                'id' => (string) Str::orderedUuid(),
                'from_revision' => self::revision($row['from_revision']),
                'from_code' => $row['from_code'],
                'to_revision' => self::revision($row['to_revision']),
                'to_code' => $row['to_code'],
                'note' => ($row['note'] ?? '') === '' ? null : $row['note'],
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

        CaenCorrespondence::query()->upsert(
            $rows,
            ['from_revision', 'from_code', 'to_revision', 'to_code'],
            ['note', 'updated_at'],
        );

        return count($rows);
    }

    private static function revision(string $value): string
    {
        $revision = CaenRevision::tryFrom($value);

        if ($revision === null) {
            throw new InvalidArgumentException("Unknown CAEN revision: {$value}.");
        }

        return $revision->value;
    }

    /**
     * @param  array<string, string>  $row
     */
    private static function require(array $row): void
    {
        foreach (self::REQUIRED as $column) {
            if (($row[$column] ?? '') === '') {
                throw new InvalidArgumentException("The CAEN correspondence CSV needs a non-empty '{$column}' column.");
            }
        }
    }
}
