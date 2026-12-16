<?php

declare(strict_types=1);

namespace Kern\TaxRomania\Wallet\Exceptions;

use RuntimeException;

/**
 * More asked to move out of an account than it holds — on the day of the move, or on any day after it,
 * since a move takes its money out of every balance from that day on.
 */
final class MoveExceedsBalanceException extends RuntimeException
{
    public const string REASON = 'MOVE_EXCEEDS_BALANCE';

    public static function fromThatDayOn(): self
    {
        return new self('The account does not hold that much from that day on.');
    }
}
