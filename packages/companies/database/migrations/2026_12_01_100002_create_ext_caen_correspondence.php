<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `ext_caen_correspondence` — the official mapping between revisions of the activity nomenclature
 * (ADR 0032). Not everywhere one-to-one: a Rev.2 class may split into several Rev.3 classes, or several
 * merge into one, so the pair is many-to-many and `note` carries which it is. Read both ways, so a query
 * phrased in one revision reaches a company coded in the other.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::create('ext_caen_correspondence', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('from_revision', 8);
            $table->string('from_code', 8);
            $table->string('to_revision', 8);
            $table->string('to_code', 8);
            // 'exact', 'split' (one source → many targets) or 'merge' (many sources → one target).
            $table->string('note', 16)->nullable();
            $table->timestampsTz();

            $table->unique(['from_revision', 'from_code', 'to_revision', 'to_code'], 'caen_correspondence_pair');
            $table->index(['to_revision', 'to_code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ext_caen_correspondence');
    }
};
