<?php

declare(strict_types=1);

use Kern\Companies\Sources\Seap\SeapRow;

it('reads a date written as an Excel serial or as a date, and nothing else', function (): void {
    $row = new SeapRow(['serial' => '46189', 'iso' => '2026-06-16', 'junk' => 'soon', 'zero' => '0']);

    expect($row->date('serial'))->toBe('2026-06-16')
        ->and($row->date('iso'))->toBe('2026-06-16')
        ->and($row->date('junk'))->toBeNull()
        ->and($row->date('zero'))->toBeNull();
});

it('reads lei as bani, a decimal comma and thousands spaces as ADR writes them', function (): void {
    $row = new SeapRow(['a' => '3400214.27', 'b' => '1 234,5', 'c' => 'n/a']);

    expect($row->bani('a'))->toBe(340021427)
        ->and($row->bani('b'))->toBe(123450)
        ->and($row->bani('c'))->toBeNull();
});

it('takes the first of a column\'s spellings that carries a value, cut to the width', function (): void {
    $row = new SeapRow(['contractul este impartit pe loturi?' => 'Da', 'empty' => '  ', 'long' => 'abcdef']);

    expect($row->flag('contractul este impartit in loturi?', 'contractul este impartit pe loturi?'))->toBeTrue()
        ->and($row->text(10, 'empty'))->toBeNull()
        ->and($row->text(3, 'long'))->toBe('abc')
        ->and($row->flag('missing'))->toBeNull();
});
