<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Lists put the living companies first ({@see \Kern\Companies\Enums\CompanyStatus::ORDER_SQL}): read off these
 * indexes, already in that order, a page is fetched without sorting every match — without them a county's or a
 * common activity's list sorts hundreds of thousands of companies for one page of 21, in seconds. One follows with
 * the CUI (a place's list, and the unfiltered one), one with the registration number (an activity's list).
 *
 * Built concurrently on Postgres, so the register stays writable while they build — hence outside a transaction.
 */
return new class () extends Migration {
    /** The order, as the indexes hold it: the same text as CompanyStatus::ORDER_SQL, which a test keeps equal. */
    public const ORDER = "case status when 'active' then 0 when 'suspended' then 1 when 'insolvent' then 2 when 'dissolving' then 3 when 'radiated' then 4 else 5 end";

    public $withinTransaction = false;

    public function up(): void
    {
        $concurrently = DB::connection()->getDriverName() === 'pgsql' ? ' concurrently' : '';

        DB::statement("create index{$concurrently} if not exists ext_companies_by_standing on ext_companies ((" . self::ORDER . '), cui)');
        DB::statement("create index{$concurrently} if not exists ext_companies_by_standing_reg_com on ext_companies ((" . self::ORDER . '), reg_com, cui)');
    }

    public function down(): void
    {
        $concurrently = DB::connection()->getDriverName() === 'pgsql' ? ' concurrently' : '';

        DB::statement("drop index{$concurrently} if exists ext_companies_by_standing_reg_com");
        DB::statement("drop index{$concurrently} if exists ext_companies_by_standing");
    }
};
