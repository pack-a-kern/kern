<?php

declare(strict_types=1);

namespace Kern\Companies\Config;

/**
 * The key-read API's own bound, apart from the plans' limits (which are per account, edited in the admin):
 * how many requests a minute one address may make with a key that is not valid. A guessed secret cannot
 * succeed — it is 40 random characters — but each try still costs a lookup. Values from the environment,
 * validated once by {@see CompaniesConfig}.
 */
final readonly class ApiConfig
{
    public function __construct(
        public int $failedKeysPerMinute,
    ) {
    }
}
