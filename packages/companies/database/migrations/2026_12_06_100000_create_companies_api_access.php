<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Who reads the company data through its API, how much, and with which keys (ADR 0033 §6).
 *
 * - `companies_plans` — named sets of limits, edited in the admin: requests a minute and a day, null for none.
 *   A price only to show; nothing here charges. One plan at most is the default a new account starts on — a
 *   partial unique index holds that, not the code.
 * - `companies_accounts` — who holds keys. A *service* is a program this installation runs or trusts, named and
 *   given keys by an administrator. A *person* will sign in on the public site by an emailed link; until that is
 *   built, none exists. An account is blocked rather than deleted while its usage still means something.
 * - `companies_api_keys` — Sanctum's personal access tokens under the module's own name, so the module owns
 *   (and its purge drops) them, and with a UUIDv7 key, so a key's id is never a counter. Only the SHA-256 of the
 *   secret is kept: the key itself is shown once.
 * - `companies_api_usage` — requests answered, per account and day, upserted as they are answered; the key is
 *   its own index.
 *
 * Deleting a plan an account is on is refused by the foreign key; deleting an account takes its usage with it.
 * Its keys are deleted by the code that deletes it — a polymorphic owner has no foreign key.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::create('companies_plans', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name', 80)->unique();
            $table->unsignedBigInteger('monthly_price_bani')->nullable();
            $table->unsignedInteger('requests_per_minute')->nullable();
            $table->unsignedInteger('requests_per_day')->nullable();
            $table->boolean('is_default')->default(false);
            $table->timestampsTz();
        });

        // At most one default plan: a second `true` fails here, whatever the code above it does.
        DB::statement('CREATE UNIQUE INDEX companies_plans_one_default ON companies_plans (is_default) WHERE is_default');

        Schema::create('companies_accounts', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('kind', 16);
            $table->string('name', 120);
            $table->foreignUuid('plan_id')->constrained('companies_plans')->restrictOnDelete();
            $table->timestampTz('blocked_at')->nullable();
            $table->timestampsTz();

            $table->index('plan_id');
        });

        Schema::create('companies_api_keys', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuidMorphs('tokenable');
            $table->string('name', 120);
            $table->string('token', 64)->unique();
            $table->text('abilities')->nullable();
            $table->timestampTz('last_used_at')->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->timestampsTz();
        });

        Schema::create('companies_api_usage', static function (Blueprint $table): void {
            $table->foreignUuid('account_id')->constrained('companies_accounts')->cascadeOnDelete();
            $table->date('day');
            $table->unsignedBigInteger('requests');

            $table->primary(['account_id', 'day']);
        });

        // The plan the request asked for: whoever signs up is unlimited. A row, not code, so it is edited — or
        // replaced as the default — in the admin like any other.
        DB::table('companies_plans')->insert([
            'id' => (string) Str::uuid7(),
            'name' => 'Registered',
            'monthly_price_bani' => null,
            'requests_per_minute' => null,
            'requests_per_day' => null,
            'is_default' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('companies_api_usage');
        Schema::dropIfExists('companies_api_keys');
        Schema::dropIfExists('companies_accounts');
        Schema::dropIfExists('companies_plans');
    }
};
