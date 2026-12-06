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

it('drops leading zeros, so a code read from a file and the same code answered as a number match', function (): void {
    expect(FiscalCode::normalize('0024749102'))->toBe('24749102')
        ->and(FiscalCode::normalize('RO 0123'))->toBe((string) 123)
        // ONRC's placeholder for a sole trader with no fiscal code: no code at all.
        ->and(FiscalCode::normalize('0'))->toBeNull()
        ->and(FiscalCode::normalize('000'))->toBeNull();
});

it('reads only a Romanian code as a CUI, never a foreign one stripped to its digits', function (): void {
    expect(FiscalCode::normalize('1234567890'))->toBe('1234567890')
        ->and(FiscalCode::normalize('ro 24749102'))->toBe('24749102')
        ->and(FiscalCode::normalize('DE123456789'))->toBeNull()
        ->and(FiscalCode::normalize('10554885-2-43'))->toBeNull()
        ->and(FiscalCode::normalize('10115670969'))->toBeNull()
        ->and(FiscalCode::normalize('24749102; 2613923'))->toBeNull();
});

it('keeps a foreign code as written, and nothing for a CUI or an empty one', function (): void {
    expect(FiscalCode::foreign('NL 817417813B01'))->toBe('NL 817417813B01')
        ->and(FiscalCode::foreign(' 10554885-2-43 '))->toBe('10554885-2-43')
        ->and(FiscalCode::foreign('RO 24749102'))->toBeNull()
        ->and(FiscalCode::foreign('0'))->toBeNull()
        ->and(FiscalCode::foreign('N/A'))->toBeNull()
        ->and(FiscalCode::foreign(null))->toBeNull();
});

it('splits a labelled party into fiscal code and name', function (): void {
    expect(FiscalCode::splitLabelled('RO24749102 CIOCOIU CONSTRUCT S.R.L.'))
        ->toBe(['code' => '24749102', 'name' => 'CIOCOIU CONSTRUCT S.R.L.'])
        ->and(FiscalCode::splitLabelled('2613923 COLEGIUL TEHNIC DANUBIANA'))
        ->toBe(['code' => '2613923', 'name' => 'COLEGIUL TEHNIC DANUBIANA'])
        ->and(FiscalCode::splitLabelled('  '))
        ->toBe(['code' => null, 'name' => '']);
});
