<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `ext_seap_rollup` — public procurement's totals and rankings, worked out once after an import instead of on every
 * request (ADR 0032). The questions the public pages ask of the whole country or a place — how much in the last
 * twelve months, by month; which authorities, suppliers, CPV codes and localities took the most — read millions of
 * rows live, and more with every year loaded. Here each is a handful of rows, whatever the years held.
 *
 * A row is one answer's line: over a `period`, within a `scope` (everywhere, a locality, a county) on a `side`
 * (where the authority is, the supplier, or either), for one `dimension` (`total`, `month`, `authority`,
 * `supplier`, `cpv`, `locality`) and its `key`, of one `kind` (or `all`) and one contract type (null: all types).
 * `ext_seap_rollup_periods` says where each period starts.
 *
 * And the two indexes the newest-first lists lacked: by day alone, so "the latest records" reads the newest rows
 * of each kind rather than sorting them all.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::create('ext_seap_rollup', static function (Blueprint $table): void {
            $table->string('period', 16);
            $table->string('scope', 24)->default('');
            $table->string('side', 10)->default('');
            $table->string('dimension', 12);
            $table->string('key', 32)->default('');
            $table->string('kind', 20);
            $table->unsignedBigInteger('contract_type_id')->nullable();
            $table->unsignedBigInteger('records');
            $table->bigInteger('value_bani');
            // Only on a `total` line: how many authorities and suppliers it took, each once.
            $table->unsignedInteger('authorities')->nullable();
            $table->unsignedInteger('suppliers')->nullable();

            // A place's lines of one question, and a ranked key's split by kind and contract type.
            $table->index(['period', 'scope', 'side', 'dimension', 'key'], 'ext_seap_rollup_key');
        });

        // A total, the months, a national ranking read top first — the lines over every contract type, a few in each
        // build; the lines by type, most of them, are read through the index above.
        DB::statement('create index ext_seap_rollup_ranked on ext_seap_rollup (period, scope, side, dimension, kind, value_bani) where contract_type_id is null');

        Schema::create('ext_seap_rollup_periods', static function (Blueprint $table): void {
            $table->string('period', 16)->primary();
            // The first day the period counts; null for all time.
            $table->date('since')->nullable();
            $table->timestampTz('built_at');
        });

        $descending = DB::connection()->getDriverName() === 'pgsql' ? ' desc nulls last' : ' desc';
        DB::statement("create index ext_seap_contracts_newest on ext_seap_contracts (contract_date{$descending}, id desc)");
        DB::statement("create index ext_seap_direct_acquisitions_newest on ext_seap_direct_acquisitions (finalized_at{$descending}, id desc) where superseded_by_id is null");
    }

    public function down(): void
    {
        DB::statement('drop index if exists ext_seap_direct_acquisitions_newest');
        DB::statement('drop index if exists ext_seap_contracts_newest');
        Schema::dropIfExists('ext_seap_rollup_periods');
        Schema::dropIfExists('ext_seap_rollup');
    }
};
