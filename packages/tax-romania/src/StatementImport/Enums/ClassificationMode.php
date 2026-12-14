<?php

declare(strict_types=1);

namespace Kern\TaxRomania\StatementImport\Enums;

/**
 * How a statement's rows are put to the model: one answer per payee, or one per transaction.
 *
 * `Payee` is the long-standing way — rows are grouped by counterparty and direction, a shop paid
 * sixty times is asked about once, and that one answer covers all sixty rows. Fast and cheap, but a
 * name that means two things — a salary and a dividend from the same company — can only take one
 * label.
 *
 * `Transaction` groups by counterparty, direction *and* the statement line, so a payee's distinct
 * lines are distinct questions and each takes its own answer. Identical lines still collapse to one
 * call, so this is "look at each kind of transaction", not "ask about every row". A payee's remembered
 * answer does not settle its rows here: a line an earlier transaction carried takes that one's answer
 * with no call, and the rest are asked about with what is known of the payee sent along
 * ({@see \Kern\TaxRomania\StatementImport\Services\ClassifyCounterparties}). It costs more calls,
 * which is why it is a deliberate, opt-in choice rather than the default.
 */
enum ClassificationMode: string
{
    case Payee = 'payee';
    case Transaction = 'transaction';

    /** The chosen mode, or the payee default when nothing — or nothing recognised — was chosen. */
    public static function fromValue(?string $value): self
    {
        return $value === null ? self::Payee : (self::tryFrom($value) ?? self::Payee);
    }

    /** Whether the statement line is part of a group's identity — true only when asking per transaction. */
    public function groupsByLine(): bool
    {
        return $this === self::Transaction;
    }
}
