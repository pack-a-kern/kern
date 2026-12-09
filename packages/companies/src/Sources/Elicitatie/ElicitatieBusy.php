<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\Elicitatie;

use RuntimeException;

/**
 * The installation's own turn to ask e-licitatie did not come within the wait allowed — another read is going on.
 * Nothing was asked, so nothing is recorded.
 */
final class ElicitatieBusy extends RuntimeException
{
}
