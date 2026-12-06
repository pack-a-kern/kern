<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Kern\Companies\Ingestion\BulkUpsert;
use Kern\Companies\Models\CaenCode;

/** @return array<string, string|null> */
function caenRow(string $code, string $label, ?string $parent = null): array
{
    return [
        'id' => (string) Str::orderedUuid(), 'revision' => 'rev2', 'code' => $code, 'kind' => 'class',
        'parent_code' => $parent, 'label' => $label, 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00',
    ];
}

function writeCaen(array $rows): int
{
    return app(BulkUpsert::class)->write('ext_caen_codes', $rows, ['revision', 'code'], ['label', 'parent_code', 'updated_at']);
}

it('inserts new keys and updates the named columns of existing ones', function (): void {
    expect(writeCaen([caenRow('4110', 'Dezvoltare'), caenRow('6820', 'Închiriere')]))->toBe(2);

    writeCaen([caenRow('4110', 'Dezvoltare (imobiliară)', '411')]);

    $row = CaenCode::query()->where('code', '4110')->sole();

    expect(CaenCode::query()->count())->toBe(2)
        ->and($row->label)->toBe('Dezvoltare (imobiliară)')
        ->and($row->parent_code)->toBe('411');
});

it('keeps the last row of a key a batch repeats', function (): void {
    expect(writeCaen([caenRow('4110', 'first'), caenRow('4110', 'last')]))->toBe(1)
        ->and(CaenCode::query()->sole()->label)->toBe('last');
});

it('splits a batch too large for one statement on this driver', function (): void {
    // 5000 rows of 8 columns is 40000 bound values — over SQLite's ceiling of 32766 for one statement.
    $rows = array_map(static fn (int $i): array => caenRow(sprintf('%05d', $i), "Activitate {$i}"), range(1, 5000));

    expect(writeCaen($rows))->toBe(5000)
        ->and(CaenCode::query()->count())->toBe(5000);
});
