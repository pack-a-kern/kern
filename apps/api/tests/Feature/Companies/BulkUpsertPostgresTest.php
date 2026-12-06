<?php

declare(strict_types=1);

namespace Tests\Feature\Companies\BulkUpsertPostgresTest;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Kern\Companies\Ingestion\BulkUpsert;
use Kern\Companies\Models\CaenCode;
use PDOException;

/*
 * The COPY path: a batch streamed into a temporary table and merged in one statement. Postgres-only, so it
 * runs on this suite's Postgres lane; the package's own suite covers the SQLite path.
 */
beforeEach(function (): void {
    if (DB::connection()->getDriverName() !== 'pgsql') {
        $this->markTestSkipped('COPY is Postgres-only; the SQLite lane writes through the query builder.');
    }
});

/** @return array<string, string|null> */
function row(string $code, string $label, ?string $parent = null): array
{
    return [
        'id' => (string) Str::orderedUuid(), 'revision' => 'rev2', 'code' => $code, 'kind' => 'class',
        'parent_code' => $parent, 'label' => $label, 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00',
    ];
}

/** @param  list<array<string, scalar|null>>  $rows */
function write(array $rows): int
{
    return app(BulkUpsert::class)->write('ext_caen_codes', $rows, ['revision', 'code'], ['label', 'parent_code', 'updated_at']);
}

it('copies new rows in and merges existing ones, keeping the last of a repeated key', function (): void {
    expect(write([row('4110', 'Dezvoltare'), row('6820', 'Închiriere'), row('6820', 'Închiriere (ultima)')]))->toBe(2);

    write([row('4110', 'Dezvoltare imobiliară', '411')]);

    expect(CaenCode::query()->count())->toBe(2)
        ->and(CaenCode::query()->where('code', '4110')->sole()->only(['label', 'parent_code']))
        ->toBe(['label' => 'Dezvoltare imobiliară', 'parent_code' => '411'])
        ->and(CaenCode::query()->where('code', '6820')->sole()->label)->toBe('Închiriere (ultima)');
});

it('carries tabs, newlines, backslashes and nulls through COPY unchanged', function (): void {
    $label = "a\tb\\c\nd\re \\N";

    write([row('0111', $label, null)]);

    $stored = CaenCode::query()->where('code', '0111')->sole();

    expect($stored->label)->toBe($label)
        ->and($stored->parent_code)->toBeNull();
});

it('leaves no staging table behind', function (): void {
    write([row('0112', 'x')]);

    expect(DB::scalar("select count(*) from pg_class where relname like 'companies_bulk_%'"))->toBe(0);
});

it('fails with the row\'s own error, not one from cleaning up after it', function (): void {
    expect(fn () => write([row(str_repeat('9', 300), 'too long a code')]))
        ->toThrow(PDOException::class, 'value too long');

    expect(DB::scalar("select count(*) from pg_class where relname like 'companies_staging_%'"))->toBe(0);
});

it('keeps an existing row as it is when told to update nothing', function (): void {
    write([row('4110', 'Dezvoltare')]);

    app(BulkUpsert::class)->write('ext_caen_codes', [row('4110', 'Alt text'), row('4120', 'Construcții')], ['revision', 'code'], []);

    expect(CaenCode::query()->where('code', '4110')->sole()->label)->toBe('Dezvoltare')
        ->and(CaenCode::query()->count())->toBe(2);
});

it('appends rows that have no key to conflict on', function (): void {
    app(BulkUpsert::class)->append('ext_caen_codes', [row('4110', 'a'), row('4120', 'b')]);

    expect(CaenCode::query()->count())->toBe(2);
});
