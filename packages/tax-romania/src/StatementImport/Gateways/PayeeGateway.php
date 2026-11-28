<?php

declare(strict_types=1);

namespace Kern\TaxRomania\StatementImport\Gateways;

use Kern\TaxRomania\StatementImport\DataTransferObjects\CleanedPayee;

/**
 * Cleaning a statement's payee names — canonicalising merchants and unifying person spellings.
 *
 * An interface because the cleaner is a different service over the network, and a test substitutes
 * it rather than standing it up. The one implementation that talks to it is {@see HttpPayeeGateway};
 * names are all that ever leave.
 */
interface PayeeGateway
{
    /**
     * @param  array<string, int>  $names  distinct raw payee name => how many rows carry it
     * @return array<string, CleanedPayee>  keyed by the same raw name; a name may be absent
     *
     * @throws \Kern\TaxRomania\StatementImport\Exceptions\PayeeCleanUnavailableException the cleaner could not be reached or answered malformed
     */
    public function clean(array $names): array;
}
