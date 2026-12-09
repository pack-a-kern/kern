<?php

declare(strict_types=1);

use Kern\Companies\Support\LegalForm;

it('reads only the known forms of a legal person as not personal', function (?string $form, bool $personal): void {
    expect(LegalForm::isPersonal($form))->toBe($personal);
})->with([
    'a limited company' => ['SRL', false],
    'a cooperative' => ['OCM', false],
    'lower case, padded' => [" srl\u{00A0}", false],
    'a sole trader' => ['PFA', true],
    'a family business' => ['IF', true],
    'no form' => [null, true],
    'empty' => ['', true],
    'a placeholder' => ['N/A', true],
    'something else' => ['ALT', true],
]);

it("tells a person's business by its name, and not a company's", function (string $name, bool $person): void {
    expect(LegalForm::isPersonName($name))->toBe($person);
})->with([
    ['POPESCU ION PERSOANA FIZICA AUTORIZATA', true],
    ['IONESCU MARIA PFA', true],
    ['IONESCU MARIA P.F.A.', true],
    ['VASILE DAN I.I.', true],
    ['VASILE DAN ÎNTREPRINDERE INDIVIDUALĂ', true],
    ['CABINET INDIVIDUAL DE AVOCAT EXEMPLU', true],
    ['PRIMARIA COMUNEI EXEMPLU', false],
    ['EXEMPLU PFALZ SRL', false],
    ['SPITALUL JUDETEAN EXEMPLU', false],
]);
