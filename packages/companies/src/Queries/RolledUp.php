<?php

declare(strict_types=1);

namespace Kern\Companies\Queries;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Kern\Companies\Models\PlaceName;
use Kern\Companies\Models\SeapContract;
use Kern\Companies\Sources\Seap\ProcurementRollup;

/**
 * Reads {@see ProcurementRollup}'s answers, when a question is one of them: nothing narrowed but the kind, a place
 * on the side the roll-up holds it, and a period it holds — all time, or from the day its last twelve months
 * start. Anything else is null, and the caller reads the records.
 */
final readonly class RolledUp
{
    /** What the roll-up holds: scope (none, a locality, a county) and side => its dimensions. */
    private const SERVED = [
        '|' => ['total', 'month', 'authority', 'supplier', 'cpv', 'locality'],
        'l|either' => ['total', 'month', 'cpv'],
        'l|authority' => ['authority'],
        'l|supplier' => ['supplier'],
        'c|authority' => ['locality'],
    ];

    /** The day the last twelve months start, as last built; null before the first build. */
    public function since(): ?string
    {
        $since = $this->connection()->table(ProcurementRollup::PERIODS_TABLE)->where('period', ProcurementRollup::PERIOD_YEAR)->value('since');

        return is_string($since) ? substr($since, 0, 10) : null;
    }

    /**
     * The lines of a dimension that answer the filter — a query on the roll-up, narrowed to its period, scope and
     * side — or null when the roll-up does not hold that question.
     */
    public function lines(ProcurementFilter $filter, string $dimension): ?QueryBuilder
    {
        if ($filter->supplier !== null || $filter->authority !== null || $filter->cpv !== null || $filter->text !== null
            || $filter->to !== null || $filter->minBani !== null || $filter->maxBani !== null) {
            return null;
        }

        $period = $this->period($filter->from);
        $scope = $this->scope($filter);

        if ($period === null || $scope === null) {
            return null;
        }

        [$key, $side] = $scope;
        $served = self::SERVED[explode(':', $key)[0] . '|' . $side] ?? [];

        if (! in_array($dimension, $served, true)) {
            return null;
        }

        return $this->connection()->table(ProcurementRollup::TABLE)
            ->where('period', $period)->where('scope', $key)->where('side', $side)->where('dimension', $dimension);
    }

    /** The period a `from` names — all time without one, the last twelve months from their first day — or null. */
    private function period(?string $from): ?string
    {
        $built = $this->connection()->table(ProcurementRollup::PERIODS_TABLE)->pluck('since', 'period')->all();

        if ($from === null) {
            return array_key_exists(ProcurementRollup::PERIOD_ALL, $built) ? ProcurementRollup::PERIOD_ALL : null;
        }

        $since = $built[ProcurementRollup::PERIOD_YEAR] ?? null;

        return is_string($since) && substr($since, 0, 10) === $from ? ProcurementRollup::PERIOD_YEAR : null;
    }

    /**
     * The scope and side a filter's place is held under: none; a locality (with its county, when given, the one
     * it is in); a county alone. Null when the place does not exist as given.
     *
     * @return array{0: string, 1: string}|null
     */
    private function scope(ProcurementFilter $filter): ?array
    {
        if (! $filter->placed()) {
            return ['', ''];
        }

        if ($filter->locality === null) {
            return ['c:' . $filter->county, $filter->side];
        }

        if ($filter->county !== null && ! PlaceName::query()->where('locality_siruta_code', $filter->locality)->where('county_siruta_code', $filter->county)->exists()) {
            return null;
        }

        return ['l:' . $filter->locality, $filter->side];
    }

    private function connection(): Connection
    {
        return (new SeapContract())->getConnection();
    }
}
