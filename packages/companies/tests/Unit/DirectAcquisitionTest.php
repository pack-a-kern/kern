<?php

declare(strict_types=1);

use Kern\Companies\Sources\ELicitatie\DirectAcquisition;

it('parses a direct-acquisition record as the API answers it', function (): void {
    $record = DirectAcquisition::fromArray([
        'directAcquisitionId' => 103014624,
        'directAcquisitionName' => 'Lucrari de reparatii interioare',
        'sysDirectAcquisitionState' => ['id' => 3, 'text' => 'Conditii refuzate'],
        'uniqueIdentificationCode' => 'DA22736318',
        'cpvCode' => '45453000-7 - Lucrari de reparatii generale si de renovare (Rev.2)',
        'publicationDate' => '2019-04-02T13:40:59+03:00',
        'finalizationDate' => '2019-04-02T13:53:03+03:00',
        'supplier' => 'RO24749102 CIOCOIU CONSTRUCT S.R.L.',
        'contractingAuthority' => '2613923 COLEGIUL TEHNIC DANUBIANA',
        'estimatedValueRon' => 22438.2,
        'closingValue' => 200000,
    ]);

    expect($record)->not->toBeNull()
        ->and($record->externalId)->toBe('103014624')
        ->and($record->publicCode)->toBe('DA22736318')
        ->and($record->supplierCui)->toBe('24749102')
        ->and($record->supplierName)->toBe('CIOCOIU CONSTRUCT S.R.L.')
        ->and($record->authorityCui)->toBe('2613923')
        ->and($record->authorityName)->toBe('COLEGIUL TEHNIC DANUBIANA')
        ->and($record->cpvCode)->toBe('45453000-7')
        ->and($record->cpvLabel)->toBe('Lucrari de reparatii generale si de renovare (Rev.2)')
        ->and($record->estimatedValueBani)->toBe(2243820)
        ->and($record->closingValueBani)->toBe(20000000)
        ->and($record->stateLabel)->toBe('Conditii refuzate');
});

it('drops a record that has no id', function (): void {
    expect(DirectAcquisition::fromArray(['directAcquisitionName' => 'no id here']))->toBeNull();
});
