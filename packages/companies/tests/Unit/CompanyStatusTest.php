<?php

declare(strict_types=1);

use Kern\Companies\Enums\CompanyStatus;

it('reads ONRC\'s and ANAF\'s words for a standing the same way', function (string $word, CompanyStatus $status): void {
    expect(CompanyStatus::fromRegisterWord($word))->toBe($status);
})->with([
    // ONRC's N_STARE_FIRMA
    ['funcțiune', CompanyStatus::Active],
    ['radiată', CompanyStatus::Radiated],
    ['întrerupere temporară de activitate', CompanyStatus::Suspended],
    ['dizolvare', CompanyStatus::Dissolving],
    ['faliment', CompanyStatus::Insolvent],
    ['sediu expirat', CompanyStatus::Unknown],
    ['lichidare', CompanyStatus::Dissolving],
    ['suspendare lichidare cf. Legii 286/2009, Legii 135/2010', CompanyStatus::Suspended],
    // Struck out, but not the company: the office, the old name, a request still before the court.
    ['sediu radiat', CompanyStatus::Unknown],
    ['denumire radiată ca urmare a sch denumirii', CompanyStatus::Unknown],
    ['cerere de radiere cf. art.237 din Legea nr. 31/1990 trimisă la tribunal spre soluționare', CompanyStatus::Unknown],
    // ANAF's stare_inregistrare
    ['RADIERE din data 03.03.2025', CompanyStatus::Radiated],
    ['INREGISTRAT din data 11.11.2020', CompanyStatus::Active],
    ['', CompanyStatus::Unknown],
]);
