<?php

declare(strict_types=1);

namespace Kern\TaxRomania\StatementImport\Gateways;

use Kern\TaxRomania\StatementImport\DataTransferObjects\ParsedStatementFile;
use Kern\TaxRomania\StatementImport\DataTransferObjects\StatementCheck;

/**
 * Reading a statement file into rows.
 *
 * An interface because the reader is a different service over the network, and every test that
 * exercises an import would otherwise need it running. The one implementation that talks to it is
 * {@see HttpStatementParseGateway}.
 */
interface StatementParseGateway
{
    /**
     * @param  string  $contents  the file's bytes, decrypted
     * @param  string|null  $sheet  which sheet to read, for a workbook with several
     * @param  array<string, mixed>|null  $layout  the known layout {@see check()} recognised, to read a PDF by
     *
     * @throws \Kern\TaxRomania\StatementImport\Exceptions\StatementRejectedException the file cannot be read
     * @throws \Kern\TaxRomania\StatementImport\Exceptions\StatementParseUnavailableException the reader could not be reached
     */
    public function parse(string $contents, ?string $sheet = null, ?array $layout = null): ParsedStatementFile;

    /**
     * Whether the file could be read, refused for the same reasons {@see parse()} would — its format,
     * and which of the known layouts a PDF is printed in. Asked before a PDF is sent out to be
     * converted, so a scan is still refused here and a PDF in a known layout is never sent.
     *
     * @param  list<array<string, mixed>>  $layouts  the known layouts' readings (`StatementLayouts`)
     *
     * @throws \Kern\TaxRomania\StatementImport\Exceptions\StatementRejectedException the file cannot be read
     * @throws \Kern\TaxRomania\StatementImport\Exceptions\StatementParseUnavailableException the reader could not be reached
     */
    public function check(string $contents, array $layouts = []): StatementCheck;
}
