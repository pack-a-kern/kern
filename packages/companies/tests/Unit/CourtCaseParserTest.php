<?php

declare(strict_types=1);

use Kern\Companies\Sources\Portal\CourtCaseParser;
use Kern\Companies\Support\CompanyName;

it('reads non-personal case facts and the company role, dropping party names', function (): void {
    $cases = CourtCaseParser::parse(portalXml(), CompanyName::normalize('EXEMPLU HERASTRAU SRL'));

    expect($cases)->toHaveCount(2);

    [$first, $second] = $cases;

    expect($first->caseNumber)->toBe('4443/3/2024')
        ->and($first->institution)->toBe('TribunalulBUCURESTI')
        ->and($first->object)->toBe('procedura insolventei')
        ->and($first->stage)->toBe('Fond')
        ->and($first->category)->toBe('Faliment')
        ->and($first->partyCount)->toBe(2)
        ->and($first->companyRole)->toBe('Debitor')
        ->and($first->modifiedAt)->toBe('2024-03-01T10:00:00+02:00');

    expect($second->caseNumber)->toBe('17637/299/2024')
        ->and($second->partyCount)->toBe(1)
        ->and($second->companyRole)->toBe('Parat')
        ->and($second->category)->toBeNull();
});

it('drops a case where no party is the company, only a name that holds its name', function (): void {
    $numbers = array_map(static fn ($case): string => $case->caseNumber, CourtCaseParser::parse(portalXml(), CompanyName::normalize('EXEMPLU HERASTRAU SRL')));

    expect($numbers)->not->toContain('900/281/2024');
});

it('keeps a case where the company is a party the portal gave no role', function (): void {
    $xml = str_replace('<calitateParte>Parat</calitateParte>', '', portalXml());

    $cases = CourtCaseParser::parse($xml, CompanyName::normalize('EXEMPLU HERASTRAU SRL'));

    expect(array_map(static fn ($case): ?string => $case->companyRole, $cases))->toBe(['Debitor', null]);
});

it('returns nothing for an answer it cannot read', function (): void {
    expect(CourtCaseParser::parse('not xml at all', 'EXEMPLU HERASTRAU'))->toBe([]);
});

it('reads an answer that carries control characters XML forbids', function (): void {
    $xml = str_replace('<obiect>procedura insolventei</obiect>', '<obiect>procedura&#0; insolventei&#x1F;</obiect>', portalXml());

    $cases = CourtCaseParser::parse($xml, CompanyName::normalize('EXEMPLU HERASTRAU SRL'));

    expect($cases)->toHaveCount(2)
        ->and($cases[0]->object)->toBe('procedura insolventei');
});
