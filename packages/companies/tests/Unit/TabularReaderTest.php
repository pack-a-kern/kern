<?php

declare(strict_types=1);

use Kern\Companies\Reference\SharedStringsCache;
use Kern\Companies\Reference\TabularReader;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Common\Exception\IOException;
use OpenSpout\Reader\XLSX\Manager\SharedStringsCaching\FileBasedStrategy;
use OpenSpout\Reader\XLSX\Manager\SharedStringsCaching\InMemoryStrategy;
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

it('reads rows that end in a delimiter the header does not, as the taxpayer register writes them', function (): void {
    $path = writeTmp('.txt', "COD_FISCAL^DENUMIRE\r\n35^IMECO SA^\r\n175^INFOSISTEM SA^\r\n");

    expect(iterator_to_array(TabularReader::rows($path, 'txt', '^')))->toBe([
        ['cod_fiscal' => '35', 'denumire' => 'IMECO SA'],
        ['cod_fiscal' => '175', 'denumire' => 'INFOSISTEM SA'],
    ]);

    @unlink($path);
});

it('still refuses a row with a column too many that holds a value', function (): void {
    $path = writeTmp('.txt', "COD_FISCAL^DENUMIRE\n35^IMECO SA^X\n");

    expect(fn () => iterator_to_array(TabularReader::rows($path, 'txt', '^')))
        ->toThrow(InvalidArgumentException::class, 'line 2: expected 2 columns, got 3');

    @unlink($path);
});

it('reads an unquoted file with a quote in a value as part of it, and rejoins a value broken over lines', function (): void {
    $path = writeTmp('.txt', "COD_FISCAL^DENUMIRE^STRADA^NR\r\n"
        . "17747^\" ANA GOLUMBEANU - BIROU'^Str. Lungă^1^\r\n"
        . "38487826^ASOCIATIA COMERCIANTILOR^Statia de Metrou\r\nTimpuri Noi^2^\r\n"
        . "54867630^\"VOINTEI 6\"^Voinţei^6^\r\n");

    expect(iterator_to_array(TabularReader::rows($path, 'txt', '^', quoted: false)))->toBe([
        ['cod_fiscal' => '17747', 'denumire' => '" ANA GOLUMBEANU - BIROU\'', 'strada' => 'Str. Lungă', 'nr' => '1'],
        ['cod_fiscal' => '38487826', 'denumire' => 'ASOCIATIA COMERCIANTILOR', 'strada' => 'Statia de Metrou Timpuri Noi', 'nr' => '2'],
        ['cod_fiscal' => '54867630', 'denumire' => '"VOINTEI 6"', 'strada' => 'Voinţei', 'nr' => '6'],
    ]);

    @unlink($path);
});

it('refuses an unquoted line that, joined with the next, has too many columns — naming the line it started on', function (): void {
    $path = writeTmp('.txt', "A^B^C\n1^2\n3^4^5\n");

    expect(fn () => iterator_to_array(TabularReader::rows($path, 'txt', '^', quoted: false)))
        ->toThrow(InvalidArgumentException::class, 'line 2: expected 3 columns, got 4');

    @unlink($path);
});

it('reads a caret-delimited CSV the way the ONRC dump ships it, BOM and all', function (): void {
    $path = writeTmp('.csv', "\u{FEFF}DENUMIRE^CUI^FORMA_JURIDICA\nEXEMPLU IMPEX S.R.L.^12345674^SRL\n");

    $rows = iterator_to_array(TabularReader::rows($path, 'csv', '^'));

    expect($rows)->toHaveCount(1)
        ->and($rows[0])->toBe(['denumire' => 'EXEMPLU IMPEX S.R.L.', 'cui' => '12345674', 'forma_juridica' => 'SRL']);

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

it('reads a time or duration cell as hours, minutes and seconds, as the SEAP contract reports carry', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'cmp') . '.xlsx';

    $writer = new Writer();
    $writer->openToFile($path);
    $writer->addRow(Row::fromValues(['DURATA', 'ORA']));
    // Written as Excel does: a number of days, in a duration format.
    $writer->addRow(Row::fromValuesWithStyle([1.1041666666667, 0.37855324074074], (new Style())->withFormat('[h]:mm:ss')));
    $writer->close();

    expect(iterator_to_array(TabularReader::rows($path, 'xlsx', ',')))
        ->toBe([['durata' => '26:30:00', 'ora' => '09:05:07']]);

    @unlink($path);
});

