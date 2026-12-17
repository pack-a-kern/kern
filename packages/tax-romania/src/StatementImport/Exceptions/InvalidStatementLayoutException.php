<?php

declare(strict_types=1);

namespace Kern\TaxRomania\StatementImport\Exceptions;

use RuntimeException;

/**
 * An entry of `config/statement_layouts.php` that does not describe a statement.
 *
 * The installation's own configuration, not anything a person uploaded: thrown rather than worked
 * around, because a layout read half-right is a statement imported half-right.
 */
final class InvalidStatementLayoutException extends RuntimeException
{
    public static function because(string $key, string $what): self
    {
        return new self("The statement layout `{$key}` is not valid: {$what}.");
    }
}
