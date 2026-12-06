<?php

declare(strict_types=1);

namespace Kern\Companies\Queries;

use Kern\Companies\Models\PlaceName;
use Kern\Companies\Models\SeapParty;

/**
 * One of the most: an authority or supplier (with where it is), a CPV code, or a locality — its records and
 * their value, in all and split by kind (`contract`, `direct_acquisition`) and by contract type's label.
 */
final readonly class ProcurementTop
{
    /**
     * @param  array<string, array{count: int, value_bani: int}>  $byKind
     * @param  array<string, array{count: int, value_bani: int}>  $byType
     */
    public function __construct(
        public string $key,
        public string $name,
        public ?SeapParty $party,
        public ?PlaceName $place,
        public int $count,
        public int $valueBani,
        public array $byKind,
        public array $byType,
    ) {
    }
}
