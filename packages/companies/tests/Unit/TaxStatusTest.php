<?php

declare(strict_types=1);

use Kern\Companies\Sources\Anaf\TaxStatus;

it('reduces an ANAF found entry to the standing flags', function (): void {
    $status = TaxStatus::fromFound([
        'date_generale' => ['cui' => 24749102, 'denumire' => 'EXAMPLE SRL', 'statusRO_e_Factura' => true],
        'inregistrare_scop_Tva' => [
            'scpTVA' => true,
            'perioade_TVA' => [
                ['data_inceput_ScpTVA' => '2015-01-01'],
                ['data_inceput_ScpTVA' => '2019-06-01'],
            ],
        ],
        'inregistrare_RTVAI' => ['statusTvaIncasare' => false],
        'inregistrare_SplitTVA' => ['statusSplitTVA' => false],
        'stare_inactiv' => ['statusInactivi' => false, 'dataInactivare' => '', 'dataReactivare' => ''],
    ]);

    expect($status->cui)->toBe('24749102')
        ->and($status->vatPayer)->toBeTrue()
        ->and($status->vatSince)->toBe('2019-06-01')
        ->and($status->cashVat)->toBeFalse()
        ->and($status->splitVat)->toBeFalse()
        ->and($status->inactive)->toBeFalse()
        ->and($status->inactiveSince)->toBeNull()
        ->and($status->efactura)->toBeTrue();
});

it('reads an inactive company', function (): void {
    $status = TaxStatus::fromFound([
        'date_generale' => ['cui' => 111, 'statusRO_e_Factura' => false],
        'inregistrare_scop_Tva' => ['scpTVA' => false],
        'stare_inactiv' => ['statusInactivi' => true, 'dataInactivare' => '2022-03-10'],
    ]);

    expect($status->inactive)->toBeTrue()
        ->and($status->inactiveSince)->toBe('2022-03-10')
        ->and($status->vatPayer)->toBeFalse();
});
