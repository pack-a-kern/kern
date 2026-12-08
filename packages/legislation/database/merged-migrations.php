<?php

declare(strict_types=1);

/*
 * The 26 migrations merged on 2026-12-07 into one per table in its final state (`migrations/`). A database
 * where they all ran keeps its tables as they are and forgets these names (`Kern\Platform\Database\MergedMigrations`).
 */
return [
    '2026_09_08_300000_create_official_sources_table',
    '2026_09_08_300001_create_source_documents_table',
    '2026_09_08_300002_create_source_document_versions_table',
    '2026_09_08_301000_add_legislation_parsing_columns_to_source_document_versions_table',
    '2026_09_08_301001_create_source_sections_table',
    '2026_09_08_301101_create_source_section_chunks_table',
    '2026_09_08_301102_add_citation_trigram_index_to_source_sections_table',
    '2026_09_09_600000_widen_source_section_chunk_embeddings',
    '2026_09_15_399000_prefix_the_legislation_tables',
    '2026_09_15_399001_give_an_official_source_its_priority',
    '2026_09_22_100000_add_consolidations_to_legislation',
    '2026_09_22_200000_add_outline_and_embedding_cache_to_legislation',
    '2026_09_22_300000_add_notes_to_source_sections',
    '2026_09_22_500000_add_dated_by_note_to_section_histories',
    '2026_10_12_140000_one_vector_per_distinct_chunk_text',
    '2026_11_09_100000_create_portal_searches',
    '2026_11_09_300000_let_a_law_have_its_whole_title',
    '2026_11_09_400000_create_ext_law_watches',
    '2026_11_09_400001_index_law_watches_by_owner',
    '2026_11_10_100000_record_why_a_law_reading_stopped',
    '2026_11_10_500000_count_a_portal_search_s_retries',
    '2026_11_10_500001_a_law_remembers_the_watch_that_found_it',
    '2026_11_10_500002_a_watch_keeps_what_its_run_found',
    '2026_11_12_100000_a_table_keeps_its_merged_cells',
    '2026_11_12_200000_the_laws_list_pages_by_act_date',
    '2026_11_14_100000_a_browser_name_is_picked_from_a_list',
];
