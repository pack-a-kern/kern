<?php

declare(strict_types=1);

/*
| kern/companies configuration. Every value comes from the environment with no default here; it is read
| and validated once by Kern\Companies\Config\CompaniesConfig, which fails at first use naming the
| variable. See the package's .env.example.
*/

return [

    'http' => [
        'user_agent' => env('COMPANIES_HTTP_USER_AGENT'),
        'timeout_seconds' => env('COMPANIES_HTTP_TIMEOUT_SECONDS'),
        'allowed_hosts' => env('COMPANIES_HTTP_ALLOWED_HOSTS'),
    ],

    'storage' => [
        'disk' => env('COMPANIES_STORAGE_DISK'),
        'prefix' => env('COMPANIES_STORAGE_PREFIX'),
    ],

];
