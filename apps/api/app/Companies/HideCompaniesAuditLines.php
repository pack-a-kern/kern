<?php

declare(strict_types=1);

namespace App\Companies;

use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Database\Query\Builder as QueryBuilder;
use Kern\Audit\Contracts\RestrictedAuditLines;
use Kern\Companies\CompaniesModule;

/**
 * The companies module's audit lines, kept from whoever may not see the module (ADR 0033 §2): an ADMIN reading
 * the audit trail does not learn from it that the register exists. Two kinds of line are the module's — those it
 * raised itself, whose resource type carries its `companies.` prefix, and the runs and switches of its tasks,
 * whose task key carries the same prefix.
 */
final readonly class HideCompaniesAuditLines implements RestrictedAuditLines
{
    private const string PREFIX = 'companies.%';

    private const string TASK_RESOURCE = 'operation_task';

    public function restrict(QueryBuilder $query, ?Authorizable $reader): void
    {
        if ($reader?->can(CompaniesModule::PERMISSION_VIEW) === true) {
            return;
        }

        $query->whereNot(static function (QueryBuilder $lines): void {
            $lines->where('a.resource_type', 'like', self::PREFIX)
                ->orWhere(static function (QueryBuilder $tasks): void {
                    // Not null first: a NULL inside NOT (…) would make the whole test unknown and hide the line.
                    $tasks->where('a.resource_type', self::TASK_RESOURCE)
                        ->whereNotNull('a.resource_id')
                        ->where('a.resource_id', 'like', self::PREFIX);
                });
        });
    }
}
