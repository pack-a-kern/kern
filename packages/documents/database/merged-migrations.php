<?php

declare(strict_types=1);

/*
 * The 14 migrations merged on 2026-12-07 into one per table in its final state (`migrations/`). A database
 * where they all ran keeps its tables as they are and forgets these names (`Kern\Platform\Database\MergedMigrations`).
 */
return [
    '2026_09_08_700000_create_documents_table',
    '2026_09_08_700001_create_document_derivatives_table',
    '2026_09_08_700002_create_document_extractions_table',
    '2026_09_08_700003_create_document_ai_consents_table',
    '2026_09_09_700000_create_document_scans_table',
    '2026_09_10_700004_add_ai_extraction_outcome_to_documents',
    '2026_09_10_700005_index_documents_content_hash',
    '2026_09_11_700006_add_display_name_to_documents',
    '2026_09_14_100000_create_document_parts_table',
    '2026_09_14_100001_backfill_documents_into_parts',
    '2026_09_14_100002_move_file_columns_off_documents',
    '2026_09_14_100003_scan_document_parts',
    '2026_09_14_200000_make_document_type_optional',
    '2026_09_14_500000_rename_the_document_kinds',
];
