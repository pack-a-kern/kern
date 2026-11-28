<?php

declare(strict_types=1);

namespace Kern\TaxRomania\StatementImport\Exceptions;

use RuntimeException;
use Throwable;

/**
 * The payee cleaner could not be reached, was not configured, or answered malformed.
 *
 * The step is optional, so this is not a failure of the import: the caller abandons the cleaning and
 * leaves the names as they were, and the person can go on or try again.
 */
final class PayeeCleanUnavailableException extends RuntimeException
{
    public static function requestFailed(Throwable $previous): self
    {
        return new self('The payee cleaner could not be reached.', previous: $previous);
    }

    public static function authenticationNotConfigured(): self
    {
        return new self('The payee cleaner is not configured.');
    }

    public static function malformedResponse(): self
    {
        return new self('The payee cleaner returned an unexpected response.');
    }
}
