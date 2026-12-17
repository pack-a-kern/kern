<?php

declare(strict_types=1);

namespace Kern\TaxRomania\StatementImport\Enums;

/**
 * Where a staged row's proposed category and tags came from.
 *
 * Shown on the review screen beside each row, because "you answered this for this shop last month"
 * deserves more trust than "a model thinks so", and a person skimming three hundred rows needs to
 * see which is which without opening anything.
 */
enum RowProposalSource: string
{
    /** A remembered answer for this counterparty — `counterparties`. */
    case RULE = 'RULE';

    case AI = 'AI';

    /** Typed on the review screen, replacing whatever was proposed. */
    case PERSON = 'PERSON';

    /** The taxpayer's own money moving, as a known statement layout names it (`OwnMoneyLines`). */
    case LAYOUT = 'LAYOUT';

    /**
     * The sources no later round of suggestions may write over: a person's own answer, and what the
     * statement itself says a line is. A model asked again has nothing to add to either.
     *
     * @return list<string>
     */
    public static function settled(): array
    {
        return [self::PERSON->value, self::LAYOUT->value];
    }

    public function isSettled(): bool
    {
        return in_array($this->value, self::settled(), true);
    }
}
