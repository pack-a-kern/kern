<?php

declare(strict_types=1);

/*
 * The 3 migrations merged on 2026-12-07 into one per table in its final state (`migrations/`). A database
 * where they all ran keeps its tables as they are and forgets these names (`Kern\Platform\Database\MergedMigrations`).
 *
 * This package needs nothing from kern/platform, so its migrations ask only when platform is installed — always,
 * in the app. Installed on its own, it is a new installation, with nothing to keep.
 */
return [
    '2026_09_21_100000_create_notifications_table',
    '2026_11_05_100000_create_notification_device_tables',
    '2026_11_10_500000_find_notices_by_their_kind',
];
