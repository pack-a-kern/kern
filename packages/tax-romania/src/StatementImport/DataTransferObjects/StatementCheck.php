<?php

declare(strict_types=1);

namespace Kern\TaxRomania\StatementImport\DataTransferObjects;

use Kern\TaxRomania\StatementImport\Enums\StatementFormat;

/** What the reader made of a file without reading it: its format, and the known layout it is printed in. */
final readonly class StatementCheck
{
    public function __construct(
        public StatementFormat $format,
        /** The key of the recognised layout (`config/statement_layouts.php`); null for any other file. */
        public ?string $layout = null,
    ) {
    }
}
