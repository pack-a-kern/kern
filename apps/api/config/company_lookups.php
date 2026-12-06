<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| kern/companies, as this application serves it
|--------------------------------------------------------------------------
|
| The package ships the company lookups and leaves where they are mounted, and behind what, to the
| application (`routes/api.php`). This is the application's half: how many lookups one account may make.
| Each is a read over a register of millions of rows, and a CUI can be walked one by one, so an account
| is held to a budget, as the legislation search is. No default here: the values are in .env.example,
| and a missing one fails by name on the first lookup.
*/

return [

    'rate_limits' => [
        // A number only when the variable is one: missing or not numeric, the value stays null and the
        // limiter's integer read fails naming this key, rather than a silent 0 refusing every lookup.
        'per_user' => [
            'max_attempts' => is_numeric(env('COMPANY_LOOKUPS_RATE_LIMIT_MAX_ATTEMPTS')) ? (int) env('COMPANY_LOOKUPS_RATE_LIMIT_MAX_ATTEMPTS') : null,
            'decay_seconds' => is_numeric(env('COMPANY_LOOKUPS_RATE_LIMIT_DECAY_SECONDS')) ? (int) env('COMPANY_LOOKUPS_RATE_LIMIT_DECAY_SECONDS') : null,
        ],
        // The same lookups open to anyone, read-only, one budget per visitor's address.
        'public_per_ip' => [
            'max_attempts' => is_numeric(env('COMPANY_LOOKUPS_PUBLIC_RATE_LIMIT_MAX_ATTEMPTS')) ? (int) env('COMPANY_LOOKUPS_PUBLIC_RATE_LIMIT_MAX_ATTEMPTS') : null,
            'decay_seconds' => is_numeric(env('COMPANY_LOOKUPS_PUBLIC_RATE_LIMIT_DECAY_SECONDS')) ? (int) env('COMPANY_LOOKUPS_PUBLIC_RATE_LIMIT_DECAY_SECONDS') : null,
        ],
    ],

];
