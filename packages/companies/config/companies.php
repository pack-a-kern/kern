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

    'elicitatie' => [
        'base_url' => env('COMPANIES_ELICITATIE_BASE_URL'),
        'historic_base_url' => env('COMPANIES_ELICITATIE_HISTORIC_BASE_URL'),
        'page_size' => env('COMPANIES_ELICITATIE_PAGE_SIZE'),
        'write_chunk' => env('COMPANIES_ELICITATIE_WRITE_CHUNK'),
    ],

    'anaf' => [
        'tva_url' => env('COMPANIES_ANAF_TVA_URL'),
        'batch_size' => env('COMPANIES_ANAF_BATCH_SIZE'),
        'status_ttl_days' => env('COMPANIES_ANAF_STATUS_TTL_DAYS'),
    ],

    'portal' => [
        'query_url' => env('COMPANIES_PORTAL_QUERY_URL'),
        'max_cases' => env('COMPANIES_PORTAL_MAX_CASES'),
    ],

    'search' => [
        'max_results' => env('COMPANIES_SEARCH_MAX_RESULTS'),
        'profile_contracts' => env('COMPANIES_SEARCH_PROFILE_CONTRACTS'),
    ],

    'schedule' => [
        'enabled' => env('COMPANIES_SCHEDULE_ENABLED'),
        'time' => env('COMPANIES_SCHEDULE_TIME'),
        'sources' => env('COMPANIES_SCHEDULE_SOURCES'),
    ],

    'reference' => [
        'load_chunk' => env('COMPANIES_REFERENCE_LOAD_CHUNK'),
    ],

    'datagov' => [
        'ckan_base_url' => env('COMPANIES_DATAGOV_CKAN_BASE_URL'),
        'search_rows' => env('COMPANIES_DATAGOV_SEARCH_ROWS'),
        'write_chunk' => env('COMPANIES_DATAGOV_WRITE_CHUNK'),
    ],

    'onrc' => [
        'dataset_query' => env('COMPANIES_ONRC_DATASET_QUERY'),
        'format_preference' => env('COMPANIES_ONRC_FORMAT_PREFERENCE'),
        'delimiter' => env('COMPANIES_ONRC_DELIMITER'),
    ],

    'siruta' => [
        'dataset_query' => env('COMPANIES_SIRUTA_DATASET_QUERY'),
        'format_preference' => env('COMPANIES_SIRUTA_FORMAT_PREFERENCE'),
        'delimiter' => env('COMPANIES_SIRUTA_DELIMITER'),
    ],

    'caen' => [
        'dataset_query' => env('COMPANIES_CAEN_DATASET_QUERY'),
        'format_preference' => env('COMPANIES_CAEN_FORMAT_PREFERENCE'),
        'delimiter' => env('COMPANIES_CAEN_DELIMITER'),
    ],

    'caen_map' => [
        'dataset_query' => env('COMPANIES_CAEN_MAP_DATASET_QUERY'),
        'format_preference' => env('COMPANIES_CAEN_MAP_FORMAT_PREFERENCE'),
        'delimiter' => env('COMPANIES_CAEN_MAP_DELIMITER'),
    ],

];
