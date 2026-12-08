<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Kern\Platform\Database\MergedMigrations;

/**
 * The search the packages run on Postgres: the `vector`, `unaccent` and `pg_trgm` extensions, and `kern_unaccent()`.
 *
 * 1. **`CREATE EXTENSION IF NOT EXISTS`** for all three. `docker/postgres/init/001-extensions.sql` creates them only
 *    on first volume init, for the database `POSTGRES_DB` names — not for a database created afterward (a test run's
 *    own) and not in CI, whose Postgres service starts the image with no init script.
 * 2. **`kern_unaccent(text) RETURNS text`** — an `IMMUTABLE` wrapper around contrib `unaccent()`, which is only
 *    `STABLE` and so refused inside a generated column or a functional index. Safe because one fixed dictionary
 *    (`unaccent`) is used and never changes at runtime; it folds both the comma-below (ș ț) and the cedilla (ş ţ)
 *    forms to plain s and t.
 *
 *    **Two non-obvious things this wrapper needed, both found by actually running `CREATE INDEX`
 *    against real Postgres, not assumed from documentation:**
 *    - It must be `LANGUAGE plpgsql`, not `LANGUAGE sql`. A `LANGUAGE sql` function gets
 *      *inlined* by the planner when used inside `CREATE INDEX ... (expr)`, and inlining
 *      re-resolves `'unaccent'::regdictionary` in a context that does not find the schema-`public`
 *      dictionary (`ERROR: text search dictionary "unaccent" does not exist`) even though the
 *      exact same expression works fine in an ordinary `SELECT`. `plpgsql` is never inlined, which
 *      sidesteps this entirely.
 *    - Both the dictionary argument *and* the `unaccent()` function call itself must be
 *      schema-qualified (`public.unaccent('public.unaccent'::regdictionary, input)`) —
 *      `CREATE INDEX`'s own immutability validation evaluates the expression under a search path
 *      that does not include `public`, so an unqualified call to either resolves to nothing
 *      (`ERROR: function unaccent(regdictionary, text) does not exist`) even though `unaccent`
 *      itself lives in, and is normally found via, `public`.
 *
 *
 * Used by legislation's generated `text_search` column and trigram index, investments' instrument-name index, and
 * every query `Kern\Legislation\Retrieval\Query\HybridLegislationSearch` issues.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql' || MergedMigrations::ranBefore(__FILE__)) {
            return;
        }

        DB::unprepared('CREATE EXTENSION IF NOT EXISTS vector');
        DB::unprepared('CREATE EXTENSION IF NOT EXISTS unaccent');
        DB::unprepared('CREATE EXTENSION IF NOT EXISTS pg_trgm');

        // CREATE OR REPLACE: `migrate:fresh` drops tables, not functions.
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION kern_unaccent(input text) RETURNS text
                LANGUAGE plpgsql IMMUTABLE PARALLEL SAFE STRICT AS
            $$
            BEGIN
                RETURN public.unaccent('public.unaccent'::regdictionary, input);
            END;
            $$;
            SQL);
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        // The extensions stay: DROP EXTENSION would take with it whatever else came to use them.
        DB::unprepared('DROP FUNCTION IF EXISTS kern_unaccent(text)');
    }
};
