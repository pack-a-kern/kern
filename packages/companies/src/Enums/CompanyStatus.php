<?php

declare(strict_types=1);

namespace Kern\Companies\Enums;

/**
 * Where a company stands in its life, reduced from the words the several registers use to a short set the
 * record keeps. The source's own words are not thrown away — they are kept beside this on the row — but a
 * query ("the active companies", "those in insolvency") reads this.
 *
 * `unknown` is honest: a company read from a source that did not say its standing has one, rather than a
 * guess.
 */
enum CompanyStatus: string
{
    case Active = 'active';
    case Dissolving = 'dissolving';
    case Insolvent = 'insolvent';
    case Radiated = 'radiated';
    case Suspended = 'suspended';
    case Unknown = 'unknown';

    /** Whether the company still trades, for the common "only the live ones" filter. */
    public function isLive(): bool
    {
        return $this === self::Active || $this === self::Suspended;
    }
}
