<?php

declare(strict_types=1);

namespace Kern\Audit\Queries;

use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Database\Query\Builder as QueryBuilder;
use Kern\Audit\Contracts\RestrictedAuditLines;

/** The default: every line within the reader's reach is theirs to see. */
final readonly class NoRestrictedAuditLines implements RestrictedAuditLines
{
    public function restrict(QueryBuilder $query, ?Authorizable $reader): void
    {
    }
}
