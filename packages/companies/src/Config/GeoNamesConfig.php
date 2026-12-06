<?php

declare(strict_types=1);

namespace Kern\Companies\Config;

/**
 * Where the coordinates of Romania's places come from: GeoNames' country file, a zip holding one tab-separated
 * text file named after it (RO.zip → RO.txt). Read together with SIRUTA, to place each unit on a map.
 * Values from the environment, validated once by {@see CompaniesConfig}.
 */
final readonly class GeoNamesConfig
{
    public function __construct(
        public string $countryFileUrl,
        /** The least share of SIRUTA's places a file must locate to be applied (a broken file locates few). */
        public int $minLocatedPercent,
    ) {
    }
}
