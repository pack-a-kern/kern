<?php

declare(strict_types=1);

namespace Kern\Companies\Events;

/**
 * The module's tables, migrations and evidence are gone (`companies:purge`). What it left in the installation's
 * own tables — its permissions, its task history — is the installation's to remove, by listening for this:
 * the package knows neither table.
 */
final readonly class ModulePurged
{
    public function __construct(
        /** @var list<string> the tables dropped, by name */
        public array $tables,
        public int $evidenceObjects,
    ) {
    }
}
