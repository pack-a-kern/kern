<?php

declare(strict_types=1);

namespace Kern\Companies\Ingestion;

use RuntimeException;

/**
 * An import that stopped on purpose, with a message this package wrote for the operator: no file to read, a
 * file that looks broken ({@see SnapshotRefused}), or the reference data not loaded yet. A command prints it and
 * fails ({@see \Kern\Companies\Console\PrintsRefusals}) — unlike any other error, whose message can carry an
 * address or a driver's detail and is left to the logs.
 */
class ImportRefused extends RuntimeException
{
}
