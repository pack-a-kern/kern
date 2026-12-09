<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The courts' portal matches a name anywhere in a party's, so a company's lookup also brought the cases of
 * companies whose names hold its own ("DUMAX HIGH FIVE SRL" for "HIGH FIVE SRL"). Those were kept with no role,
 * as no party was the company; they are dropped. The record keeps no party names, so a case whose party was the
 * company but which the portal gave no role for cannot be told apart, and goes too — rare, and brought back by
 * the next lookup, which keeps only cases where a party is the company
 * ({@see \Kern\Companies\Sources\Portal\CourtCaseParser}), with or without a role.
 */
return new class () extends Migration {
    public function up(): void
    {
        DB::table('ext_company_cases')->whereNull('company_role')->delete();
    }

    public function down(): void
    {
        // What was dropped was never the company's; nothing to restore.
    }
};
