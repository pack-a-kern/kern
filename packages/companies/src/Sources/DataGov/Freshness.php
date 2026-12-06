<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\DataGov;

use Illuminate\Support\Carbon;
use Kern\Companies\Models\SourceRun;

/**
 * Whether a resource is the same one, no newer, than the last successful run already took — the test a bulk
 * import makes before downloading, so a large file is re-read only when the publisher has actually re-issued
 * it. A different resource id (the file was replaced) or a newer timestamp both mean "fetch".
 *
 * Compared to the second: the catalogue gives microseconds (`09:01:34.493522`), the run history keeps whole
 * seconds, so the same instant would otherwise always read as newer and every file be fetched again.
 */
final class Freshness
{
    public static function unchanged(ResourceRef $ref, ?SourceRun $last): bool
    {
        if ($last === null || $ref->lastModified === null || $last->resource_modified_at === null) {
            return false;
        }

        return $ref->resourceId === $last->resource_id
            && ! Carbon::parse($ref->lastModified)->startOfSecond()->greaterThan($last->resource_modified_at);
    }
}
