<?php

declare(strict_types=1);

// The timing of the tasks TaxOS declares (`TaxOsTasks::all()`), and the limits its
// platform-data screen reports against. Which tasks exist is code; when they run is here, env-overridable,
// and never a text field on the administration screen — where a typo silently stops a job forever.
return [

    'schedule' => [
        // Weekdays at 14:00 Bucharest — BNR publishes the daily reference rates at 13:00.
        'fx_import_daily' => env('OPERATIONS_CRON_FX_IMPORT_DAILY', '0 14 * * 1-5'),
        // Just after midnight: a period closes at the end of a day, so the first run after it
        // is the earliest honest moment to post the interest.
        'deposit_post_interest' => env('OPERATIONS_CRON_DEPOSIT_POST_INTEREST', '15 0 * * *'),
        // Monthly: GLEIF publishes its BIC file once a month, and banks change far less often.
        'banks_import' => env('OPERATIONS_CRON_BANKS_IMPORT', '30 5 2 * *'),
        /*
         * Every ten minutes, not every minute. Nobody is waiting: a person who has just imported
         * a statement is reviewing it, and the answers this produces are proposals they will see
         * next time they open the screen. Ten minutes also bounds what a stuck run can overlap
         * with, since one call takes minutes rather than seconds.
         */
        'counterparties_classify' => env('OPERATIONS_CRON_COUNTERPARTIES_CLASSIFY', '*/10 * * * *'),
        // Often, because the cost of being late is a listing that offers to read an inbox whose
        // browser is gone. Cheap: one UPDATE over rows that are almost always none.
        'spv_close_expired_sessions' => env('OPERATIONS_CRON_SPV_CLOSE_EXPIRED_SESSIONS', '*/5 * * * *'),
        // Daily at nine in the schedule's timezone: a reminder is read, not woken to.
        'wallet_maturity_reminders' => env('OPERATIONS_CRON_WALLET_MATURITY_REMINDERS', '0 9 * * *'),
        // ADR 0025: no default — the value is in .env.example; a schedule missing is reported by name, unscheduled.
        'holdings_post_payouts' => env('OPERATIONS_CRON_HOLDINGS_POST_PAYOUTS'),
    ],

    'freshness' => [
        // Beyond this many days with no new BNR rate, the FX panel reports stale rather than fine.
        // Four days covers a Friday import plus a Monday public holiday.
        'fx_max_age_days' => (int) env('OPERATIONS_FX_MAX_AGE_DAYS', 4),
        // A document that has sat in a non-terminal status longer than this is stuck, not busy.
        // Horizon's queue depth will not show these: the job already finished, unsuccessfully.
        'document_stuck_after_minutes' => (int) env('OPERATIONS_DOCUMENT_STUCK_AFTER_MINUTES', 60),
    ],

    // The earliest year the FX backfill task offers (`kern:fx:backfill {year}`). BNR's yearly archives start
    // in 2005 (docs/reference/bnr-fx-endpoints.md); the latest is the current year, resolved when asked.
    'fx_backfill' => [
        'min_year' => (int) env('OPERATIONS_FX_BACKFILL_MIN_YEAR', 2005),
    ],

];
