<?php

declare(strict_types=1);

namespace Kern\TaxRomania\Wallet\Exceptions;

use InvalidArgumentException;

/**
 * A move between two accounts that cannot be: out of anything but an investments account, into one that
 * does not take transactions, within one account, or across currencies. The request validator refuses
 * each as a field error first; this is the backstop for a caller that skips it.
 */
final class MoveNotPossibleException extends InvalidArgumentException
{
    public const string REASON = 'MOVE_NOT_POSSIBLE';

    public static function because(string $why): self
    {
        return new self($why);
    }
}
