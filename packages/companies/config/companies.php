<?php

declare(strict_types=1);

/*
| kern/companies configuration. Every value comes from the environment with no default here; it is read
| and validated once by Kern\Companies\Config\CompaniesConfig, which fails at first use naming the
| variable. See the package's .env.example.
*/

return [

    // Whether the module is on (ADR 0033): written by `make companies` / `make companies-off`, never by the web app.
    'enabled' => env('COMPANIES_ENABLED'),

    'http' => [
        'user_agent' => env('COMPANIES_HTTP_USER_AGENT'),
        'timeout_seconds' => env('COMPANIES_HTTP_TIMEOUT_SECONDS'),
        'download_timeout_seconds' => env('COMPANIES_HTTP_DOWNLOAD_TIMEOUT_SECONDS'),
        'max_redirects' => env('COMPANIES_HTTP_MAX_REDIRECTS'),
        'max_download_bytes' => env('COMPANIES_HTTP_MAX_DOWNLOAD_BYTES'),
        'allowed_hosts' => env('COMPANIES_HTTP_ALLOWED_HOSTS'),
    ],

    'storage' => [
        'disk' => env('COMPANIES_STORAGE_DISK'),
        'prefix' => env('COMPANIES_STORAGE_PREFIX'),
        'download_dir' => env('COMPANIES_STORAGE_DOWNLOAD_DIR'),
        'download_orphan_hours' => env('COMPANIES_STORAGE_DOWNLOAD_ORPHAN_HOURS'),
    ],

    'anaf' => [
        'tva_url' => env('COMPANIES_ANAF_TVA_URL'),
        'batch_size' => env('COMPANIES_ANAF_BATCH_SIZE'),
        'status_ttl_days' => env('COMPANIES_ANAF_STATUS_TTL_DAYS'),
        'refresh_per_run' => env('COMPANIES_ANAF_REFRESH_PER_RUN'),
        'request_interval_seconds' => env('COMPANIES_ANAF_REQUEST_INTERVAL_SECONDS'),
    ],

    'portal' => [
        'query_url' => env('COMPANIES_PORTAL_QUERY_URL'),
        'max_cases' => env('COMPANIES_PORTAL_MAX_CASES'),
        'refresh_hours' => env('COMPANIES_PORTAL_REFRESH_HOURS'),
    ],

    'search' => [
        'max_results' => env('COMPANIES_SEARCH_MAX_RESULTS'),
        'min_term_length' => env('COMPANIES_SEARCH_MIN_TERM_LENGTH'),
        'profile_contracts' => env('COMPANIES_SEARCH_PROFILE_CONTRACTS'),
    ],

    'status' => [
        'recent_runs' => env('COMPANIES_STATUS_RECENT_RUNS'),
    ],

    'api' => [
        'failed_keys_per_minute' => env('COMPANIES_API_FAILED_KEYS_PER_MINUTE'),
    ],

    'schedule' => [
        'enabled' => env('COMPANIES_SCHEDULE_ENABLED'),
        'time' => env('COMPANIES_SCHEDULE_TIME'),
        'sources' => env('COMPANIES_SCHEDULE_SOURCES'),
    ],

    'datagov' => [
        'ckan_base_url' => env('COMPANIES_DATAGOV_CKAN_BASE_URL'),
        'search_rows' => env('COMPANIES_DATAGOV_SEARCH_ROWS'),
        'write_chunk' => env('COMPANIES_DATAGOV_WRITE_CHUNK'),
        'snapshot_max_removed_percent' => env('COMPANIES_DATAGOV_SNAPSHOT_MAX_REMOVED_PERCENT'),
    ],

    // ONRC decoders (N_*) live in a companion "Nomenclatoare…" dataset, discovered separately from OD_*.
    'onrc' => [
        'dataset_query' => env('COMPANIES_ONRC_DATASET_QUERY'),
        'nomenclature_query' => env('COMPANIES_ONRC_NOMENCLATURE_QUERY'),
        'format_preference' => env('COMPANIES_ONRC_FORMAT_PREFERENCE'),
        'delimiter' => env('COMPANIES_ONRC_DELIMITER'),
        'publishers' => env('COMPANIES_ONRC_PUBLISHERS'),
    ],

    'siruta' => [
        'dataset_query' => env('COMPANIES_SIRUTA_DATASET_QUERY'),
        'format_preference' => env('COMPANIES_SIRUTA_FORMAT_PREFERENCE'),
        'delimiter' => env('COMPANIES_SIRUTA_DELIMITER'),
        'publishers' => env('COMPANIES_SIRUTA_PUBLISHERS'),
    ],

    // GeoNames' country file: the coordinates SIRUTA places are given, read in the same run as SIRUTA.
    'geonames' => [
        'country_file_url' => env('COMPANIES_GEONAMES_COUNTRY_FILE_URL'),
        'min_located_percent' => env('COMPANIES_GEONAMES_MIN_LOCATED_PERCENT'),
    ],

    'mfinante' => [
        'dataset_query' => env('COMPANIES_MFINANTE_DATASET_QUERY'),
        'format_preference' => env('COMPANIES_MFINANTE_FORMAT_PREFERENCE'),
        'delimiter' => env('COMPANIES_MFINANTE_DELIMITER'),
        'publishers' => env('COMPANIES_MFINANTE_PUBLISHERS'),
        'files' => env('COMPANIES_MFINANTE_FILES'),
    ],

    // The Ministry of Finance's yearly taxpayer register ("Date de identificare plătitori") — every legal
    // person with where it is, public institutions included.
    'payers' => [
        'dataset_query' => env('COMPANIES_PAYERS_DATASET_QUERY'),
        'format_preference' => env('COMPANIES_PAYERS_FORMAT_PREFERENCE'),
        'delimiter' => env('COMPANIES_PAYERS_DELIMITER'),
        'publishers' => env('COMPANIES_PAYERS_PUBLISHERS'),
    ],

    // SEAP procurement history — ADR's "Achiziții publice {year}" quarterly XLSX reports (the API fills the gap).
    'procurement' => [
        'dataset_query' => env('COMPANIES_PROCUREMENT_DATASET_QUERY'),
        'format_preference' => env('COMPANIES_PROCUREMENT_FORMAT_PREFERENCE'),
        'delimiter' => env('COMPANIES_PROCUREMENT_DELIMITER'),
        'publishers' => env('COMPANIES_PROCUREMENT_PUBLISHERS'),
        'write_chunk' => env('COMPANIES_PROCUREMENT_WRITE_CHUNK'),
        'suspect_above_lei' => env('COMPANIES_PROCUREMENT_SUSPECT_ABOVE_LEI'),
        'correction_days' => env('COMPANIES_PROCUREMENT_CORRECTION_DAYS'),
    ],


];
