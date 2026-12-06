<?php

declare(strict_types=1);

namespace Kern\Companies\Models\Concerns;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Kern\Companies\Models\PlaceName;

/**
 * A row that is somewhere: its county and locality are its spelling's in {@see PlaceName}, with the SIRUTA codes
 * that spelling resolves to — pointed at by `place_name_id`, never repeated as text.
 */
trait HasPlace
{
    /** @return BelongsTo<PlaceName, $this> */
    public function place(): BelongsTo
    {
        return $this->belongsTo(PlaceName::class, 'place_name_id');
    }
}
