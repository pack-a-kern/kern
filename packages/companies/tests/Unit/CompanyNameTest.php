<?php

declare(strict_types=1);

use Kern\Companies\Support\CompanyName;

it('reduces a company name across how the registers write it', function (): void {
    expect(CompanyName::normalize('SOCIETATEA EXEMPLU HERĂSTRĂU SRL'))->toBe('EXEMPLU HERASTRAU')
        ->and(CompanyName::normalize('EXEMPLU HERASTRAU S.R.L.'))->toBe('EXEMPLU HERASTRAU')
        ->and(CompanyName::normalize('Exemplu Herastrau srl'))->toBe('EXEMPLU HERASTRAU')
        ->and(CompanyName::normalize('S.C. EXEMPLU HERASTRAU S.R.L.'))->toBe('EXEMPLU HERASTRAU')
        ->and(CompanyName::normalize('COLEGIUL TEHNIC, DANUBIANA'))->toBe('COLEGIUL TEHNIC DANUBIANA');
});
