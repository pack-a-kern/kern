<?php

declare(strict_types=1);

/*
 * The 13 migrations merged on 2026-12-07 into one per table in its final state (`migrations/`). A database
 * where they all ran keeps its tables as they are and forgets these names (`Kern\Platform\Database\MergedMigrations`).
 */
return [
    '2026_11_09_200000_create_ext_financial_instruments',
    '2026_11_09_200001_create_ext_instrument_payouts',
    '2026_11_09_200002_create_ext_instrument_prices',
    '2026_11_09_200003_create_ext_issuer_profiles',
    '2026_11_09_200004_create_ext_treasury_orders',
    '2026_11_10_500000_find_an_order_s_bonds_by_it',
    '2026_11_10_500001_an_order_keeps_the_issues_it_skipped',
    '2026_11_12_300000_the_market_pages_by_name',
    '2026_11_13_100000_an_issuer_keeps_its_figures_and_calendar',
    '2026_11_13_200000_a_bond_keeps_its_yield_and_issue',
    '2026_11_13_300000_an_order_remembers_the_reading_of_its_law',
    '2026_11_13_300001_an_instrument_keeps_when_its_past_prices_were_read',
    '2026_11_21_100000_an_issuer_keeps_its_logo',
];
