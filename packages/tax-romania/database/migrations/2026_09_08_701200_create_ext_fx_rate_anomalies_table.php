<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Kern\Platform\Database\MergedMigrations;

/**
 * `fx_rate_anomalies` — not named in `BLUEPRINT.md` §6.9's literal column list, but required by its
 * own narrative text (§7.2 step 9: "dacă valoarea pentru aceeași zi se modifică, create anomaly,
 * nu overwrite silent") and by the task brief's explicit, testable requirement: a changed
 * historical `fx_rates` value must produce an anomaly record, never a silent overwrite. `BLUEPRINT.md`
 * names the *behaviour* without naming a table for it; this is the natural, minimal-scope table
 * that behaviour needs, owned by this same bounded context (`Domain/Fx`).
 *
 * Append-only, like `fx_rates` itself. No `resolved_at`/`resolution` column: nothing in this
 * milestone ever sets one (no resolution workflow was asked for), and an unused column is exactly
 * the "speculative scaffolding" `docs/CODE-QUALITY.md` §2 forbids — a future agent building a
 * resolution workflow adds it in its own migration when it exists to populate it.
 *
 * The rate columns are `string`, not `decimal(20,6)`/`NUMERIC` — see
 * `2026_09_08_701300_create_ext_fx_rates_table.php`'s docblock for the empirically-verified reason
 * (SQLite's `NUMERIC` affinity silently returns a lossy PHP float over PDO; `TEXT` does not).
 *
 * ⚠ CONSEQUENCE FOR CALLERS — these columns are TEXT, so SQL compares them LEXICOGRAPHICALLY.
 * `"10" < "9"` is true as a string. Therefore **never** write `orderBy()`, `where('<'/'>')`,
 * `whereBetween()`, `MIN`/`MAX`/`AVG`/`SUM` against a rate column: the answer will be silently
 * wrong, not an error. Filter and sort by `rate_date`/`currency_code` (which are properly typed),
 * load the rows, and compare or aggregate in PHP through
 * `Kern\TaxRomania\Fx\ValueObjects\DecimalRate`, which is BCMath-backed and exact. This is the price
 * of exact storage on every engine, and it is deliberate.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (MergedMigrations::ranBefore(__FILE__)) {
            // Constraint names an upgraded database kept from the table's old name; a new installation's (060).
            MergedMigrations::renameConstraints('ext_fx_rate_anomalies', [
                'ext_fx_rate_anomalies_incoming_source_document_version_id_not_n' => 'ext_fx_rate_anomalies_incoming_source_document_version_not_null',
            ]);

            return;
        }

        Schema::create('ext_fx_rate_anomalies', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->date('rate_date');
            $table->char('currency_code', 3);
            $table->integer('existing_multiplier');
            $table->string('existing_rate_decimal', 32);
            $table->integer('incoming_multiplier');
            $table->string('incoming_rate_decimal', 32);
            $table->uuid('incoming_source_document_version_id');
            $table->timestampTz('detected_at', 0);
            $table->timestampTz('created_at', 0)->nullable();
            $table->timestampTz('updated_at', 0)->nullable();
            $table->uuid('official_source_id');

            $table->index(['official_source_id', 'rate_date', 'currency_code'], 'ext_fx_rate_anomalies_lookup');
            $table->foreign('incoming_source_document_version_id', 'ext_fx_rate_anomalies_incoming_source_document_version_id_forei')->references('id')->on('ext_source_document_versions');
            $table->foreign('official_source_id', 'ext_fx_rate_anomalies_official_source_id_foreign')->references('id')->on('ext_official_sources');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ext_fx_rate_anomalies');
    }
};
