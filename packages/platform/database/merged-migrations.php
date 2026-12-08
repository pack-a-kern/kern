<?php

declare(strict_types=1);

/*
 * The 19 migrations merged on 2026-12-07 into one per table in its final state (`migrations/`). A database
 * where they all ran keeps its tables as they are and forgets these names (`Kern\Platform\Database\MergedMigrations`).
 */
return [
    '2026_09_08_000001_create_encryption_key_records_table',
    '2026_09_08_200000_create_users_table',
    '2026_09_08_200004_create_security_events_table',
    '2026_09_08_301100_create_taxos_unaccent_function',
    '2026_09_08_600000_create_user_passkeys_table',
    '2026_09_08_600001_create_user_mfa_methods_table',
    '2026_09_08_600002_create_user_recovery_codes_table',
    '2026_09_08_600003_create_user_sessions_table',
    '2026_09_09_300000_create_system_encryption_keys_table',
    '2026_09_09_300001_create_settings_table',
    '2026_09_09_400000_create_permission_tables',
    '2026_09_25_110000_rename_the_unaccent_function',
    '2026_09_25_120000_store_a_user_as_user_not_as_a_class_name',
    '2026_09_29_200000_create_user_verification_challenges_table',
    '2026_10_10_100000_add_avatar_to_users_table',
    '2026_10_20_100000_add_last_used_step_to_user_mfa_methods_table',
    '2026_10_21_100000_remove_platform_roles_from_erased_accounts',
    '2026_11_09_100000_name_the_browser_user_agent_for_every_source',
    '2026_11_10_300000_index_users_for_the_directory',
];
