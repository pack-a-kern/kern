<?php

declare(strict_types=1);

namespace Kern\Audit\Contracts;

use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Database\Query\Builder as QueryBuilder;

/**
 * Lines a reader may not see even within their {@see \Kern\Audit\Queries\AuditReach}: those of a part of the
 * installation the reader is not allowed to know exists. The installation decides which; the audit screens apply
 * it to every query they run — the list, the counts, the event types, the chains checked.
 *
 * The default hides nothing.
 */
interface RestrictedAuditLines
{
    /** Narrows `$query` (rows aliased `a`) to the lines `$reader` may see. */
    public function restrict(QueryBuilder $query, ?Authorizable $reader): void;
}
