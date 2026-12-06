<?php

declare(strict_types=1);

namespace Kern\Companies\Ingestion;

/**
 * A file the record would not apply, because it looks less like the source than like a broken download: a
 * snapshot ({@see SnapshotSync}) with no rows or one that would remove more of its table than the configured
 * share, or a GeoNames file that places too few of SIRUTA's places. Nothing was changed; the run fails by
 * name, and an operator who judges the change real moves the limit for one run.
 */
final class SnapshotRefused extends ImportRefused
{
}
