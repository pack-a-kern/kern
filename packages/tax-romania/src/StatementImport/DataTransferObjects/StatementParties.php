<?php

declare(strict_types=1);

namespace Kern\TaxRomania\StatementImport\DataTransferObjects;

use Kern\Platform\Tenancy\TenantScope;
use Kern\TaxRomania\Banks\Models\Bank;
use Kern\TaxRomania\StatementImport\Models\StatementImport;
use Kern\TaxRomania\Subjects\Models\TaxSubject;

/**
 * The two parties every line of a statement has without the file naming them: the bank that issued
 * it and the taxpayer it belongs to.
 *
 * A statement leaves them out where they are obvious to its reader — the bank's own fee names no
 * payee, and a top-up from the taxpayer's own card names only that card. The ledger needs a name in
 * both places, so these are the names: the bank's from the banks directory, the taxpayer's as they
 * call themselves. Decrypted by the model's cast and kept in this process. The taxpayer is the
 * import's own, which the caller has already been allowed to open — hence no tenant scope here,
 * exactly as `CounterpartyPrompt` reads it.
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
        $holder = trim((string) TaxSubject::query()->withoutGlobalScope(TenantScope::class)->find($import->tax_subject_id)?->display_name_ciphertext);

        return new self(Bank::nameOf($import->bank_id), $holder === '' ? null : $holder);
    }
}
