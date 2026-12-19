<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * A source of kind `BROKER` or `CRYPTO` is no longer a kind: a share, a bond or a coin is held from the market,
 * in the investments account of the place it is kept at. One opened before becomes `OTHER` — a source a person
 * keeps apart from General — with its transactions, its name and its currency as they were.
 *
 * Not undone: which of the `OTHER` sources were once one of the two is not kept, and guessing would relabel a
 * source a person opened as `OTHER` themselves.
 */
return new class () extends Migration {
    public function up(): void
    {
        DB::table('financial_accounts')->whereIn('kind', ['BROKER', 'CRYPTO'])->update(['kind' => 'OTHER']);
    }

    public function down(): void
    {
    }
};
