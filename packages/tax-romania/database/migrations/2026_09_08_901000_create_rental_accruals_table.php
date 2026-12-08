<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Kern\Platform\Database\MergedMigrations;

/**
 * `rental_accruals` (`BLUEPRINT.md` §6.5). `tax_subject_id` denormalised, matching every other
 * Wallet/Rental child table.
 *
 * **Justified addition beyond the blueprint's literal column list**: `rental_contract_version_id`.
 * The blueprint's schema names only `rental_contract_id`, but without recording which *version*
 * produced a given accrual there would be no way to prove — the exact requirement this milestone
 * states explicitly — that an accrual generated either side of a mid-period amendment used the
 * correct terms; `Kern\TaxRomania\Rental\Actions\GenerateRentalAccruals`'s own tests assert against
 * this column directly. `restrictOnDelete()`: an accrual must never survive its generating version
 * being deleted out from under it (unlike the `nullOnDelete()` document references above, there is
 * no sensible "unknown version" state for an already-computed accrual).
 *
 * `gross_minor` is the owning tax subject's **share** of the rent (`BLUEPRINT.md` §33, see
 * `Kern\TaxRomania\Rental\Models\RentalAccrual`'s docblock) — never the full contractual rent.
 *
 * Uniqueness on `(rental_contract_id, period_start, period_end)` is what makes
 * `Kern\TaxRomania\Rental\Actions\GenerateRentalAccruals` idempotent, the same idiom
 * `deposit_interest_events`'s unique key establishes for `Kern\TaxRomania\Wallet\Actions\
 * GenerateDepositInterestSchedule`.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (MergedMigrations::ranBefore(__FILE__)) {
            return;
        }

        Schema::create('rental_accruals', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tax_subject_id');
            $table->uuid('rental_contract_id');
            $table->uuid('rental_contract_version_id');
            $table->date('period_start');
            $table->date('period_end');
            $table->date('due_date');
            $table->bigInteger('gross_minor');
            $table->timestampTz('created_at', 0)->nullable();
            $table->timestampTz('updated_at', 0)->nullable();

            $table->unique(['rental_contract_id', 'period_start', 'period_end'], 'rental_accruals_rental_contract_id_period_start_period_end_uniq');
            $table->index(['rental_contract_id', 'period_start'], 'rental_accruals_rental_contract_id_period_start_index');
            $table->index('tax_subject_id', 'rental_accruals_tax_subject_id_index');
            $table->foreign('rental_contract_id', 'rental_accruals_rental_contract_id_foreign')->references('id')->on('rental_contracts')->cascadeOnDelete();
            $table->foreign('rental_contract_version_id', 'rental_accruals_rental_contract_version_id_foreign')->references('id')->on('rental_contract_versions')->restrictOnDelete();
            $table->foreign('tax_subject_id', 'rental_accruals_tax_subject_id_foreign')->references('id')->on('tax_subjects')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rental_accruals');
    }
};
