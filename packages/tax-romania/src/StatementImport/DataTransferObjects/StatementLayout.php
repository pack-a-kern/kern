<?php

declare(strict_types=1);

namespace Kern\TaxRomania\StatementImport\DataTransferObjects;

/**
 * One known statement layout (`config/statement_layouts.php`): how the reader finds and reads the file,
 * and the form its rows are then read with.
 */
final readonly class StatementLayout
{
    /**
     * @param  string  $bank  the issuing bank's BIC, as the banks list holds it
     * @param  array<string, mixed>  $reading  what the reader is sent, its key included
     */
    public function __construct(
        public string $key,
        public string $bank,
        public array $reading,
        public StatementForm $form,
    ) {
    }
}