it('gives back a memory limit it raised when the workbook breaks while its strings are read', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'cmp') . '.xlsx';
    $writer = new Writer();
    $writer->openToFile($path);
    $writer->addRow(Row::fromValues(['COD']));
    $writer->close();

    // A shared-strings part that promises more strings than half of 256 MB holds, then breaks off.
    $zip = new ZipArchive();
    $zip->open($path);
    $relations = (string) $zip->getFromName('xl/_rels/workbook.xml.rels');
    $zip->addFromString('xl/_rels/workbook.xml.rels', str_replace(
        '</Relationships>',
        '<Relationship Id="rIdStrings" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/sharedStrings" Target="sharedStrings.xml"/></Relationships>',
        $relations,
    ));
    $zip->addFromString('xl/sharedStrings.xml', '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" uniqueCount="1500000"><si><t>a</t></si><si><t');
    $zip->close();

    $limit = ini_get('memory_limit');

    try {
        ini_set('memory_limit', '256M');

        // OpenSpout silences libxml's own warning on the way to the exception; Pest still lists it.
        expect(fn () => iterator_to_array(TabularReader::rows($path, 'xlsx', ',')))->toThrow(IOException::class)
            ->and(ini_get('memory_limit'))->toBe('256M');
    } finally {
        ini_set('memory_limit', (string) $limit);
        @unlink($path);
    }
});

it('names a column with no name of its own after the one before it, so none hides another', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'cmp') . '.xlsx';

    $writer = new Writer();
    $writer->openToFile($path);
    $writer->addRow(Row::fromValues(['', 'COD', 'Pret', '', '']));
    $writer->addRow(Row::fromValues(['x', '1', '10', 'RON', '12']));
    $writer->close();

    expect(iterator_to_array(TabularReader::rows($path, 'xlsx', ',')))
        ->toBe([['' => 'x', 'cod' => '1', 'pret' => '10', 'pret (2)' => 'RON', 'pret (3)' => '12']]);

    @unlink($path);
});

it('passes over a title above the header', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'cmp') . '.xlsx';

    $writer = new Writer();
    $writer->openToFile($path);
    $writer->addRow(Row::fromValues(['Raport trimestrial', '', '']));
    $writer->addRow(Row::fromValues(['COD', 'Denumire', '']));
    $writer->addRow(Row::fromValues(['1', 'unu', '']));
    $writer->close();

    expect(iterator_to_array(TabularReader::rows($path, 'xlsx', ',')))
        ->toBe([['cod' => '1', 'denumire' => 'unu', 'denumire (2)' => '']]);

    @unlink($path);
});

it('refuses the legacy binary .xls rather than loading it whole', function (): void {
    expect(fn () => iterator_to_array(TabularReader::rows('/tmp/whatever.xls', 'xls', ',')))
        ->toThrow(InvalidArgumentException::class);
});

it('keeps a workbook\'s shared strings in memory when they fit in half the memory limit, in temp files when not', function (): void {
    $cache = new SharedStringsCache();
    $limit = ini_get('memory_limit');

    try {
        ini_set('memory_limit', '256M');

        expect($cache->createBestCachingStrategy(798_104, sys_get_temp_dir()))->toBeInstanceOf(InMemoryStrategy::class)
            ->and(ini_get('memory_limit'))->toBe('256M')
            ->and($cache->createBestCachingStrategy(3_000_000, sys_get_temp_dir()))->toBeInstanceOf(FileBasedStrategy::class)
            ->and(ini_get('memory_limit'))->toBe('256M')
            ->and($cache->createBestCachingStrategy(null, sys_get_temp_dir()))->toBeInstanceOf(FileBasedStrategy::class);

        ini_set('memory_limit', '-1');

        expect($cache->createBestCachingStrategy(10, sys_get_temp_dir()))->toBeInstanceOf(FileBasedStrategy::class);
    } finally {
        ini_set('memory_limit', (string) $limit);
    }
});

it('raises the memory limit for a workbook whose strings need more, up to a ceiling, and puts it back', function (): void {
    $cache = new SharedStringsCache();
    $limit = ini_get('memory_limit');

    try {
        ini_set('memory_limit', '256M');

        // SEAP's direct acquisitions for 2025 Q2: just past the half of 256 MB.
        expect($cache->createBestCachingStrategy(1_086_266, sys_get_temp_dir()))->toBeInstanceOf(InMemoryStrategy::class)
            ->and(ini_get('memory_limit'))->toBe((string) (1_086_266 * 128 * 2));

        $cache->restore();

        expect(ini_get('memory_limit'))->toBe('256M');

        $cache->restore();

        expect(ini_get('memory_limit'))->toBe('256M');
    } finally {
        ini_set('memory_limit', (string) $limit);
    }
});
