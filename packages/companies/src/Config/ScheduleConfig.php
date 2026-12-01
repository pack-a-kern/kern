<?php

declare(strict_types=1);

namespace Kern\Companies\Config;

use Kern\Companies\Enums\SourceName;

/**
 * The one scheduled task (ADR 0032): whether it is registered at all, at what time of day it runs, and
 * which scheduled sources it advances. A source named here but not built as a runner is simply skipped, so
 * the set can be turned on ahead of the adapter. From the environment, validated once by {@see CompaniesConfig}.
 */
final readonly class ScheduleConfig
{
    /**
     * @param  list<SourceName>  $sources
     */
    public function __construct(
        public bool $enabled,
        public string $time,
        public array $sources,
    ) {
    }

    public function runs(SourceName $source): bool
    {
        return in_array($source, $this->sources, true);
    }
}
