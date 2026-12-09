<?php

declare(strict_types=1);

use Kern\Companies\Sources\Portal\CourtName;

it('names a court from the portal code, with its spaces and diacritics', function (string $code, string $name): void {
    expect(CourtName::of($code))->toBe($name);
})->with([
    ['TribunalulBRAILA', 'Tribunalul Brăila'],
    ['JudecatoriaSECTORUL1BUCURESTI', 'Judecătoria Sectorul 1 București'],
    ['CurteadeApelALBAIULIA', 'Curtea de Apel Alba Iulia'],
    ['JudecatoriaDROBETATURNUSEVERIN', 'Judecătoria Drobeta-Turnu Severin'],
    ['TribunalulComercialMURES', 'Tribunalul Comercial Mureș'],
    ['TribunalulpentruminoriSifamilieBRASOV', 'Tribunalul pentru Minori și Familie Brașov'],
    ['JudecatoriaDarabani', 'Judecătoria Darabani'],
]);

it('still reads a code the list does not hold, and gives nothing for none', function (): void {
    expect(CourtName::of('JudecatoriaNOUL'))->toBe('Judecătoria Noul')
        ->and(CourtName::of('CurteaNoua'))->toBe('Curtea Noua')
        ->and(CourtName::of(null))->toBeNull()
        ->and(CourtName::of(''))->toBeNull();
});
