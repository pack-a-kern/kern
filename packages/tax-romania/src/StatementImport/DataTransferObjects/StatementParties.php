<?php

declare(strict_types=1);

namespace Kern\TaxRomania\StatementImport\DataTransferObjects;

use Kern\TaxRomania\Banks\Models\Bank;
use Kern\TaxRomania\StatementImport\Models\StatementImport;

/**
 * The two parties every line of a statement has without the line naming them: the bank that issued
 * it and the person it belongs to.
 *
 * A statement leaves them out where they are obvious to its reader — the bank's own fee names no
 * payee, and a top-up from the holder's own card names only that card. The ledger needs a name in
 * both places, so these are the names: the bank's from the banks directory, the holder's as the
 * statement's own masthead prints it (read by its known layout, kept in the encrypted preview).
 */
final readonly class StatementParties
{
    public function __construct(
        public ?string $bank = null,
        public ?string $holder = null,
    ) {
    }

    public static function of(StatementImport $import): self
    {
        return new self(Bank::nameOf($import->bank_id), $import->preview()['holder']);
    }
}
