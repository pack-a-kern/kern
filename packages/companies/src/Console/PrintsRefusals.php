<?php

declare(strict_types=1);

namespace Kern\Companies\Console;

use Closure;
use Kern\Companies\Ingestion\ImportRefused;

/**
 * An import command's refusal ({@see ImportRefused}) printed as its output and a failed exit, so a task screen
 * shows why it stopped — "run companies:import-references first" — rather than only the exception's class.
 */
trait PrintsRefusals
{
    /** @param  Closure(): int  $import */
    private function printingRefusals(Closure $import): int
    {
        try {
            return $import();
        } catch (ImportRefused $refused) {
            $this->error($refused->getMessage());

            return self::FAILURE;
        }
    }
}
