<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What e-licitatie's public API adds to a procurement record the open-data reports already hold (ADR 0032), read
 * when a record is looked at or by the background round — kept apart from the reports' own tables, keyed by the
 * SEAP number, so a report import that rewrites a record never touches it.
 *
 * - `ext_seap_live_fetches`: each number's reading — found (and whether SEAP's state for it is final), not found,
 *   or failed for now — and when it may be asked again: never, once final or past its last not-found retry.
 * - `ext_seap_acquisition_details` and `…_items`: a direct acquisition's (`DA…`) or a direct-award notification's
 *   (`DAN…`) description, state, values, dates and terms; a direct acquisition's articles.
 * - `ext_seap_notice_details` and `…_lots`: an award notice's (`CAN…`) description, states and references; every
 *   lot of its procedure, awarded or cancelled, and why a cancelled one was.
 *
 * Nothing about a person is kept: the API's contact names, e-mails and telephones, and its user accounts, are read
 * past, never written.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::create('ext_seap_live_fetches', static function (Blueprint $table): void {
            $table->id();
            // `da`, `dan` or `can` (LiveKind); `found`, `not_found` or `failed` (SeapLiveFetch).
            $table->string('kind', 8);
            $table->string('number', 24);
            // e-licitatie's own id for the number, once found.
            $table->unsignedBigInteger('external_id')->nullable();
            $table->string('status', 12);
            // Whether SEAP's state for it no longer changes: then it is not asked again.
            $table->boolean('final')->default(false);
            // Not-found answers in a row, which pick the next retry's wait; failures in a row, which double it.
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->unsignedSmallInteger('failures')->default(0);
            $table->unsignedSmallInteger('last_http_status')->nullable();
            $table->timestampTz('fetched_at')->nullable();
            $table->timestampTz('retry_after')->nullable();
            $table->timestampsTz();
            $table->unique(['kind', 'number']);
            // The background round's due ones, off the index; null is never again.
            $table->index('retry_after');
        });

        Schema::create('ext_seap_acquisition_details', static function (Blueprint $table): void {
            $table->string('number', 24)->primary();
            $table->unsignedBigInteger('external_id');
            $table->string('state', 120)->nullable();
            $table->text('description')->nullable();
            $table->bigInteger('estimated_value_bani')->nullable();
            $table->bigInteger('closing_value_bani')->nullable();
            $table->timestampTz('supplier_decided_at')->nullable();
            $table->timestampTz('authority_decided_at')->nullable();
            $table->text('delivery_terms')->nullable();
            $table->text('payment_terms')->nullable();
            $table->string('eu_fund', 255)->nullable();
            // A direct-award notification's: the document it was made by (an order, an invoice, a contract), and when.
            $table->string('document_type', 120)->nullable();
            $table->date('contract_date')->nullable();
            $table->timestampsTz();
        });

        Schema::create('ext_seap_acquisition_items', static function (Blueprint $table): void {
            $table->id();
            $table->string('number', 24);
            $table->unsignedSmallInteger('position');
            $table->string('code', 255)->nullable();
            $table->text('name')->nullable();
            $table->text('description')->nullable();
            $table->decimal('quantity', 20, 4)->nullable();
            $table->string('unit', 80)->nullable();
            $table->bigInteger('estimated_price_bani')->nullable();
            $table->bigInteger('closing_price_bani')->nullable();
            $table->string('cpv_code', 12)->nullable();
            $table->boolean('rejected')->default(false);
            $table->foreign('number')->references('number')->on('ext_seap_acquisition_details')->cascadeOnDelete();
            $table->unique(['number', 'position']);
        });

        Schema::create('ext_seap_notice_details', static function (Blueprint $table): void {
            $table->string('number', 24)->primary();
            $table->unsignedBigInteger('external_id');
            $table->string('notice_state', 120)->nullable();
            $table->string('procedure_state', 120)->nullable();
            $table->text('description')->nullable();
            $table->string('reference_no', 255)->nullable();
            $table->string('legislation', 255)->nullable();
            $table->string('authority_type', 255)->nullable();
            $table->string('main_activity', 255)->nullable();
            // This notice's number in the EU's Official Journal (TED), and the earlier notice's it follows.
            $table->string('ted_no', 40)->nullable();
            $table->string('previous_ted_no', 40)->nullable();
            $table->timestampsTz();
        });

        Schema::create('ext_seap_notice_lots', static function (Blueprint $table): void {
            $table->id();
            $table->string('number', 24);
            $table->string('lot_no', 16);
            $table->text('title')->nullable();
            $table->text('description')->nullable();
            $table->text('location')->nullable();
            $table->unsignedSmallInteger('duration_months')->nullable();
            $table->string('award_criterion', 255)->nullable();
            $table->string('financing', 255)->nullable();
            // Hundredths of `currency` (RON, EUR, …), not always bani.
            $table->bigInteger('estimated_value_minor')->nullable();
            $table->string('currency', 8)->nullable();
            $table->string('status', 40)->nullable();
            $table->text('cancellation_reason')->nullable();
            $table->date('cancelled_at')->nullable();
            $table->foreign('number')->references('number')->on('ext_seap_notice_details')->cascadeOnDelete();
            $table->unique(['number', 'lot_no']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ext_seap_notice_lots');
        Schema::dropIfExists('ext_seap_notice_details');
        Schema::dropIfExists('ext_seap_acquisition_items');
        Schema::dropIfExists('ext_seap_acquisition_details');
        Schema::dropIfExists('ext_seap_live_fetches');
    }
};
