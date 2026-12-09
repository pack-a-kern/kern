<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\Elicitatie;

/** What opening a record did about e-licitatie: nothing, read it there and then, or queued its read. */
enum LiveOutcome
{
    case Untouched;
    case Read;
    case Queued;
}
