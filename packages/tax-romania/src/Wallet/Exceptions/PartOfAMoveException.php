<?php

declare(strict_types=1);

namespace Kern\TaxRomania\Wallet\Exceptions;

use RuntimeException;

/**
 * One half of a move changed on its own. Its amount, date or category changed alone leaves the two halves
 * disagreeing about the money between them; the move is deleted — both halves — and made again instead.
 */
final class PartOfAMoveException extends RuntimeException
{
    public const string REASON = 'PART_OF_A_MOVE';

    public static function forTransaction(string $transactionId): self
    {
        return new self("Transaction {$transactionId} is one half of a move; delete the move and make it again.");
    }
}
