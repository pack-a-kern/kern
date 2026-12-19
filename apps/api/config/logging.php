<?php

declare(strict_types=1);

use Kern\Platform\Logging\RedactSensitiveData;
use Monolog\Handler\NullHandler;
use Monolog\Handler\StreamHandler;
use Monolog\Processor\PsrLogMessageProcessor;

return [

    /*
    |--------------------------------------------------------------------------
    | Default Log Channel
    |--------------------------------------------------------------------------
    |
    | This option defines the default log channel that is utilized to write
    | messages to your logs. The value provided here should match one of
    | the channels present in the list of "channels" configured below.
    |
    */

    'default' => env('LOG_CHANNEL', 'stack'),

    /*
    |--------------------------------------------------------------------------
    | Deprecations Log Channel
    |--------------------------------------------------------------------------
    |
    | This option controls the log channel that should be used to log warnings
    | regarding deprecated PHP and library features. This allows you to get
    | your application ready for upcoming major versions of dependencies.
    |
    */

    /*
     * A request slower than this many milliseconds is logged with the database's share of its time
     * (`App\Http\Middleware\LogSlowRequests`). 0, the default, logs none.
     */
    'slow_requests' => [
        'threshold_ms' => (int) env('LOG_SLOW_REQUEST_MS', 0),
    ],

    'deprecations' => [
        'channel' => env('LOG_DEPRECATIONS_CHANNEL', 'null'),
        'trace' => env('LOG_DEPRECATIONS_TRACE', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Log Channels
    |--------------------------------------------------------------------------
    |
    | Here you may configure the log channels for your application. Laravel
    | utilizes the Monolog PHP logging library, which includes a variety
    | of powerful log handlers and formatters that you're free to use.
    |
    | Available drivers: "single", "daily", "monthly", "slack", "syslog",
    |                    "errorlog", "monolog", "custom", "stack"
    |
    */

    'channels' => [

        // 'stack' needs no 'tap' of its own: Illuminate\Log\LogManager::createStackDriver()
        // gathers getProcessors() from each constituent channel it fans out to, and each of those
        // channels (below) is already tapped with Kern\Platform\Logging\RedactSensitiveData —
        // BLUEPRINT.md §4.10/§23, docs/handoff/006-audit-chain.md.
        'stack' => [
            'driver' => 'stack',
            'channels' => explode(',', (string) env('LOG_STACK', 'single')),
            'ignore_exceptions' => false,
        ],

        'single' => [
            'driver' => 'single',
            'path' => storage_path('logs/laravel.log'),
            'level' => env('LOG_LEVEL', 'debug'),
            'replace_placeholders' => true,
            'tap' => [RedactSensitiveData::class],
        ],

        'daily' => [
            'driver' => 'daily',
            'path' => storage_path('logs/laravel.log'),
            'level' => env('LOG_LEVEL', 'debug'),
            'max_files' => env('LOG_DAILY_DAYS', 14),
            'replace_placeholders' => true,
            'tap' => [RedactSensitiveData::class],
        ],

        'monthly' => [
            'driver' => 'monthly',
            'path' => storage_path('logs/laravel.log'),
            'level' => env('LOG_LEVEL', 'debug'),
            'max_files' => 3,
            'replace_placeholders' => true,
            'tap' => [RedactSensitiveData::class],
        ],

        'stderr' => [
            'driver' => 'monolog',
            'level' => env('LOG_LEVEL', 'debug'),
            'handler' => StreamHandler::class,
            'handler_with' => [
                'stream' => 'php://stderr',
            ],
            'formatter' => env('LOG_STDERR_FORMATTER'),
            'processors' => [PsrLogMessageProcessor::class],
            'tap' => [RedactSensitiveData::class],
        ],

        'syslog' => [
            'driver' => 'syslog',
            'level' => env('LOG_LEVEL', 'debug'),
            'facility' => env('LOG_SYSLOG_FACILITY', LOG_USER),
            'replace_placeholders' => true,
            'tap' => [RedactSensitiveData::class],
        ],

        'errorlog' => [
            'driver' => 'errorlog',
            'level' => env('LOG_LEVEL', 'debug'),
            'replace_placeholders' => true,
            'tap' => [RedactSensitiveData::class],
        ],

        // No 'tap' needed: NullHandler discards every record before it could ever be redacted.
        'null' => [
            'driver' => 'monolog',
            'handler' => NullHandler::class,
        ],

        // Not tapped: LogManager::createEmergencyLogger() builds this channel's Monolog\Logger
        // directly (a hardcoded StreamHandler), bypassing the normal config/tap pipeline
        // entirely — it only ever fires when building the *configured* channel itself threw. See
        // docs/handoff/006-audit-chain.md "What is NOT done" for the known gap this leaves.
        'emergency' => [
            'path' => storage_path('logs/laravel.log'),
        ],

    ],

];
