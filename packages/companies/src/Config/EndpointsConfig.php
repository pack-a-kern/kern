<?php

declare(strict_types=1);

namespace Kern\Companies\Config;

/**
 * The read endpoints the package exposes: whether to register them at all, the URL prefix they sit under,
 * and the middleware they run behind. Embedded, name the installation's auth/throttle middleware here;
 * standalone, leave the middleware empty and the routes stand on their own. Disabled, no route is
 * registered — an installation that reads the record only through the query classes exposes no HTTP at all.
 * Values from the environment, validated once by {@see CompaniesConfig}.
 */
final readonly class EndpointsConfig
{
    /**
     * @param  list<string>  $middleware
     */
    public function __construct(
        public bool $enabled,
        public string $prefix,
        public array $middleware,
    ) {
    }
}
