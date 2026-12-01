<?php

declare(strict_types=1);

use Kern\Companies\Support\FiscalCode;

it('reduces a CUI to its digits', function (): void {
    expect(FiscalCode::normalize('RO 24749102'))->toBe('24749102')
        ->and(FiscalCode::normalize('2613923'))->toBe('2613923')
        ->and(FiscalCode::normalize('RO24749102'))->toBe('24749102')
        ->and(FiscalCode::normalize(null))->toBeNull()
        ->and(FiscalCode::normalize('N/A'))->toBeNull();
});

it('splits a labelled party into fiscal code and name', function (): void {
    expect(FiscalCode::splitLabelled('RO24749102 CIOCOIU CONSTRUCT S.R.L.'))
        ->toBe(['code' => '24749102', 'name' => 'CIOCOIU CONSTRUCT S.R.L.'])
        ->and(FiscalCode::splitLabelled('2613923 COLEGIUL TEHNIC DANUBIANA'))
        ->toBe(['code' => '2613923', 'name' => 'COLEGIUL TEHNIC DANUBIANA'])
        ->and(FiscalCode::splitLabelled('  '))
        ->toBe(['code' => null, 'name' => '']);
});
