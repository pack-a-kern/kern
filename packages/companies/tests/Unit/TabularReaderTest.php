<?php

declare(strict_types=1);

use Kern\Companies\Reference\TabularReader;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

function writeTmp(string $suffix, string $contents): string
{
    $path = tempnam(sys_get_temp_dir(), 'cmp') . $suffix;
    file_put_contents($path, $contents);

    return $path;
}

it('reads a semicolon-delimited CSV the way SIRUTA ships it', function (): void {
    $path = writeTmp('.csv', "SIRUTA;DENLOC;JUD\n10;JUDEŢUL ALBA;1\n1017;MUNICIPIUL ALBA IULIA;1\n");

    $rows = iterator_to_array(TabularReader::rows($path, 'csv', ';'));

    expect($rows)->toHaveCount(2)
        ->and($rows[0])->toBe(['siruta' => '10', 'denloc' => 'JUDEŢUL ALBA', 'jud' => '1'])
        ->and($rows[1]['denloc'])->toBe('MUNICIPIUL ALBA IULIA');

    @unlink($path);
});

it('reads a caret-delimited CSV the way the ONRC dump ships it, BOM and all', function (): void {
    $path = writeTmp('.csv', "\u{FEFF}DENUMIRE^CUI^FORMA_JURIDICA\nNORDIS HERASTRAU S.R.L.^43314643^SRL\n");

    $rows = iterator_to_array(TabularReader::rows($path, 'csv', '^'));

    expect($rows)->toHaveCount(1)
        ->and($rows[0])->toBe(['denumire' => 'NORDIS HERASTRAU S.R.L.', 'cui' => '43314643', 'forma_juridica' => 'SRL']);

    @unlink($path);
});

it('streams an XLSX workbook row by row', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'cmp') . '.xlsx';

    $writer = new Writer();
    $writer->openToFile($path);
    $writer->addRow(Row::fromValues(['COD', 'DESCRIERE']));
    $writer->addRow(Row::fromValues(['0', 'Versiunea 1998']));
    $writer->addRow(Row::fromValues(['2', 'Versiunea 2008']));
    $writer->close();

    $rows = iterator_to_array(TabularReader::rows($path, 'xlsx', ','));

    expect($rows)->toHaveCount(2)
        ->and($rows[0])->toBe(['cod' => '0', 'descriere' => 'Versiunea 1998'])
        ->and($rows[1])->toBe(['cod' => '2', 'descriere' => 'Versiunea 2008']);

    @unlink($path);
});

it('refuses the legacy binary .xls rather than loading it whole', function (): void {
    expect(fn () => iterator_to_array(TabularReader::rows('/tmp/whatever.xls', 'xls', ',')))
        ->toThrow(InvalidArgumentException::class);
});
