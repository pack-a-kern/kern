<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A name search puts the names that begin with the term first, the living first among them, alphabetically
 * ({@see \Kern\Companies\Queries\CompanySearch}): this index holds exactly that order, so "begins with" is a range
 * read in order and a page stops when full — instead of every match of a common word sorted, seconds.
 *
 * The name is folded as the search folds it (lower case, no accents) and kept in the C collation, byte order, which
 * is what lets a btree answer a LIKE prefix. Postgres only: `kern_unaccent` is Postgres's, and the SQLite test lane
 * needs no index. Built concurrently, so the register stays writable — hence outside a transaction.
 */
return new class () extends Migration {
    /** The standing's order, as 2026_12_10_100000 holds it — the same text as CompanyStatus::ORDER_SQL. */
    public const ORDER = "case status when 'active' then 0 when 'suspended' then 1 when 'insolvent' then 2 when 'dissolving' then 3 when 'radiated' then 4 else 5 end";

    public $withinTransaction = false;

    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('create index concurrently if not exists ext_companies_by_standing_name on ext_companies ((' . self::ORDER . '), (kern_unaccent(lower(name)) collate "C"), cui)');
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('drop index concurrently if exists ext_companies_by_standing_name');
    }
};
