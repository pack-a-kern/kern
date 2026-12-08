<?php

declare(strict_types=1);

/*
 * The 4 migrations merged on 2026-12-07 into one per table in its final state (`migrations/`). A database
 * where they all ran keeps its tables as they are and forgets these names (`Kern\Platform\Database\MergedMigrations`).
 *
 * This package needs nothing from kern/platform, so its migrations ask only when platform is installed — always,
 * in the app. Installed on its own, it is a new installation, with nothing to keep.
 */
return [
    '2026_09_08_100000_create_audit_chain_heads_table',
    '2026_09_08_100001_create_audit_events_table',
    '2026_09_08_200005_add_identity_foreign_keys_to_audit_tables',
    '2026_11_06_100000_index_audit_events_by_time',
];
